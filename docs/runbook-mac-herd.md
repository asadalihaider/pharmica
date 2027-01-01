# Runbook: the online MVP on a Mac with Laravel Herd

How to run PharmicaPro's server on a Mac for the online MVP (Q-099, slice 8): one or more stores,
each with its back office at `{slug}.<product domain>`, and a POS enrolled against it.

Sections 2 to 10 were run end to end on the owner's Mac on 2026-12-13 (Herd 2.1.0, PHP 8.5.12,
PostgreSQL 18.4, Redis from Homebrew): login, every back-office screen and product activation
worked. Steps still marked **(unverified)** have not been tried yet.

## 1. What you need

- Laravel Herd (PHP 8.5). The server is a Laravel 13 app in `server/`.
- PostgreSQL 18 from Homebrew (`postgresql@18`). The tests use 18.4 on this Mac; CI pins 18.7.
- Redis (sessions, cache, rate limits and the queue use Redis in `.env.example`).
- Composer, and Node from `pos/.nvmrc` for the POS.

Horizon is part of the fixed stack but is **not installed yet**; until it is, run a plain queue
worker (section 7).

## 2. PostgreSQL and Redis

Start PostgreSQL (without `LC_ALL` it refuses to start):

```sh
LC_ALL=en_US.UTF-8 /opt/homebrew/opt/postgresql@18/bin/pg_ctl \
  -D /opt/homebrew/var/postgresql@18 -l /opt/homebrew/var/log/postgresql@18.log start
```

Start Redis, either with Herd Pro's Redis service or with Homebrew:

```sh
brew install redis && brew services start redis
```

## 3. Roles and database

The app connects as `pharmica_app` (owns nothing, no `BYPASSRLS`, row-level security always on);
migrations and the operator commands run as `pharmica_owner` (TEN-1). Create both roles and the
database `pharmica` as a PostgreSQL superuser (default: the local socket as your macOS user; set
`PGSUPER_URL` otherwise). Choose two strong passwords:

```sh
cd server
PHARMICA_OWNER_PASSWORD='…owner password…' PHARMICA_APP_PASSWORD='…app password…' \
  bash database/bootstrap/setup.sh pharmica
```

Without `--recreate` an existing database is kept; the role passwords are reset to the given ones.
The roles are shared by the whole PostgreSQL server, so on a Mac that also runs the tests, use the
same two passwords as `server/.env.testing`; otherwise the test suite can no longer connect.

## 4. `.env`

```sh
cd server
cp .env.example .env
composer install
php artisan key:generate
```

Then set, in `server/.env`:

| Key | Value |
|---|---|
| `APP_URL` | `http://pharmica.test` |
| `PRODUCT_DOMAIN` | `pharmica.test`: each store's back office is `{slug}.pharmica.test` (TEN-4). Must be the Herd site name plus `.test` (section 5). |
| `DB_DATABASE` | `pharmica` |
| `DB_USERNAME`, `DB_PASSWORD` | `pharmica_app` and its password |
| `DB_OWNER_USERNAME`, `DB_OWNER_PASSWORD` | `pharmica_owner` and its password (used by `migrate --database=pgsql_owner`, `tenants:create`, `tenants:paid-through`, `catalog:import`) |
| `SESSION_DRIVER`, `CACHE_STORE`, `CACHE_LIMITER`, `QUEUE_CONNECTION` | `redis` (as in `.env.example`) |
| `ENROLMENT_CODE_PEPPER` | a long random secret; never change it while codes are live (Q-024) |
| `RECOVERY_KEK` | `base64:` plus 32 random bytes; seals each store's recovery key (SYN-2, Q-047). Never `APP_KEY`. Losing it loses the ability to recover device databases. |
| `LEASE_SIGNING_KEY` | `base64:` plus 32 random bytes; the Ed25519 seed that signs licence leases (SYN-4, Q-078) |
| `LICENCE_GRACE_DAYS` | `7` (default) |
| `SERVER_EPOCH` | `1` (raise it only after restoring the server database from a backup, SYN-5) |
| `SERVER_EPOCH_STARTED_AT` | empty; set with `SERVER_EPOCH` after a restore: when it was raised, with the offset, such as `2027-01-05T09:00:00+05:00` (SAF-4) |

Keeping the owner role's password in `.env` is for this local Mac MVP only. In production the
owner credentials are short-lived and used only by migrations and operator commands, never kept
in the app's environment (TEN-1).

Generate each 32-byte key with:

```sh
php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'
```

Leave `SESSION_DOMAIN` as `null`: each store's session cookie belongs to its own subdomain.

## 5. Herd site

Link `server/` as the site `pharmica` so it is served at `pharmica.test`:

```sh
cd server
herd link pharmica
```

Herd, like Valet, serves subdomains of a linked site from the same app, so `city-care.pharmica.test`
reaches it too, with no `/etc/hosts` entry (verified over HTTP). Before a store exists, its address
answers 404.

HTTPS (`herd secure pharmica`) is optional on the Mac; whether its certificate covers the
subdomains is **unverified**. The POS needs the API URL only (section 10).

## 6. Migrations

Always as the owner role (TEN-1):

```sh
cd server
php artisan migrate --database=pgsql_owner
php artisan migrations:checksums --check
```

Committed migrations are forward-only and checksummed (ENG-5): never edit one that has run.

## 7. Background processes

Posting of device documents is queued (stage 2), and the scheduler re-queues unposted inbox rows,
recomputes balances nightly and flags unmatched quick-receives. Keep both running in their own
terminals:

```sh
cd server && php artisan queue:work
cd server && php artisan schedule:work
```

## 8. Create a store

```sh
cd server
php artisan tenants:create city-care B1 owner@citycare.example
```

- `slug` (`city-care`): 3 to 30 characters of `a-z`, `0-9` and `-`; must be unused (Q-028).
- `branch-code` (`B1`): the branch part of receipt numbers (SYN-3).
- `owner-email`: the first owner's login.

The command asks for the owner's password without echo (or takes `--password=`, which leaves it in
your shell history). The password is stored only as a hash in the database, never in `.env`. It creates the tenant (tax profile `unregistered`, no paid-through date), one
legal entity, the branch and the owner, in one transaction, and prints the back-office address.
A refused slug writes nothing. The store's recovery key is created on first need (Q-087).

Set how long the store is paid for; licence leases on its devices end at the end of this date plus
`LICENCE_GRACE_DAYS`, Asia/Karachi (SYN-4). Without it, only the 14-day lease cap applies:

```sh
php artisan tenants:paid-through city-care 2027-01-31
```

## 9. Load the catalog

The catalog is global and read-only to the app; the operator imports it as the owner role (Q-113):

```sh
php artisan catalog:import /path/to/catalog.csv
```

The file is UTF-8 CSV and its first line must be exactly:

```
gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa
```

- One line per pack. Lines with the same brand name, manufacturer and registration number (an
  empty registration matches only an empty one) become one product with several packs (Q-118).
  If the catalog already has a product with those details, the new packs join it and its details
  stay as they are (Q-120).
- `registration_number` and `catalog_trade_price_paisa` may be empty. Money is whole paisa
  (Rs 300.50 is `30050`); `pack_units` is the number of base units in the pack.
- A line whose GTIN is already in the catalog is skipped, so importing a file again changes
  nothing. A bad line is reported as `line N: …` and not imported; the other lines are.
- Imported products are unlinked and go to the linking queue: they sell flagged
  `UNLINKED_PRODUCT` until they are linked to a concept (CAT-3). Linking (all need `--staff`):

```sh
php artisan catalog:queue --staff=you@netrex.pk                       # oldest first, with due times
php artisan concepts:create "amoxicillin, clavulanic acid" "500mg/125mg" tablet --staff=you@netrex.pk
php artisan catalog:link <product id> <concept id> --staff=you@netrex.pk
php artisan catalog:link-provisional <queue row> <product id> --staff=you@netrex.pk
php artisan catalog:unlinked --tenant=city-care --staff=you@netrex.pk  # the store's active unlinked products
```

  Items sold at the counter that are not in the catalog join the queue as `provisional` rows;
  the store sees them on Reports > New items sold.

Classifying medicines (CAT-2, RX-2). Only the contracted pharmacist's signed answers go in; Netrex
never fills in a row itself:

```sh
php artisan concepts:worksheet ~/worksheet.csv --staff=you@netrex.pk   # the concepts not classified yet
php artisan concepts:classify ~/worksheet.csv --verified-by="<name, registration number>" --verified-on=2026-12-22 --staff=you@netrex.pk
```

- The pharmacist checks each row's brands, then fills in the last five columns: `medicinal`,
  `controlled` and `qp_supervision` take `yes` or `no`; `capture_level` takes `none`,
  `acknowledgement`, `prescription_reference` or `full_record`; `licence_restriction` takes `none`
  or `form_9_only`. A controlled medicine takes `full_record`, and only a controlled one does. A
  non-medicine takes `no,none,no,none,no`. A doubtful row is left blank and stays unclassified.
- If a brand is under the wrong medicine, relink it with `catalog:link`. If the medicine itself is
  wrong, add the right one with `concepts:create` and relink its brands.
- Keep the signed copy. Bad rows are listed by line and nothing is imported until all are right.
- Corrections: `concepts:worksheet <new file> --all` includes the current answers. Earlier answers
  stay in `concept_classification_history`.
- `--rule-version=PB_DRAFT_2026` makes a worksheet for the 2026 draft, which is never in force.
- An unclassified medicine sells as `acknowledgement`, not controlled: the counter asks for the
  "Medicines checked" tick. `prescription_reference` asks for the prescriber and the prescription's
  number, and `full_record` also for the patient, the batch and who dispensed (RX-1).

Trying the prescription capture on the dev database, with made-up medicines only:

1. `concepts:create "test antibiotic" 5mg tablet`, then `concepts:worksheet`, fill that row with
   `yes,prescription_reference,no,none,no` and import it with `concepts:classify`. Do the same with
   a second made-up medicine and `yes,full_record,yes,none,no`.
2. Link one dev product to each with `catalog:link`, then sync the counter.
3. Sell each on the counter, offline too, and sync. The records are on Reports > Prescriptions
   (owner, manager and QP only).

Trying the controlled register (SAF-4), after the steps above, with the made-up `full_record`
medicine:

1. Open Reports > Controlled register (owner, manager or QP). The medicine is listed under
   "never counted". Count it on Stock counts: the register shows its opening balance and the count.
2. Receive some with a purchase invoice, sell some on the counter and sync, then return part of
   that bill. Each is an entry with its balance; the list shows no patient.
3. Sell more than the stock with a manager's approval: a discrepancy entry follows the sale.
4. Take a counter offline and sell the medicine, sell it on another counter that is online, then
   reconnect: the first sale gets a later number and is marked late.
5. Print > today: the print page has the patient, prescriber and who dispensed.

Trying substitutes (SAF-3), with a made-up medicine only:

1. Link two dev products with a price to the same classified concept with `catalog:link`. A concept
   that is not classified offers no substitutes.
2. Add a user with the role Qualified person under Users and set their PIN, then sync the counter.
3. Type the ingredient and strength in the counter's search: both brands appear, and either is
   added as usual, with no confirmation.
4. Press Substitutes on one brand, choose the other and confirm with the QP's PIN. The bill line
   says "In place of ...", and the bill names who dispensed. Try a wrong PIN, and try it offline.
5. Sign in as the QP: the same confirmation takes one tap.
6. Complete the bill and sync. It is on the Substitutions page (owner, manager and QP only).

Prescription photos are kept in `server/storage/app/prescriptions`, or the folder named in
`PRESCRIPTION_PHOTOS_PATH`. They are private and not in Git.

## 10. First login and store setup

Open `http://city-care.pharmica.test/admin` and log in with the owner's email and password. The
same email and password are refused on any other store's subdomain (TEN-4).

In the back office (menu group **Setup**):

1. **Store** (owner only): the sales tax registration, `unregistered` (purchase tax is part of
   cost) or `registered` (input tax). It applies to purchase invoices posted afterwards (Q-110).
2. **Users**: the owner creates users (email, role, password) and changes roles, and disables
   users who leave (they cannot log in, their PIN is cleared, an open session ends at its next
   request, and the counters drop them at their next sync). Nobody can disable their own account or
   change their own role, and the last enabled owner cannot be disabled or demoted (Q-122). The owner and managers set or clear
   the 4 to 6 digit POS PINs of cashiers and QPs. Owner and manager PINs, needed for approvals on
   the POS, are set only by the operator command (Q-115):

   ```sh
   php artisan users:set-pin <tenant id> owner@citycare.example
   ```

   The tenant ID is printed by `tenants:create`.
3. **Products**: search the catalog by brand name or GTIN and **Activate** each product the store
   sells, choosing the pack the trade price is for and entering that trade price in rupees (STK-7,
   Q-114, Q-264). Or use **Activate from CSV** with a file whose first line is `gtin,trade_price_rs`:
   each line activates the product of the pack that GTIN names at that price; unknown GTINs and
   missing prices are listed and not activated. A product first received on a purchase invoice
   is activated the same way (Q-121). There is no deactivation in R1.
4. **Opening stock** is its own menu item (no group); stock counts are under **Stock**; suppliers,
   purchase invoices and quick-receives under **Receiving**.

### Trying the store dashboard

`/admin` opens on the **Dashboard** (Q-258 to Q-260). No migration is needed.

1. Sign in as the owner. **Sales and dues** shows net takings today and yesterday, the khata owed to
   the store and what is owed to distributors. Click each: the page it opens shows the same figure.
2. **Work waiting** shows stock out, negative, expiring and never counted, deliveries without an
   invoice, quarantine, recalled batches, counters not syncing and reconciliation differences.
   Click two or three and compare. Make a sale on the counter, let it sync and reload: today's
   figures change.
3. Sign in as a cashier in a private window: only a note that their work is at the counter.
4. Sign in as a QP: only controlled medicines never counted, and links to Prescriptions, Controlled
   register and Substitutions.
5. As the owner, on **Setup > Permissions**, give cashiers **Recalls**. The cashier's dashboard now
   shows recalled batches and nothing else. Take it back afterwards.

### Trying the fixes after product testing (branch `mac-test-fixes`, Q-261 to Q-270)

Before you start: run the migration (`000044`), restart the queue worker (`php artisan queue:restart`,
section 7), and build or restart the POS (section 11), because its shell changed too. With
`MAIL_MAILER=log` an emailed link is at the end of `storage/logs/laravel.log`.

Back office:

1. The user menu has **Change password**. Setup → Users: the owner sets a user's password and name;
   under 8 characters is refused. Sign out, choose **Forgot password?** and open the link from the log.
2. Sign in to the store as Netrex staff under a support grant: it asks for the authenticator code. With
   "allow changes" off, save a new supplier: it says your access is read-only.
3. New purchase invoice: amounts are in rupees, commas and paisa accepted; a rate above the MRP is
   pointed out. The price CSV is in rupees too (first line `gtin,trade_price_rs`).
4. Stock: search and pages. Products and Users: the buttons come first in the row. Stock counts: single
   units, with the size of a full pack once a product is chosen.
5. Promo codes: a cap above Rs 100,000 is refused. A customer's `+92 300 …` is saved as `0300…`.
6. Netrex panel: a store address like `-ab-` is refused; setting a paid-through date shows at once.

Counter:

1. Sell with no shift open: the bill saves and a message says a shift opened with a float of Rs 0.
2. A cash bill with paisa rounds down to the whole rupee; a card bill does not. The receipt agrees.
3. Type `10.5` as cash received: refused. Sell more than is left: it names the medicine and what is left.
4. Discount above your limit: the message says the most you can give.
5. Returns: the bill's time is right; type the quantity or use "+ Pack". A return without a bill shows
   the refund before the approval. An exchange for something cheaper says "Give back".
6. Bills: a voided bill is marked, with no Void button. Shift: a pay-out above the cash in the drawer asks first.
7. Stop the API address from answering (for example turn Wi-Fi off mid-sync): the counter keeps working.
8. Make the window 1280 x 800: about 6 medicines of the bill show, the promo code is behind a link, and
   your name fits in the top bar. Then switch to Urdu and look through the screens.

## 10a. The Netrex panel (slice 23)

For Netrex staff only, at `http://netrex.pharmica.test`. Herd serves it as it does the stores'
addresses. It does the same work as the operator commands with `--staff`, which all still work.

The first staff account is made by command; a super admin adds the rest in the panel:

```sh
php artisan staff:create --email=you@netrex.pk --name="Your Name" --role=super_admin
```

If you already have one, use it (a second one needs `--staff=<super admin's email>`).

1. **Sign in** with the staff email and password. The first time, scan the QR code with an
   authenticator app and enter its code. Every later sign-in asks for a code. A super admin lands
   on the **Dashboard**: stores by billing state, counters, catalog work waiting, what needs
   attention and the payments due next. After step 2, its figures follow the dates you set.
2. **Stores:** the ⋮ menu sets the paid-through date and the activity summary. **New store** makes
   one: sign in to it at its own address with the owner's email and password.
3. **Audit trail:** choose a store and press **Show**: it is refused while support access is closed.
   As that store's owner, give access on **Setup > Support access**, then press **Show** again.
   End the access: **Show** is refused again.
4. **Linking queue:** link a product to a concept; it leaves the queue.
5. **Catalog files:** download the worksheet.
6. **Staff:** add a support account and sign in as it in a private window: it sees Stores, Linking
   queue and Audit trail only, and cannot change a store. Then disable it: its next click goes to
   the sign-in page.

A lost phone: **Staff > Reset app code**, or, for the only super admin,
`php artisan staff:reset-code --email=you@netrex.pk --staff=you@netrex.pk`.

## 11. Enrol the POS

1. In **Setup → Devices**, choose **Enrolment code**, the branch (a manager may choose only their
   own) and, to re-enrol a counter that was reinstalled, that counter. The 8-character code is
   shown once, in the notification; it is single use and valid for 15 minutes (SYN-7).
2. Start the POS with the sync API address of the server, for example:

   ```sh
   cd pos
   nvm use
   npm install
   PHARMICA_API_URL=http://pharmica.test/api/v1 npm run tauri dev
   ```

   On a Mac the POS keeps its database key and device key in the macOS Keychain. Every start of
   the app needs the same Keychain entries as its database in
   `~/Library/Application Support/com.pharmicapro.pos/`; if they get out of step (for example
   after deleting Keychain entries), it refuses to open the database, and for a local trial the
   fix is to move that folder aside and enrol again. `tauri dev` and `tauri build` may rewrite the
   `tauri` line in `pos/src-tauri/Cargo.toml` to `{ version = "2", features = [] }`; do not commit
   that change.

   To run it as a regular Mac app instead (so it shows in the Dock and app switcher):

   ```sh
   npm run tauri build -- --debug --bundles app
   cd "src-tauri/target/debug/bundle/macos/PharmicaPro POS.app/Contents/MacOS"
   PHARMICA_API_URL=http://pharmica.test/api/v1 ./pharmica-pos
   ```

   To give the app to someone else, build it on GitHub: **Actions > App builds > Run workflow**.
   Choose Windows, Mac or both, a version higher than the one they have, and the server's address,
   which the app then uses without any setting on their computer (`PHARMICA_API_URL` still wins
   when it is set). The file is under **Artifacts** on the finished run, for 30 days.

   The API is not on a store subdomain: the enrolment code tells the server which store and
   branch the counter belongs to.
3. Type the code on the POS's enrolment screen. The counter gets its code (`W1`, `W2`, …), pulls
   the catalog, prices, cashiers and its licence lease, and the device list shows its last sync
   and journal status.

   Verified on the owner's Mac on 2026-12-13: the counter enrolled as `W1`, synced, and showed
   the lock screen with the store's cashiers. On a Mac the POS shows "Journal missing" until a
   journal folder is set (SYN-2), and printing a receipt reports that printing needs Windows.
   A sale on the Mac has not been tried yet.

The HTTP API URL works for a local trial only; a real store uses HTTPS. Silent printing, the cash
drawer and install and update on Windows are checked on a Windows PC (manual acceptance for
slices 4 and 7).

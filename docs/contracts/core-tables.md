# Core tables (contract)

Status: frozen 2026-12-11 (slice 1); amended 2026-12-11 by Q-046, Q-051, Q-054, Q-055, Q-056, Q-063, Q-064, Q-065, Q-066 and Q-069; 2026-12-12 by Q-092 to Q-097 (slice 5a) and Q-098, Q-104 to Q-107 (slice 5b); 2026-12-14 by Q-128, Q-129, Q-131 and Q-147 (slice 10); 2026-12-15 by Q-181 to Q-183 (slice 14) and Q-184 to Q-187 (slice 15). Changes need a questions.md entry. These are column contracts, not migrations. Migrations follow ENG-5 and run as the owner role (TEN-1).

Conventions:

- `id` columns are `bigint generated always as identity` unless stated.
- Money is `bigint` paisa; quantity is `bigint` base units. No floats or numerics for either.
- Enumerations are `text` with a `CHECK` listing the allowed values (values from flags.md where stated).
- "Insert-only" means the application role has `SELECT, INSERT` and no `UPDATE` or `DELETE` grant.
- "Read-only" means the application role has `SELECT` only.
- Timestamps are `timestamptz`; business dates are `date`.

## 1. Tenancy columns (every tenant-owned table)

| Column | Type | Null | Meaning | Rule |
|---|---|---|---|---|
| `tenant_id` | bigint | no | Owning tenant; first column of every unique key and foreign key, except the single stated exception on `enrolment_codes.code_hash` | TEN-3, ACC-1 |
| `legal_entity_id` | bigint | no | Legal entity; FK `(tenant_id, legal_entity_id)` → `legal_entities` | TEN-3, D8, ACC-1 |
| `branch_id` | bigint | no | Branch; FK `(tenant_id, branch_id)` → `branches` | TEN-3, D8, ACC-1, STK-8 |

Rules for every tenant-owned table:

- Row-level security is enabled and `FORCE`d; the application role does not own the table and has no `BYPASSRLS` (TEN-1).
- Policies compare `tenant_id` with `app.tenant_id` read through a sub-select; missing context fails closed (TEN-2).
- Tenant, legal entity and branch are set from the authenticated user, device or enrolment code, never from request data (TEN-3).

Global tables (section 3) have no tenancy columns and no row-level security, and are read-only to the application role.

## 2. Supporting tables

### `tenants`
Not tenant-owned; the application role reads only the row matching `app.tenant_id`.

| Column | Type | Null | Rule |
|---|---|---|---|
| `id` | bigint | no | TEN-1, TEN-3 |
| `tax_profile` | text, `CHECK IN ('unregistered','registered')`, default `unregistered` | no | D10 (Q-094) |
| `paid_through_date` | date | yes | SYN-4, PRM-6 (Q-078; null until billing records a payment, Q-083) |
| `max_discount_percent` | integer, `CHECK BETWEEN 0 AND 100`, default 0 | no | PRM-2 (Q-127, Q-132; the owner sets it on the store screen, column `UPDATE` for the application role; sent at the top level of `/sync/state`) |
| `name` | text, not null | no | TEN-2, SYN-5 (Q-146; set by `tenants:create --name`, default the slug; the owner changes it on the store screen, column `UPDATE` for the application role; sent as `store_name` in `/sync/state`) |
| `offline_refund_cap_paisa` | bigint, `CHECK >= 0`, default 500000 | no | RET-1 (Q-162; the owner sets it on the store screen, column `UPDATE` for the application role; sent at the top level of `/sync/state`) |
| `return_window_days` | smallint, `CHECK BETWEEN 1 AND 90`, default 90 | no | RET-1 (Q-163; the owner sets it on the store screen, column `UPDATE` for the application role; sent at the top level of `/sync/state`) |
| `batches_at_receiving` | boolean, default false | no | STK-2 (Q-175, Q-176; the owner switches it on the store screen, column `UPDATE` for the application role; while false, receiving asks for no batches and records no receipt lots) |
| `sell_through` | boolean, default false | no | STK-5 (Q-194; the owner switches it on the store screen, an audit event; column `UPDATE` for the application role; sent at the top level of `/sync/state`. While true, an online sale line beyond counted stock is allowed and flagged `SELL_THROUGH`) |
| `expiry_margin_days` | smallint, `CHECK BETWEEN 0 AND 365`, default 90 | no | SAF-1 (Q-200; the owner sets it on the store screen, an audit event; column `UPDATE` for the application role; sent at the top level of `/sync/state`; the Stock screen's "expires soon" status uses it too) |

`expires_at` of a lease is the earlier of `issued_at` + 14 days and the end of `paid_through_date` + `LICENCE_GRACE_DAYS` (config, default 7), in Asia/Karachi. While `paid_through_date` is null, only the 14-day cap applies (Q-083).

A store is **unpaid** (PRM-6, Q-218) from the end of `paid_through_date` + `LICENCE_GRACE_DAYS` in Asia/Karachi, the instant its leases end; with a null `paid_through_date` it is never unpaid. `tenants:paid-through` is the billing command. While unpaid (Q-219): every back-office document is refused (`BackOfficeDocument`, "This store is unpaid: new entries are blocked. Viewing and export still work."); master data and settings stay editable; `/sync/documents` accepts every document; `/approvals` answers 403 `store_unpaid`; `/sync/state` and `/sync/documents` carry `store_unpaid: true`. Owners and managers see a banner from the day after `paid_through_date` until the store is unpaid ("Payment due: this store becomes read-only for new entries on <date>.") and while it is unpaid ("This store is unpaid: new entries are blocked. You can still view, export and sync."; Q-221). The owner's Export data page works paid or unpaid (Q-220): CSV downloads of products with stock on hand, customers with khata balances, suppliers with dues, and sales lines and purchase lines for a date range; each download is an audit event `export.<dataset>`.

### `tenant_keys`
One X25519 recovery key pair per tenant (SYN-2, Q-047). Insert-only.

| Column | Type | Null | Rule |
|---|---|---|---|
| `tenant_id` | bigint | no | TEN-3 (primary key) |
| `recovery_public_key` | bytea, `CHECK (length = 32)` | no | SYN-2 |
| `recovery_secret_sealed` | bytea | no | SYN-2 (the private key encrypted with `RECOVERY_KEK` from the environment, libsodium secretbox, nonce prefixed; never `APP_KEY`) |
| `created_at` | timestamptz | no | SYN-2 |

Created on first need, at a device registration or a `/sync/state` pull, if missing (Q-087); never replaced. The application role may insert and select its own tenant's row; it never updates or deletes.

### `device_key_backups`
The device's SQLite database key sealed to the tenant recovery key (SYN-2, Q-048). Insert-only.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `device_id` | bigint | no | SYN-2 |
| `install_epoch` | integer | no | SYN-2 |
| `sealed_key` | bytea | no | SYN-2 (libsodium sealed box, 80 bytes) |
| `created_at` | timestamptz | no | SYN-2 |

Primary key `(tenant_id, device_id, install_epoch)`; FK to `device_epochs`. A repeat upload keeps the first row.

### `legal_entities`

| Column | Type | Null | Rule |
|---|---|---|---|
| `tenant_id` | bigint | no | TEN-3, D8 |
| `id` | bigint | no | D8 |

Primary key `(tenant_id, id)`.

### `branches`

| Column | Type | Null | Rule |
|---|---|---|---|
| `tenant_id` | bigint | no | TEN-3, D8 |
| `legal_entity_id` | bigint | no | TEN-3, D8 |
| `id` | bigint | no | D8, STK-8 |
| `code` | text, `CHECK (code ~ '^[A-Z0-9]{1,6}$')` | no | SYN-3 (branch part of the receipt number, e.g. `B2`; the owner may rename it on the store screen, column `UPDATE` for the application role, Q-164) |

Primary key `(tenant_id, id)`; unique `(tenant_id, code)`.

### `devices`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | SYN-7 |
| `code` | text | no | SYN-3 (device part of the receipt number, e.g. `W3`) |
| `current_install_epoch` | integer | no | SYN-3 (1 for a new device; incremented by each re-enrolment, Q-023) |
| `journal_status` | text, `CHECK IN ('ok','missing','failing')` | yes | SYN-2 (latest reported by the device, Q-077; null until first reported) |
| `journal_status_since` | timestamptz | yes | SYN-2 (device clock, as reported) |
| `journal_status_reported_at` | timestamptz | yes | SYN-2 (server time of the report) |
| `last_synced_at` | timestamptz | yes | STK-10 (server time of the device's latest push or `/sync/state` call; null until it first syncs; Q-106) |
| `shell_version` | text | yes | Q-176 (as reported in the latest `/sync/state` call; null until reported) |
| `shelf_mrp_since_xid` | xid8 | yes | Q-176 (set when a `/sync/state` call first reports the `shelf-mrp` capability; null while the latest call did not report it) |

Primary key `(tenant_id, id)`; unique `(tenant_id, branch_id, code)`; unique `(tenant_id, branch_id, id)`, the target of the `enrolment_codes` device FK (SYN-3, Q-023).

At registration with an unbound code, the server assigns `code` as `W{n}`, where n is one more than the highest n ever issued in that branch, retired devices included, under `SELECT … FOR UPDATE` on the branch row, taken through `lock_branch_for_device_code` (below). Codes are never reused (SYN-3, Q-051, Q-056).

### `device_epochs`
One row per registration (install, reinstall or restore). The public key lives here, because each install generates a new key, and documents signed under an earlier epoch must still verify after a restore re-send (SYN-5). When a bound enrolment code re-enrols a device, the device token of the previous epoch is revoked (Q-023; token storage is defined in slice 2).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `device_id` | bigint | no | SYN-3, SYN-7 |
| `install_epoch` | integer | no | SYN-3 |
| `public_key` | bytea, `CHECK (length = 32)` | no | SYN-7 (Ed25519) |
| `registered_at` | timestamptz | no | SYN-3 |

Primary key `(tenant_id, device_id, install_epoch)`. Insert-only.

### `enrolment_codes`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns (`branch_id` is the branch the device enrols into) | | no | SYN-3, SYN-7, TEN-3 |
| `id` | bigint | no | SYN-7 |
| `code_hash` | bytea, `CHECK (length = 32)` | no | SYN-7 (SHA-256 of the 8-character code plus a server-side pepper; the code is never stored in clear, Q-024) |
| `device_id` | bigint | yes | SYN-3, SYN-7 (set: re-enrol this existing device with a new epoch; null: create a new device with epoch 1, Q-023) |
| `created_by_user_id` | bigint | no | SYN-7, TEN-3 (manager or owner who created it) |
| `expires_at` | timestamptz | no | SYN-7 (15 minutes after creation) |
| `used_at` | timestamptz | yes | SYN-7 (single use: set once at registration) |

- Primary key `(tenant_id, id)`; FK `(tenant_id, branch_id, device_id)` → `devices(tenant_id, branch_id, id)`, so a code bound to a device always enrols into that device's own branch (SYN-3, Q-023).
- Global unique index on `(code_hash)` across all rows, used or not. This is the single stated exception to TEN-3's `tenant_id`-first rule: the code is the lookup key used before the tenant is known (TEN-3, Q-026). It lets `find_enrolment` rely on matching at most one row.
- If creating a code hits a unique violation, the server generates a new code and retries, up to 5 times (Q-026).

### Function `lock_branch_for_device_code(p_branch_id bigint)`
Takes the branch row lock for assigning a new device code, with no `UPDATE` grant on `branches` other than `UPDATE (code)` for the owner's rename (SYN-3, Q-051, Q-056, Q-164).

- `SECURITY DEFINER`, owned by `pharmica_owner`, with a fixed `search_path`; `EXECUTE` granted only to the application role.
- Runs `SELECT 1 FROM branches WHERE tenant_id = <app.tenant_id, read as in the policies> AND id = p_branch_id FOR UPDATE`, and raises an error if no row matches, so it can never lock another tenant's branch. Returns void.
- Registration calls it inside its transaction before reading the highest `W{n}`. The unique `(tenant_id, branch_id, code)` index stays as the backstop.

### Function `find_enrolment(code_hash bytea)`
The only way registration reads `enrolment_codes` before a tenant context exists (TEN-2, TEN-3, Q-024).

- `SECURITY DEFINER`, owned by the owner role, with a fixed `search_path`; `EXECUTE` granted to the application role only.
- Returns only `(tenant_id, enrolment_code_id)` for a row whose `code_hash` matches, `used_at` is null and `expires_at` is in the future; returns nothing otherwise.
- The server then sets `app.tenant_id` and continues under row-level security as normal.
- Registration claims the code atomically with `UPDATE enrolment_codes SET used_at = now() WHERE id = ? AND used_at IS NULL AND expires_at > now()`. If no row is updated, registration returns `422` (SYN-7, Q-024).
- The claim, the device or `device_epochs` row, and the device token are created in one transaction (SYN-7, Q-024).
- `POST /devices/register` is rate-limited per IP address and per code (sync-api.yaml).

## 3. Catalog tables (minimal)

Enough for slice 3 to post sales. Catalog workflows (linking queue, verification, store edits) come with the catalog slice.

### `concepts` (global, read-only)

| Column | Type | Null | Rule |
|---|---|---|---|
| `id` | bigint | no | CAT-1 |
| `ingredients` | text | no | CAT-1 |
| `strength` | text | no | CAT-1 |
| `form` | text | no | CAT-1 |

Primary key `id`. Classification is not stored on the concept; it lives per rule version in `concept_classifications` (CAT-2, RX-2, Q-027).

### `rule_versions` (global, read-only)

| Column | Type | Null | Rule |
|---|---|---|---|
| `id` | bigint | no | RX-2 |
| `code` | text | no | RX-2 (e.g. `PB_DR_2007`, `PB_DRAFT_2026`) |
| `name` | text | no | RX-2 |
| `verified` | boolean | no | RX-2 (false for a draft held as unverified until gazetted) |
| `in_force_from` | date | yes | RX-2 (null: not in force) |

- Primary key `id`; unique `(code)`.
- Exactly one row is in force at a time (Q-027).
- `CHECK (in_force_from IS NULL OR verified)`: an unverified version is never in force (Q-231).
- Slice 19's migration adds `PB_DR_2007` (verified, in force) and `PB_DRAFT_2026` (unverified, not in force). `in_force_from` is the day the version took effect in the product, not a legal commencement date.

### `concept_classifications` (global, read-only)

| Column | Type | Null | Rule |
|---|---|---|---|
| `concept_id` | bigint | no | CAT-2 |
| `rule_version_id` | bigint | no | CAT-2, RX-2 |
| `capture_level` | text, `CHECK IN ('none','acknowledgement','prescription_reference','full_record')` | no | CAT-2, RX-1 |
| `controlled` | boolean | no | CAT-2, SAF-4 |
| `medicinal` | boolean | no | CAT-2 (Q-229) |
| `licence_restriction` | text, `CHECK IN ('none','form_9_only')` | no | CAT-2 (Q-229; stored only, no warning is raised yet, Q-233) |
| `qp_supervision` | boolean | no | CAT-2 (Q-229) |
| `verified_by` | text | no | CAT-2 (the contracted pharmacist who verified it: name and registration number, Q-228) |
| `verified_at` | timestamptz | no | CAT-2 (the start, in Asia/Karachi, of the day the pharmacist signed) |

- Primary key `(concept_id, rule_version_id)`; FKs `concept_id` → `concepts`, `rule_version_id` → `rule_versions`.
- `CHECK (controlled = (capture_level = 'full_record'))` (RX-1, Q-229).
- `CHECK (medicinal OR (capture_level = 'none' AND NOT controlled AND licence_restriction = 'none' AND NOT qp_supervision))` (Q-229).
- Written only by `concepts:classify` as the owner role, from the pharmacist's worksheet (Q-228). A product takes its concept's classification as soon as Netrex staff link it (Q-232).
- Posting reads the classification for the rule version in force. `CAPTURE_INCOMPLETE` records that rule version's `code` in its flag details (Q-027).

### `concept_classification_history` (global, no grant to the application role)

Every classification as verified (CAT-2, RX-2, Q-230), written in the same transaction as the current row. Insert-only: a trigger refuses `UPDATE` and `DELETE`, for the owner role too.

| Column | Type | Null | Rule |
|---|---|---|---|
| `id` | bigint identity, primary key | no | CAT-2 |
| `concept_id`, `rule_version_id`, `capture_level`, `controlled`, `medicinal`, `licence_restriction`, `qp_supervision`, `verified_by`, `verified_at` | as in `concept_classifications` | no | CAT-2, RX-2 |
| `recorded_at` | timestamptz | no | CAT-2 |
| `recorded_by_staff_user_id` | bigint, FK `staff_users` | no | PRM-4 (Q-193) |

### `products` (global, read-only)

| Column | Type | Null | Rule |
|---|---|---|---|
| `id` | bigint | no | CAT-1 |
| `concept_id` | bigint | yes | CAT-2, CAT-3 (null: not linked to a verified concept; sells as medicinal, flagged `UNLINKED_PRODUCT`) |
| `brand_name` | text | no | CAT-1 |
| `manufacturer` | text | no | CAT-1, SAF-4 |
| `registration_number` | text | yes | CAT-1 |
| `is_suspense` | boolean | no | TXN-1 (the one global suspense product for unknown product references) |

- Primary key `id`; FK `concept_id` → `concepts`.
- Partial unique index on `(is_suspense) WHERE is_suspense`: exactly one suspense product.

### `packs` (global, read-only)

| Column | Type | Null | Rule |
|---|---|---|---|
| `id` | bigint | no | CAT-1 |
| `product_id` | bigint | no | CAT-1 |
| `gtin` | text | yes | CAT-1, CAT-3 |
| `pack_units` | integer, `CHECK (> 0)` | no | CAT-1, STK-1 |
| `conversion_version` | integer, `CHECK (> 0)` | no | STK-1 |
| `reference_mrp_paisa` | bigint | no | CAT-1 |
| `catalog_trade_price_paisa` | bigint | yes | CAT-1, STK-6 (TP used for a new product's quick-receive) |
| `pack_name` | text | yes | CAT-1 (Q-147; for example "Strip", "Box", "Bottle"; filled by `catalog:import` from the CSV, a blank cell stored as null; the counter shows "Pack of N" when null) |

- Primary key `id`; FK `product_id` → `products`.
- A pack row's conversion is never changed once used: a new conversion is a new row with the next `conversion_version` (STK-1).

### `tenant_products`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, STK-8 |
| `product_id` | bigint | no | STK-7 |
| `activated_at` | timestamptz | yes | STK-7 |
| `trade_price_paisa` | bigint | yes | STK-6, STK-7 (last trade price, for `trade_price_units` base units: one pack; updated by each invoice line's billed rate, Q-093) |
| `trade_price_units` | integer, `CHECK (> 0)` | yes | STK-6, STK-7 (Q-093; set whenever `trade_price_paisa` is set) |
| `pinned_at` | timestamptz | yes | Q-136 (set when an owner or manager turns on "Show on counter" for the branch, cleared when turned off; the counter shows pinned products first, oldest `pinned_at` first) |

- Primary key `(tenant_id, branch_id, product_id)`; FK `product_id` → `products`.
- `CHECK (activated_at IS NULL OR trade_price_paisa IS NOT NULL)`: a product needs a trade price when it is activated (STK-7).
- The application role may update `activated_at`, so a product first received on an invoice can be activated later (Q-121).
- The application role may insert a row and update `pinned_at`, so a product with no row yet can be pinned (Q-136).
- `change_xid` (xid8, set by trigger on insert and update, as on `products`) re-sends a product in an incremental `/sync/state` when its pin changes (Q-136).

### `batches`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, STK-8 |
| `id` | bigint | no | STK-2 |
| `product_id` | bigint | no | CAT-1, STK-2 |
| `number` | text | no | CAT-1 |
| `expiry` | date | no | CAT-1, SAF-1 |
| `printed_mrp_paisa` | bigint | no | CAT-1, SAF-2 (authoritative MRP) |

- Primary key `(tenant_id, id)`; unique `(tenant_id, branch_id, product_id, number, expiry)`.
- `presumed_gone` and `recalled` in `/sync/state` are derived (STK-2, RX-5; §19i), not stored here.

### `customers`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, ACC-1 |
| `id` | bigint | no | ACC-1 |
| `client_uuid` | uuid | yes | SYN-1 (set when created offline on a device, Q-008) |
| `name` | text | no | ACC-1 |
| `phone` | text, `CHECK (phone ~ '^[0-9]+$')` | yes | ACC-1 (digits only, Q-128) |
| `credit_limit_paisa` | bigint, `CHECK (>= 0)` | no | SYN-1 (0 for a customer created offline until approved, Q-008) |
| `is_suspense` | boolean | no | TXN-1 (the tenant's suspense customer for unknown customer references) |
| `change_xid` | xid8 | no | SYN-5 (change tracking for `credit_limits`, Q-066) |

- Primary key `(tenant_id, id)`.
- Unique `(tenant_id, client_uuid)` where `client_uuid` is not null.
- Partial unique index on `(tenant_id, phone) WHERE phone IS NOT NULL`: one customer per phone number in a tenant (Q-128). The migration first lists the tenants and phone numbers held by more than one customer (compared as digits only) and stops without changing anything while any exist; they are merged by hand before it runs again (Q-128).
- Partial unique index on `(tenant_id) WHERE is_suspense`: one suspense customer per tenant. Posting gets or creates it inside the posting transaction (`INSERT … ON CONFLICT DO NOTHING` on this index, then select), with the legal entity and branch of the document being posted (Q-046).
- A customer created offline (`customer.kind` `new` in a sale) is created at posting: `INSERT … ON CONFLICT DO NOTHING` on `(tenant_id, client_uuid)`, then select, with the name and phone from the document, the legal entity and branch of the document being posted, `credit_limit_paisa` 0 and `is_suspense` false. A later document carrying the same `client_uuid` reuses the row; its name and phone are not updated (Q-069).
- The phone from the document is stored as its digits only, null when it has none (Q-128). When another customer of the tenant already has that phone, nothing is inserted and the document posts against that existing customer; its name and phone are not updated (Q-128, Q-069). Posting therefore takes, in order: the row with the document's `client_uuid`, else the row with its phone, else a new row (`INSERT … ON CONFLICT DO NOTHING`, then select by `client_uuid` or phone).

### `users` (amended in slice 7)
Slice 2 defines `users`. Slice 7 adds:

| Column | Type | Null | Rule |
|---|---|---|---|
| `pin_hash` | text | yes | SYN-7 (Argon2id PHC string from PHP `password_hash(PASSWORD_ARGON2ID)`; PINs are 4 to 6 digits; set by `users:set-pin {tenant} {email}`, Q-079) |
| `change_xid` | xid8 | no | SYN-5, SYN-7 (change tracking, below) |

Slice 8 adds `disabled_at` (timestamptz, null; Q-111): a disabled user cannot log in and has `pin_hash` cleared; an open back-office session of a disabled user ends at its next request (Q-119). No user may disable themselves or change their own role, and the last enabled owner of a tenant cannot be disabled or given another role (Q-122). The owner creates users and changes roles; owners and managers set or clear PINs for cashiers and QPs (Q-111). A password has at least 8 characters (Q-261). Everyone changes their own with the current one; the owner sets anyone else's in the store; an enabled owner who is locked out gets an emailed link that works once, for 60 minutes, with its token hashed in the cache (Q-262). A changed password ends the user's other sessions. The owner can give a user a `name` too. The application role gets `INSERT` and column `UPDATE (role, password_hash, pin_hash, disabled_at)` on `users`, and column `UPDATE (tax_profile)` on `tenants` for the owner's store screen (Q-110). Tenants are created and `paid_through_date` is set only by operator commands run as the owner role (`tenants:create`, `tenants:paid-through`; Q-109, Q-110); global catalog rows only by `catalog:import` (Q-113).

Slice 10 adds (Q-131):

| Column | Type | Null | Rule |
|---|---|---|---|
| `name` | text, `CHECK (char_length(name) BETWEEN 1 AND 80)` | yes | PRM-1 (display name; null until the user sets one, Q-131) |
| `photo` | bytea, `CHECK (octet_length(photo) <= 204800)` | yes | PRM-1 (the user's photo, a square image of at most 200 KB, stored as sent, Q-131) |

A user changes their own `name` and `photo` from the POS, online, checked with their PIN (`POST /users/profile` in sync-api.yaml); role and PIN stay back-office only (Q-131). The application role gets column `UPDATE (name, photo)` on `users`, added to the grants above. Either change sets `users.change_xid`, so the user is re-sent in `cashiers`.

`/sync/state` `cashiers` lists the users of the device's branch with a non-null `pin_hash` and null `disabled_at`, with their `role`; `name` is `users.name`, or `email` while it is null, and `photo` is `users.photo` (Q-079, Q-088, Q-131).

### Change tracking for `/sync/state` (SYN-5, Q-054)

Every table that `/sync/state` serves (`products`, `packs`, `batches`, `stock_balances`, for product classification `rule_versions` and `concept_classifications` (Q-055), and for `credit_limits` `customers` and `khata_balances` (Q-066), for `cashiers` `users` (Q-079), and `promo_codes` (Q-129)) has:

| Column | Type | Null | Rule |
|---|---|---|---|
| `change_xid` | xid8 | no | SYN-5 (set by a trigger to `pg_current_xact_id()` on insert and update) |

- An index on `change_xid` (for tenant tables, `(tenant_id, change_xid)`).
- Not the system `xmin` column and not a sequence.
- The cursor is `pg_snapshot_xmin(pg_current_snapshot())`, taken in the same read transaction as the pull. A pull returns rows with `change_xid >= cursor`; duplicates are expected.
- `deletions` stays an empty list until a slice deletes synced rows; `state_deletions` is built then. Exception (Q-116): `cashier` deletions are worked out from `users.change_xid` (a user of the branch changed since the cursor who is now disabled or has no PIN), with no table.
- A product is re-sent when its own `change_xid` or its concept's classification `change_xid` (under the rule version in force) is at or above the cursor; a change to which rule version is in force re-sends every product (Q-055).
- A product with no concept, or whose concept has no classification under the rule version in force, is sent and posted as `capture_level` `acknowledgement`, `controlled` false (Q-055).
- A customer is re-sent in `credit_limits` when its own `change_xid` or its `khata_balances` row's `change_xid` is at or above the cursor. The suspense customer is never sent (Q-066).

## 4. `inbox` (stage 1)

Insert-only. Holds the exact bytes first sent (TXN-1, TXN-2).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | TEN-3 (the `inbox_id` in the acknowledgement) |
| `device_id` | bigint | no | TXN-1, TXN-2 |
| `doc_id` | uuid | no | TXN-2 |
| `doc_type` | text, `CHECK IN ('sale','payout','shift_close','khata_payment')` | no | TXN-1 (clear-text copy, Q-003, Q-063, Q-064, Q-158) |
| `schema_version` | integer | no | TXN-4 (clear-text copy) |
| `install_epoch` | integer | no | SYN-3, TXN-1 (clear-text copy) |
| `device_sequence` | bigint | no | TXN-1 (clear-text copy) |
| `raw_bytes` | bytea | no | TXN-1 (read only through `signed_document` and `signed_bytes`, §19j) |
| `signature` | bytea, `CHECK (length = 64)` | no | TXN-1, SYN-7 |
| `sha256` | bytea, `CHECK (length = 32)` | no | TXN-2 |
| `received_at` | timestamptz | no | TXN-1 |

- Primary key `(tenant_id, id)`.
- Unique `(tenant_id, device_id, doc_id)`, used by `INSERT … ON CONFLICT DO NOTHING` (TXN-2).
- Index `(tenant_id, device_id, install_epoch, device_sequence)`, not unique: a fork can produce two rows for one sequence (SYN-7).

## 5. `document_postings` (stage 2 status)

One row per inbox row, updated as stage 2 runs. The inbox itself stays insert-only (TXN-1, Q-011).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `inbox_id` | bigint | no | TXN-1 |
| `status` | text, `CHECK IN ('pending','posted','posted_flagged','review','held')` | no | TXN-1, TXN-5 |
| `review_reason` | text, `CHECK IN` review reasons in flags.md | yes | TXN-1 |
| `attempts` | integer | no | TXN-1 (the sweeper re-queues unposted rows) |
| `posted_at` | timestamptz | yes | ACC-5, TXN-5 |

Primary key `(tenant_id, inbox_id)`; FK `(tenant_id, inbox_id)` → `inbox`.

## 6. `sync_conflicts`

Insert-only. Same `doc_id`, different hash (TXN-2, Q-012). Separate from the audit log.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | TXN-2 |
| `device_id` | bigint | no | TXN-2 |
| `doc_id` | uuid | no | TXN-2 |
| `existing_sha256` | bytea, length 32 | no | TXN-2 |
| `new_sha256` | bytea, length 32 | no | TXN-2 |
| `new_raw_bytes` | bytea | no | TXN-2 (no `SELECT` for the application role, §19j) |
| `received_at` | timestamptz | no | TXN-2 |

Primary key `(tenant_id, id)`.

## 7. `documents`

Insert-only. One row per posted document of any type, from a device or the back office (Q-025). Stage 2 creates the row for each device document in the same transaction as its movements, flags and posting facts (TXN-5).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, ACC-1 |
| `id` | bigint | no | TXN-5 |
| `doc_type` | text, `CHECK IN ('sale','payout','shift_close','khata_payment','return','sale_void','sale_cancel','purchase','quick_receive','opening_stock','stock_count','quarantine_release','quarantine_write_off','supplier_return','supplier_return_credit','supplier_return_cancel','supplier_payment','recall_pull')` | no | TXN-1 (`recall_pull` is a back-office document, Q-225, slice 25; later slices add their types; Q-063, Q-064, Q-158, Q-162; the `supplier_return` types are back-office documents, RET-4, slice 13b; `supplier_payment` is a back-office document, Q-182, slice 14; `purchase`, `quick_receive`, `opening_stock` and `stock_count` are back-office documents, Q-093) |
| `source` | text, `CHECK IN ('device','back_office')` | no | TXN-1 |
| `inbox_id` | bigint | yes | TXN-1 (set for device documents) |
| `created_by_user_id` | bigint | yes | AUD-1 (set for back-office documents) |
| `occurred_at` | timestamptz | no | ACC-5 |
| `business_date` | date | no | ACC-5, SYN-8 |
| `posted_at` | timestamptz | no | ACC-5 |
| `customer_id` | bigint | yes | ACC-1 (slice 11, Q-158: set at posting for a sale with a customer, the suspense customer included, and for a khata payment; from slice 12 also for a return, void or cancellation with a customer (Q-162); null for every other document and for rows posted before slice 11) |

- Primary key `(tenant_id, id)`.
- FK `(tenant_id, customer_id)` → `customers`; index `(tenant_id, customer_id, occurred_at)` where `customer_id` is not null (the web Customers list's last bill, Q-158).
- Unique `(tenant_id, inbox_id)` where `inbox_id` is not null; FK `(tenant_id, inbox_id)` → `inbox`.
- `CHECK ((source = 'device') = (inbox_id IS NOT NULL))`.
- Posted documents are never edited; corrections are new documents (TXN-3).
- A sale's optional `bill_name` and `promo_code` (sale.schema.json) are stored on the sale as sent, in its signed bytes (`inbox.raw_bytes`). `promo_code` is the code text, with no foreign key to `promo_codes`: a code may later be changed or deactivated, and the posted sale keeps what was applied (Q-128, Q-129).

## 8. `stock_movements`

Insert-only. The source of truth for stock (STK-1).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, STK-8 |
| `id` | bigint | no | STK-1 |
| `product_id` | bigint | no | STK-1 |
| `batch_id` | bigint | yes | STK-2 (null when the batch is unconfirmed) |
| `stock_state` | text, `CHECK IN ('saleable','quarantine','with_supplier','written_off')` | no | STK-4 |
| `quantity_base_units` | bigint, `CHECK (<> 0)` | no | STK-1 (signed: positive in, negative out) |
| `document_id` | bigint | no | TXN-5 (Q-025) |
| `source_line_id` | uuid | yes | TXN-5, TXN-3 |
| `occurred_at` | timestamptz | no | ACC-5 |
| `business_date` | date | no | ACC-5 |
| `posted_at` | timestamptz | no | ACC-5 |

- Primary key `(tenant_id, id)`.
- FKs `(tenant_id, document_id)` → `documents`, `product_id` → `products`, `(tenant_id, batch_id)` → `batches`.
- Written in the same transaction as its document (TXN-5).

## 9. `stock_balances`

A projection of `stock_movements`, updated in the same transaction as each movement and recomputed nightly with an alert on any difference (STK-1). Batch is recorded only on movements (Q-013).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, STK-8 |
| `product_id` | bigint | no | STK-1 |
| `stock_state` | text, same `CHECK` as movements | no | STK-4 |
| `quantity_base_units` | bigint | no | STK-1, STK-5 (may be negative) |

Primary key `(tenant_id, branch_id, product_id, stock_state)`. Rows are locked in sorted product order when posting (STK-9).

## 10. `document_flags`

Insert-only (TXN-1, Q-018).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | TXN-1 |
| `document_id` | bigint | no | TXN-1 (Q-025) |
| `line_id` | uuid | yes | TXN-3 (null for document-level flags) |
| `code` | text, `CHECK IN` flag codes in flags.md | no | rule of the code (flags.md) |
| `details` | jsonb | yes | TXN-1 |

Primary key `(tenant_id, id)`; FK `(tenant_id, document_id)` → `documents`.

## 11. `posting_facts`

Insert-only. Every amount derived at posting (STK-3, Q-006, Q-018).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, ACC-1 |
| `id` | bigint | no | STK-3 |
| `document_id` | bigint | no | STK-3 (Q-025) |
| `line_id` | uuid | yes | STK-3, TXN-3 (null for `CASH_ROUNDING`) |
| `product_id` | bigint | yes | STK-3 (null for `CASH_ROUNDING`) |
| `category` | text, `CHECK IN` posting-fact categories in flags.md | no | STK-3 |
| `amount_paisa` | bigint | no | STK-3 |

Primary key `(tenant_id, id)`; FK `(tenant_id, document_id)` → `documents`.

## 12. `khata_entries`

Insert-only. The khata (customer credit) sub-ledger (ACC-1, Q-065).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, ACC-1 |
| `id` | bigint | no | ACC-1 |
| `customer_id` | bigint | no | ACC-1 |
| `document_id` | bigint | no | ACC-1, TXN-5 |
| `amount_paisa` | bigint, `CHECK (<> 0)` | no | ACC-1 (signed: positive owed, negative paid) |
| `occurred_at` | timestamptz | no | ACC-5 |
| `business_date` | date | no | ACC-5 |
| `posted_at` | timestamptz | no | ACC-5 |

- Primary key `(tenant_id, id)`.
- FKs `(tenant_id, customer_id)` → `customers`, `(tenant_id, document_id)` → `documents`.
- A sale's `udhaar` tender writes one positive entry for the sale's customer (the existing customer, the customer created offline, or the suspense customer for an unknown customer), in the posting transaction (ACC-1, TXN-5). A khata payment (khata_payment.schema.json, slice 11) writes one negative entry of its `amount_paisa` for its customer (the suspense customer for an unknown one, flagged `UNKNOWN_CUSTOMER`), in the posting transaction (Q-158). A `return`, `sale_void` or `sale_cancel` writes one entry per `udhaar` tender, negative for a refund taken off the khata (positive for an exchange put on khata) (Q-162).

## 13. `khata_balances`

A projection of `khata_entries` per customer, updated in the same transaction as each entry (like `stock_balances`, Q-065).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, ACC-1 (those of the customer) |
| `customer_id` | bigint | no | ACC-1 |
| `balance_paisa` | bigint | no | ACC-1, SYN-1 (sum of the customer's entries) |
| `change_xid` | xid8 | no | SYN-5 (Q-066) |

- Primary key `(tenant_id, customer_id)`; FK `(tenant_id, customer_id)` → `customers`.
- The row is locked when posting (`INSERT … ON CONFLICT … DO UPDATE`).
- `CREDIT_LIMIT_EXCEEDED` is raised when the balance after the sale's udhaar entry is greater than the customer's `credit_limit_paisa`; the sale still posts (Q-021, Q-068).

## 14. `tender_entries`

Insert-only. The cash and tender sub-ledger together; cash is method `cash` (ACC-1, ACC-4, Q-065).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, ACC-1 |
| `id` | bigint | no | ACC-4 |
| `document_id` | bigint | no | ACC-1, TXN-5 |
| `device_id` | bigint | no | SYN-6 |
| `shift_id` | uuid | no | SYN-6 (the envelope's `shift_id`) |
| `method` | text, `CHECK IN ('cash','card','jazzcash','easypaisa','raast')` | no | ACC-4 |
| `amount_paisa` | bigint, `CHECK (<> 0)` | no | ACC-4 (signed: positive into the till or account, negative out) |
| `reference` | text | yes | ACC-4 (set for non-cash tenders) |
| `occurred_at` | timestamptz | no | ACC-5 |
| `business_date` | date | no | ACC-5 |
| `posted_at` | timestamptz | no | ACC-5 |

- Primary key `(tenant_id, id)`; FK `(tenant_id, document_id)` → `documents`.
- Index `(tenant_id, device_id, shift_id)`.
- A sale writes one positive entry per tender except `udhaar`, which goes to `khata_entries`. A pay-out writes one negative `cash` entry for its `amount_paisa` (Q-063). A khata payment writes one positive entry for its tender's method, `amount_paisa` and reference (Q-158). A `return`, `sale_void` or `sale_cancel` writes one entry per non-`udhaar` tender with its signed amount: negative for cash paid back, positive for what an exchange collected (Q-162).
- `TENDER_MISMATCH` is raised when a sale's tenders (all methods, `udhaar` included) do not add up to `total_paisa`; the sale still posts. A non-zero `cash_rounding_paisa` writes a `CASH_ROUNDING` posting fact (Q-068).

## 15. `shift_closings`

Insert-only. The device's shift closing as sent; the server does not recompute it until reconciliation (SYN-6, ACC-2, Q-064).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, ACC-1 |
| `id` | bigint | no | SYN-6 |
| `document_id` | bigint | no | SYN-6, TXN-5 |
| `device_id` | bigint | no | SYN-6 |
| `shift_id` | uuid | no | SYN-6 (the envelope's `shift_id`) |
| `cashier_user_id` | bigint | no | AUD-1 |
| `opened_at` | timestamptz | no | SYN-6 |
| `opening_float_paisa` | bigint | no | SYN-6 |
| `expected_cash_paisa` | bigint | no | SYN-6 |
| `counted_cash_paisa` | bigint | no | SYN-6 |
| `variance_paisa` | bigint | no | SYN-6 |
| `tender_totals` | jsonb | no | SYN-6, ACC-4 (as sent) |
| `sale_count` | integer | no | SYN-6 |
| `payout_total_paisa` | bigint | no | SYN-6 |
| `refund_total_paisa` | bigint | no | SYN-6 (0 until returns, Q-067; from schema version 4 the cash refunds, Q-162) |
| `khata_payment_count` | integer | yes | SYN-6 (schema version 3, Q-158; null for versions 1 and 2) |
| `khata_payment_totals` | jsonb | yes | SYN-6, ACC-4 (schema version 3, as sent, Q-158; null for versions 1 and 2) |
| `return_count` | integer | yes | SYN-6, RET-1 (schema version 4, Q-162; null for versions 1 to 3) |
| `void_count` | integer | yes | SYN-6, RET-3 (schema version 4; null before) |
| `cancel_count` | integer | yes | SYN-6, RET-3 (schema version 4; null before) |
| `khata_refund_total_paisa` | bigint | yes | SYN-6, ACC-1 (schema version 4; null before) |

- Primary key `(tenant_id, id)`; unique `(tenant_id, document_id)`; FK `(tenant_id, document_id)` → `documents`.
- Index `(tenant_id, device_id, shift_id)`.

## 16. `product_costs` (slice 5a)

The cost state per product and branch (STK-3, STK-7, Q-092). Method and rounding: `docs/worked-examples/costing.md`. Updated in the same transaction as the movements it reflects; the quantity is the saleable `stock_balances` row.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, STK-8 |
| `product_id` | bigint | no | STK-3 |
| `counted` | boolean, default false | no | STK-7 (Q-097: activated products start uncounted) |
| `value_paisa` | bigint | no | STK-3 (stock value; kept 0 and ignored while uncounted) |
| `rate_amount_paisa` | bigint | yes | STK-3, STK-7 (the rate used when quantity ≤ 0, and always for an uncounted product) |
| `rate_units` | bigint, `CHECK (> 0)` | yes | STK-3 (set whenever `rate_amount_paisa` is set) |
| `change_xid` | xid8 | no | SYN-5 (change tracking) |

Primary key `(tenant_id, branch_id, product_id)`. Rows are locked with the `stock_balances` rows, in sorted product order (STK-9). Without a row, a product is uncounted with the activation trade price as its rate.

## 17. Purchases and quick-receives (slice 5a)

Back-office documents created by an owner or manager and posted at once, in one transaction with their movements and posting facts (STK-6, Q-093). Receiving is online only.

### `suppliers`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | STK-6 |
| `name` | text | no | STK-6 |

Primary key `(tenant_id, id)`; unique `(tenant_id, name)`.

### `supplier_invoices`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | STK-6 |
| `document_id` | bigint | no | TXN-5 (`doc_type` `purchase`) |
| `supplier_id` | bigint | no | STK-6 |
| `invoice_number` | text | no | STK-6 |
| `invoice_date` | date | no | STK-6 |
| `reissue_confirmed_by_user_id` | bigint | yes | STK-6 (Q-096: a manager or owner confirmed a re-issue) |
| `tax_profile` | text | no | D10 (the tenant's profile when posted) |

Primary key `(tenant_id, id)`; unique `(tenant_id, document_id)`. Partial unique `(tenant_id, supplier_id, invoice_number, invoice_date) WHERE reissue_confirmed_by_user_id IS NULL`: a duplicate is refused unless confirmed as a re-issue (Q-096). Insert-only.

### `supplier_invoice_lines`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `supplier_invoice_id` | bigint | no | STK-6 |
| `line_no` | integer | no | STK-6 |
| `product_id` | bigint | no | STK-3 |
| `pack_id` | bigint | no | STK-1 (the pack billed; its `pack_units` converts to base units) |
| `billed_packs` | integer, `CHECK (> 0)` | no | STK-3 |
| `bonus_packs` | integer, `CHECK (>= 0)` | no | STK-3 |
| `rate_paisa` | bigint, `CHECK (>= 0)` | no | STK-3 (billed rate per pack, the new trade price) |
| `discount_paisa` | bigint, `CHECK (>= 0)` | no | STK-3 |
| `tax_paisa` | bigint, `CHECK (>= 0)` | no | STK-3, D10 |
| `quick_receive_line_id` | bigint | yes | STK-6 (Q-095: the quick-receive line it settles) |
| `batch_id` | bigint | yes | STK-2 |

Primary key `(tenant_id, supplier_invoice_id, line_no)`. Insert-only. A line that settles a quick-receive line covers at least its quantity; extra units are received as normal, fewer are refused (Q-095). A quick-receive line is settled at most once.

### `quick_receives` and `quick_receive_lines`

`quick_receives`: tenancy columns, `id`, `document_id` (`doc_type` `quick_receive`), `supplier_id`, `received_at` (timestamptz), `unmatched_flagged_at` (timestamptz, null until flagged, Q-095). Primary key `(tenant_id, id)`.

`quick_receive_lines`: tenancy columns, `id`, `quick_receive_id`, `product_id`, `pack_id`, `packs` (integer `> 0`), `rate_paisa` (the trade price used: the last trade price, or the catalog TP for a new product, per pack), `batch_id` (null allowed). Primary key `(tenant_id, id)`. Insert-only except `quick_receives.unmatched_flagged_at`.

## 18. Opening stock and counts (slice 5b)

Back-office documents (`opening_stock`, `stock_count`) created by an owner or manager and posted at once (STK-7, STK-10, Q-093, Q-098). Valuation: `docs/worked-examples/costing.md` rule 11, E11, E12, E14 to E17. Insert-only.

### `stock_counts`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | STK-10 |
| `document_id` | bigint | no | TXN-5 (`doc_type` `opening_stock` or `stock_count`) |
| `started_at` | timestamptz | no | STK-10 (server time the count screen was opened; for the stale-device warning) |
| `counted_at` | timestamptz | no | STK-10 (server time it was posted, Q-098) |

Primary key `(tenant_id, id)`; unique `(tenant_id, document_id)`.

### `stock_count_lines`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `stock_count_id` | bigint | no | STK-10 |
| `product_id` | bigint | no | STK-7 |
| `counted_units` | bigint, `CHECK (>= 0)` | no | STK-7, STK-10 |
| `ledger_units` | bigint | no | STK-10 (saleable quantity when posted) |
| `first_count` | boolean | no | STK-7 (true: the product was uncounted and this count set its opening stock) |
| `rate_amount_paisa` | bigint | yes | STK-7, ACC-2 (Q-265; the rate a first count valued its units at, for `rate_units` base units; null for a later count) |
| `rate_units` | integer, `CHECK (> 0)` | yes | STK-7, ACC-2 (Q-265; set whenever `rate_amount_paisa` is) |

Primary key `(tenant_id, stock_count_id, product_id)`.

### `stock_count_marks`

Every device's posted-through mark when the count posted (STK-10, Q-098): tenancy columns, `stock_count_id`, `device_id`, `install_epoch`, `posted_through_sequence` (bigint, 0 when none). Primary key `(tenant_id, stock_count_id, device_id, install_epoch)`.

### `stock_count_adjustments`

One row per late bill line that adjusted a count (Q-098): tenancy columns, `stock_count_id`, `product_id`, `sale_document_id`, `line_id` (uuid), `units`, `amount_paisa`. Primary key `(tenant_id, sale_document_id, line_id, stock_count_id)`. The adjustment's movement and posting fact (`COUNT_VARIANCE`, or `OPENING_BALANCE` for a first count) belong to the late sale's document, in the same transaction (TXN-5). A sale line adjusts only the latest count of its product that it happened before.

## 19. Promo codes (slice 10)

### `promo_codes`

Promo codes for the counter (Q-129). The owner or a manager creates and changes them in the back office; devices get them in `/sync/state` `promo_codes` and apply them offline. No per-customer use limits.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 (from the user who created the code) |
| `id` | bigint | no | PRM-2 |
| `code` | text, `CHECK (code ~ '^[A-Z0-9]{1,20}$')` | no | PRM-2 (upper case; the counter upper-cases and trims what is typed, Q-129) |
| `percent_off` | integer, `CHECK BETWEEN 1 AND 100` | no | PRM-2 (whole percent, Q-129) |
| `cap_paisa` | bigint, `CHECK (> 0)` | no | PRM-2 (the cap, entered in rupees in the back office and stored as paisa, Q-129) |
| `valid_from` | date | no | PRM-2 (business date, inclusive, Q-129) |
| `valid_to` | date | no | PRM-2 (business date, inclusive, Q-129) |
| `active` | boolean, default true | no | PRM-2 (Q-129) |
| `created_at`, `updated_at` | timestamptz | no | AUD-1 |
| `change_xid` | xid8 | no | SYN-5 (change tracking, section 3) |

- Primary key `(tenant_id, id)`; unique `(tenant_id, code)`.
- `CHECK (valid_to >= valid_from)`.
- Row-level security as for every tenant-owned table (section 1).
- The application role has `SELECT, INSERT` and column `UPDATE (percent_off, cap_paisa, valid_from, valid_to, active, updated_at)`; no `DELETE`. `code` is never changed, so a posted sale's `promo_code` keeps meaning the code it applied. A code is retired by setting `active` false, which re-sends it; it is never deleted (Q-129).
- Only an owner or manager writes it, in the back office (Q-129).

## 19a. Customers on the web (slice 11)

The owner or a manager edits a customer's `name`, `phone` and `credit_limit_paisa` on the back-office Customers screen (Q-158). The application role gets column `UPDATE (name, phone, credit_limit_paisa)` on `customers`; no `DELETE`. The phone is stored as digits only and stays unique per tenant (Q-128): a phone held by another customer is refused with the other customer's name. The suspense customer is not listed and cannot be edited. The change re-sends the customer in `credit_limits` (its `change_xid`). `client_uuid` and `is_suspense` never change.

## 19b. Returns, voids, cancellations and approvals (slice 12)

### `sale_bills`

Insert-only, except `change_xid`. One row per posted sale and per exchange (a `return` with `new_lines`), written in its posting transaction, so every counter can find any receipt of the store for 90 days (RET-1, Q-162). Sales posted before slice 12 have no row.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RET-1 |
| `document_id` | bigint | no | RET-1 |
| `doc_id` | uuid | no | RET-1 (the envelope's `doc_id`, which returns name as `original.sale_doc_id`) |
| `device_id` | bigint | no | RET-1, RET-3 |
| `receipt_number` | text | no | RET-1 |
| `occurred_at` | timestamptz | no | RET-1 |
| `customer_id` | bigint | yes | ACC-1 |
| `total_paisa` | bigint | no | RET-1 |
| `udhaar_paisa` | bigint, `CHECK >= 0` | no | RET-1 (the bill's udhaar tenders, the most a refund takes off khata, Q-162) |
| `voided` | boolean, default false | no | RET-3 (set by a posted void or cancellation; the only column updated besides `change_xid`) |
| `change_xid` | xid8 | no | SYN-5 |

- Primary key `(tenant_id, id)`; unique `(tenant_id, device_id, doc_id)` (a `doc_id` is unique per device, TXN-2); index `(tenant_id, doc_id)`; index `(tenant_id, branch_id, occurred_at)`; FK `(tenant_id, document_id)` → `documents`.
- A return, void or cancellation finds its bill by `original.sale_doc_id`; if two counters' bills share that `doc_id`, the one whose `receipt_number` matches `original.receipt_number`, else the first posted.

### `sale_lines`

One row per sale line (and per exchange new line), written with its `sale_bills` row.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `line_id` | uuid | no | RET-1 (the line's `line_id`) |
| `sale_bill_id` | bigint | no | RET-1 |
| `product_id` | bigint | no | RET-1 (the product it posted against, the suspense product included) |
| `batch_id` | bigint | yes | STK-2 |
| `pack_units` | integer | no | RET-1 |
| `quantity_base_units` | bigint | no | RET-1 |
| `paid_paisa` | bigint | no | RET-1 (`line_amount_paisa` - `discount_paisa`) |
| `cost_paisa` | bigint | no | RET-1 (the line's COGS fact; 0 when it posted with `NO_COST`) |
| `returned_base_units` | bigint, default 0 | no | RET-1 (units returned, voided or cancelled so far; may exceed `quantity_base_units`, flagged `DOUBLE_REFUND`) |
| `returned_cost_paisa` | bigint, default 0 | no | RET-1 (cost already reversed, so the last return takes the remainder) |
| `change_xid` | xid8 | no | SYN-5 (set on insert and when `returned_*` changes; the line's bill is re-sent) |

- Primary key `(tenant_id, sale_bill_id, line_id)` (a `line_id` is only unique within its document); FK `(tenant_id, sale_bill_id)` → `sale_bills`.
- A returned line's cost: `floor(cost_paisa x units / quantity_base_units)`, and the remainder `cost_paisa - returned_cost_paisa` when the units bring `returned_base_units` to the quantity or beyond (RET-1).

### `return_lines`

Quarantine lots: one row per returned line of a posted `return` (RET-1, RET-2), and one per `recall_pull` that found units (Q-225; `original_line_id` null, `cost_paisa` the average cost, or the rate for an uncounted product, when pulled). Voided and cancelled units go straight back to saleable and have no row.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RET-1 |
| `document_id` | bigint | no | RET-1 |
| `line_id` | uuid | no | RET-1 (the returned line's `line_id`) |
| `original_line_id` | uuid | yes | RET-1 (null without a bill) |
| `product_id` | bigint | no | RET-1 |
| `batch_id` | bigint | yes | STK-2 |
| `quantity_base_units` | bigint | no | RET-1 |
| `cost_paisa` | bigint | no | RET-1 (original line's cost share; without a bill, the average cost when it posted, RET-2) |
| `state` | text, `CHECK IN ('quarantine','released','written_off','with_supplier')`, default `quarantine` | no | RET-1, STK-4, RET-4 (Q-179) |
| `resolved_document_id` | bigint | yes | RET-1 (the `quarantine_release`, `quarantine_write_off` or `supplier_return` back-office document) |

- Primary key `(tenant_id, id)`; index `(tenant_id, document_id)`. The application role may `UPDATE (state, resolved_document_id)` only, from `quarantine`, or from `with_supplier` back to `quarantine` with `resolved_document_id` null when a return to a distributor is cancelled (Q-179; a trigger refuses any other change).
- Release (permission `release_quarantine`): a back-office `quarantine_release` document moves the units from `quarantine` to `saleable` and adds them to the product's cost state at `cost_paisa`, as a receipt (STK-3). Write-off: a `quarantine_write_off` document moves them from `quarantine` to `written_off` and posts a `WRITE_OFF` fact of `cost_paisa`. A whole lot at a time. A lot pulled by a recall, or whose batch is recalled, is not released while the recall stands (§19i).

### `approvals`

Insert-only, except `used_by_document_id`. One row per approval given through `POST /approvals` (PRM-2, Q-162).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | uuid | no | PRM-2 (server-created, returned as `approval_id`) |
| `action` | text, `CHECK IN ('return_without_bill','void_bill','stock_override')` | no | PRM-2, STK-5 (Q-194) |
| `device_id` | bigint | no | PRM-2 |
| `approver_user_id` | bigint | no | PRM-2 |
| `started_by_user_id` | bigint | no | PRM-2 |
| `created_at` | timestamptz | no | AUD-1 |
| `used_by_document_id` | bigint | yes | PRM-2 (set when a document posts with it; a second document with the same approval is flagged `APPROVAL_MISSING`. A `stock_override` may cover several lines of one sale; on another document it does not count, Q-198) |

- Primary key `(tenant_id, id)`.

### Permissions

Named in code (`App\Modules\Users\Permissions`) until slice 15, which lets the owner edit them per role (`role_permissions`, §19f; PRM-1, Q-162, Q-186).

## 19c. Batches at receiving (slice 13a)

Receiving records batch, expiry and printed MRP (STK-2, Q-174, Q-175) while the store's `tenants.batches_at_receiving` is on; while it is off, receiving is as before this slice and records no lots (Q-176). A purchase invoice line splits its units (billed plus bonus) over one or more batch rows, each a batch or a deliberate "not printed". A quick-receive line has one batch row: MRP required, batch and expiry optional. Expiry is entered as month and year and stored in `batches.expiry` as the last day of that month. The same product, number and expiry reuse the batch row; `supplier_invoice_lines.batch_id` and `quick_receive_lines.batch_id` stay null from this slice (the lots carry the batches).

`batches`: the application role gets `INSERT` (receiving creates batches) and column `UPDATE (printed_mrp_paisa)`, used only by an MRP correction (a `lot_corrections` row), which re-sends the batch.

### `receipt_lots`

One row per batch row of a receipt into saleable stock. Insert-only, except `replaced_by_correction_id`.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3, STK-8 |
| `id` | bigint | no | STK-2 |
| `document_id` | bigint | no | TXN-5 (the `purchase` or `quick_receive` document that received the units; a replacement lot keeps the replaced lot's) |
| `product_id` | bigint | no | STK-2 |
| `batch_id` | bigint | yes | STK-2 (null when not printed, or not given on a quick-receive) |
| `not_printed` | boolean | no | Q-175 (the user chose "not printed"; then `batch_id` and `printed_mrp_paisa` are null) |
| `printed_mrp_paisa` | bigint, `CHECK (>= 0)` | yes | SAF-2, Q-061 (for the product's largest pack; null only when `not_printed`) |
| `units_base_units` | bigint, `CHECK (> 0)` | no | STK-1 |
| `margin_pack_units` | integer, `CHECK (> 0)` | no | Q-174 (units of the pack it was received in) |
| `received_at` | timestamptz | no | STK-2 (kept by a replacement lot) |
| `supplier_id` | bigint | no | STK-6 (for the batch search, slice 13b) |
| `quick_receive_line_id` | bigint | yes | STK-6, Q-175 (the quick-receive line the lot came from; kept by its replacements, so the settling invoice finds them) |
| `replaced_by_correction_id` | bigint | yes | Q-175 (set once, from null) |
| `change_xid` | xid8 | no | SYN-5 |

- Primary key `(tenant_id, id)`; index `(tenant_id, branch_id, product_id, received_at)`. `CHECK (not_printed = (printed_mrp_paisa is null and batch_id is null) or (not not_printed and printed_mrp_paisa is not null))`.
- The application role has `SELECT, INSERT` and column `UPDATE (replaced_by_correction_id)`; a trigger refuses any other change and a second setting.
- A lot is live while `replaced_by_correction_id` is null. A replacement has the same `received_at`, and the live lots that replace one lot sum to its units.

### `lot_corrections`

Insert-only. One row per correction of receipt lots or of a batch's printed MRP.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | Q-175 |
| `kind` | text, `CHECK IN ('lot','batch_mrp','quick_receive_settled')` | no | Q-175 |
| `batch_id` | bigint | yes | Q-175 (for `batch_mrp`) |
| `old_mrp_paisa`, `new_mrp_paisa` | bigint | yes | Q-175 (for `batch_mrp`) |
| `document_id` | bigint | yes | Q-175 (the settling invoice, for `quick_receive_settled`) |
| `user_id` | bigint | no | AUD-1 |
| `created_at` | timestamptz | no | AUD-1 |

Primary key `(tenant_id, id)`.

### The shelf estimate (Q-174, Q-175)

Per product and branch, worked out when `/sync/state` is pulled. Saleable stock on hand H is allocated to the live lots, newest `received_at` first (then highest `id`). Before each lot, the units left are H minus the units of all newer lots. A lot is reached when those units plus its margin are above 0. Its margin is the larger of 10 % of its units, rounded up, and `margin_pack_units`. Stock received before lots began is a last, oldest lot, with the product's largest pack as its margin. H at or below 0 reaches nothing. An uncounted product (STK-7) reaches every lot and the old stock. A batch is presumed gone when none of its live lots is reached; a batch with no lots is not presumed gone. A lot's MRP is its batch's current `printed_mrp_paisa` when it has a batch (so an MRP correction applies to every lot of the batch), else its own `printed_mrp_paisa` (a quick-receive lot without a batch). `shelf_mrps.lowest_mrp_paisa` is the lowest MRP among reached lots; `reference_counts` is true when the old stock is reached or a reached lot is `not_printed`. Known facts (section 19d) change the estimate.

`batches` and `shelf_mrps` are sent only to a device whose `shelf_mrp_since_xid` is set; when it is at or above the pull's cursor, both are sent in full (Q-176). Any other device gets both empty and prices at the reference MRP.

A lot correction may name an existing batch of the product (same number and expiry): the replacement lot uses that batch row. A batch MRP correction updates `batches.printed_mrp_paisa`, which re-sends the batch and the product's `shelf_mrps`.

## 19d. Returns to a distributor and shelf checks (slice 13b)

Back-office documents by an owner or manager (RET-4, Q-171, Q-172, Q-177 to Q-180), posted at once with their movements and posting facts (TXN-5).

### `supplier_returns`

Insert-only. Tenancy columns, `id`, `document_id` (`doc_type` `supplier_return`), `supplier_id`, `returned_at` (timestamptz), `created_by_user_id`. Primary key `(tenant_id, id)`; unique `(tenant_id, document_id)`.

### `supplier_return_lines`

Insert-only.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RET-4 |
| `supplier_return_id` | bigint | no | RET-4 |
| `line_id` | uuid | no | TXN-3 (the movements' and facts' `source_line_id` / `line_id`) |
| `product_id` | bigint | no | RET-4 |
| `pack_id` | bigint | no | STK-1 (the pack entered; units = packs × `pack_units`) |
| `units_base_units` | bigint, `CHECK (> 0)` | no | RET-4 |
| `reason` | text, `CHECK IN ('saleable','expired','damaged','recalled')` | no | RET-4 |
| `batch_id` | bigint | yes | RET-4, STK-2 |
| `from_state` | text, `CHECK IN ('saleable','quarantine')` | no | RET-4, STK-4 |
| `quarantine_lot_id` | bigint | yes | Q-179 (the `return_lines` lot sent whole; set exactly when `from_state` is `quarantine`) |
| `cost_paisa` | bigint, `CHECK (>= 0)` | no | RET-4 (the cost held: average cost, the rate for an uncounted product, or the lot's cost) |

Primary key `(tenant_id, id)`; unique `(tenant_id, line_id)`. Sending moves the units from `from_state` to `with_supplier` with the line's batch; a quarantine lot's state becomes `with_supplier`. No posting fact at sending. A saleable line of a counted product returns no more than saleable on hand. A line that names a batch returns no more of it than the supplier's live receipt lots of that batch hold, less that supplier's earlier lines of the batch not cancelled.

### `supplier_return_settlements`

Insert-only. One row per credit or cancel of a line.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RET-4 |
| `supplier_return_line_id` | bigint | no | RET-4 |
| `document_id` | bigint | no | TXN-5 (`supplier_return_credit` or `supplier_return_cancel`) |
| `kind` | text, `CHECK IN ('credit','cancel')` | no | RET-4 |
| `units_base_units` | bigint, `CHECK (> 0)` | no | RET-4 |
| `cost_paisa` | bigint, `CHECK (>= 0)` | no | RET-4 (the share of the cost held; the share that leaves the line last takes the remainder) |
| `credit_paisa` | bigint, `CHECK (>= 0)` | yes | RET-4 (credit only: the credit note total for the line) |
| `tax_paisa` | bigint, `CHECK (>= 0)` | yes | Q-178 (credit only: the sales tax in it, registered stores; else 0) |
| `credit_note_number` | text | yes | RET-4 (credit only) |
| `credit_note_date` | date | yes | RET-4 (credit only) |
| `created_by_user_id` | bigint | no | AUD-1 |

Primary key `(tenant_id, id)`. A line's open units are its units less its settlements' units. A credit settles all open units. A cancel of a saleable line settles some or all of them and moves them back to saleable, into the cost state at their cost share (as a reversed sale). A cancel of a quarantine line settles all of it and puts the lot back in quarantine. A credit moves the units out of `with_supplier` (no movement in, the stock has left) and posts on the line `PURCHASE_RETURN_VARIANCE` = cost share − (credit − tax), positive a loss, and for a registered store `INPUT_TAX` = −tax. The credit is kept on the settlement. Distributor balances are worked out from documents in slice 14 (Q-177).

### `stock_marks`

Insert-only. A shelf check's known facts (Q-174, Q-176, Q-180); no stock movement.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | STK-2 |
| `product_id` | bigint | no | STK-2 |
| `kind` | text, `CHECK IN ('batch_gone','old_stock_gone','batch_seen')` | no | Q-174, Q-176 |
| `batch_id` | bigint | yes | STK-2 (set for `batch_gone` and `batch_seen`) |
| `units_seen` | bigint, `CHECK (> 0)` | yes | Q-176 (set for `batch_seen`) |
| `margin_pack_units` | integer | yes | Q-176 (`batch_seen`: the product's largest pack) |
| `marked_at` | timestamptz | no | STK-2 |
| `created_by_user_id` | bigint | no | AUD-1 |
| `change_xid` | xid8 | no | SYN-5 |

Primary key `(tenant_id, id)`. A `batch_seen` finds or creates the batch as receiving does (a different MRP is refused unless the user updates the batch's MRP).

### Known facts in the shelf estimate

- A `supplier_return_lines` row from saleable that names a batch takes its units, less its cancelled units, off that batch's live lots, oldest first, before H is allocated. A lot left with no units is not reached.
- A mark changes only whether lots are reached: marked lots keep their place in the allocation.
- `batch_gone`: the batch's lots received at or before the mark are not reached.
- `old_stock_gone`: the old stock is not reached from the mark on, also for an uncounted product.
- `batch_seen`: the batch is live from the sighting until the product's units sold since it (sale lines posted after `marked_at`, less returns, voids and cancellations posted after it) exceed the units seen plus the margin (the larger of 10 % of the units seen, rounded up, and `margin_pack_units`), or H is at or below 0. While live, its batch is not presumed gone and its MRP takes part in `lowest_mrp_paisa`. It takes no share of H (Q-180).
- A mark changes the product's `shelf_mrps` and batches, which are re-sent.

## 19e. Closed days, the distributor sub-ledger and reconciliation (slice 14)

ACC-1, ACC-2, ACC-5, D9; Q-181 to Q-183.

### `business_days`

Insert-only. One row per business date closed in a branch (ACC-5, Q-181).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `business_date` | date | no | ACC-5 |
| `closed_at` | timestamptz | no | ACC-5 |
| `closed_by` | text, `CHECK IN ('all_shifts_closed','timeout')` | no | Q-181 |
| `open_shifts` | jsonb | no | Q-181 (`[{device_id, shift_id}]` still open at a timeout; `[]` otherwise) |

- Primary key `(tenant_id, branch_id, business_date)`.
- The nightly job closes a business date D of a branch only while D is before today (Asia/Karachi), so back-office documents, which take today's date, never fall on a closed day:
  - `all_shifts_closed`: every device with a posted document dated D has, as its last posted document dated D (highest install epoch, then device sequence), a `shift_close`;
  - `timeout`: otherwise, once D is at least two days before today. `open_shifts` lists each such device's last shift dated D (the envelope's `shift_id`).
- Days are closed oldest first; a day with no documents is not recorded.
- A document is late when a `business_days` row exists for its branch and business date at posting. Stage 2 flags it `LATE_DOCUMENT` (`details` `{"closed_at": …}`), read in the posting transaction. Posting holds a shared advisory lock on the branch's days and closing an exclusive one, so a day never closes while one of its documents is posting.
- A closed day's figures are its documents not flagged `LATE_DOCUMENT`; the flagged ones are its late documents.
- Index `documents (tenant_id, branch_id, business_date)`.

### `supplier_payments`

Insert-only. A payment to a distributor recorded in the back office (Q-182); the document's `doc_type` is `supplier_payment`. Owner and manager only.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | ACC-1 |
| `document_id` | bigint | no | TXN-5 |
| `supplier_id` | bigint | no | ACC-1 |
| `amount_paisa` | bigint, `CHECK (> 0)` | no | ACC-1 |
| `paid_on` | date | no | ACC-5 (the date paid, not after today) |
| `method` | text, `CHECK IN ('cash','bank','cheque')` | no | Q-182 |
| `reference` | text | yes | Q-182 (cheque or transfer number) |
| `created_by_user_id` | bigint | no | AUD-1 |

Primary key `(tenant_id, id)`; unique `(tenant_id, document_id)`.

### `supplier_entries`

Insert-only. The distributor sub-ledger (ACC-1, D9, Q-177, Q-182), written in the posting transaction of its document (TXN-5).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | ACC-1 |
| `supplier_id` | bigint | no | ACC-1 |
| `document_id` | bigint | no | ACC-1, TXN-5 |
| `amount_paisa` | bigint, `CHECK (<> 0)` | no | ACC-1 (signed: positive owed to the distributor, negative paid or credited) |
| `occurred_at` | timestamptz | no | ACC-5 |
| `business_date` | date | no | ACC-5 |
| `posted_at` | timestamptz | no | ACC-5 |

- Primary key `(tenant_id, id)`; index `(tenant_id, supplier_id, posted_at)`.
- A `purchase` writes Σ over its lines of (billed packs × rate − discount + tax), the amount billed, whatever the tax profile. A `supplier_return_credit` writes −Σ of its settlements' `credit_paisa`. A `supplier_payment` writes −`amount_paisa`. A `quick_receive` writes nothing: its units are owed through the invoice that settles them. An amount of 0 writes no entry.
- The slice 14 migration writes the entries of purchases and credits posted before it, with their documents' dates.

### `supplier_balances`

A projection of `supplier_entries` per supplier, updated in the same transaction as each entry and locked when posting (`INSERT … ON CONFLICT … DO UPDATE`), as `khata_balances`.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `supplier_id` | bigint | no | ACC-1 |
| `balance_paisa` | bigint | no | ACC-1 (sum of the supplier's entries; positive is owed) |

Primary key `(tenant_id, supplier_id)`.

### `reconciliation_runs` and `reconciliation_differences`

Insert-only. One run per branch each night, or when the owner runs it (ACC-2, Q-183). It reports only and never corrects (Q-037).

`reconciliation_runs`: tenancy columns, `id`, `started_at`, `finished_at`, `trigger` (`CHECK IN ('nightly','manual')`), `started_by_user_id` (null when nightly), `difference_count` (integer). Primary key `(tenant_id, id)`.

`reconciliation_differences`: tenancy columns, `id`, `run_id`, `check_name` (`CHECK IN ('stock_quantity','stock_value','lots','khata','distributor','shift_closing','register')`), `subject` (text, for example `product 12 saleable`), `expected` (text), `found` (text), `details` (jsonb). Primary key `(tenant_id, id)`; FK `(tenant_id, run_id)` → `reconciliation_runs`.

The checks, per branch:

- `stock_quantity`: each `stock_balances` row against the sum of its movements (STK-1).
- `stock_value`: per product, the costing method (`docs/worked-examples/costing.md`) re-run in memory over its saleable movements, document by document in document order, with each document's own inputs (invoice and quick-receive lines, count lines, quarantine lot, return-line and reversal costs, count adjustments), against `product_costs` (row present, `counted`, `value_paisa`, `rate_amount_paisa`, `rate_units`). The rate a first count used is read from its line (Q-265); a line without one, from before that column, takes the product's trade price today, and its value as posted: its `OPENING_BALANCE` fact plus the value recorded before it (receipt costs less `COGS` facts, as the count worked it out).
- `lots`: per product, the units of lots in `quarantine` against the quarantine balance, and the open units of returns to a distributor against the `with_supplier` balance.
- `khata`: each `khata_balances` row against the sum of its entries, and each sale's, return's, void's, cancellation's and khata payment's entries against the document (its `udhaar` tenders, or −`amount_paisa`).
- `distributor`: each `supplier_balances` row against the sum of its entries, and each purchase's, credit's and payment's entry against the document.
- `shift_closing`: each posted shift closing against its shift's posted documents: expected cash against the opening float plus the shift's `cash` tender entries; each method in `tender_totals` against the shift's sale and exchange tenders of that method (`udhaar` from the khata entries); each method in `khata_payment_totals` against the shift's khata payment tenders; `sale_count` against the shift's posted sales.
- `register`: per medicine controlled now and with register entries, the balance of its last entry against its stock on the shelf and in quarantine (SAF-4, slice 22c).

## 19f. Audit, permissions and support access (slice 15)

AUD-1, PRM-1, PRM-4; Q-184 to Q-187.

### `audit_events`

Insert-only: the application role has `SELECT, INSERT` only (AUD-1). One row per command or refusal (Q-184).

| Column | Type | Null | Rule |
|---|---|---|---|
| `tenant_id` | bigint | no | TEN-3 |
| `legal_entity_id`, `branch_id` | bigint | no | TEN-3 (the actor's; when the event has no user or device, e.g. a failed sign-in with an unknown email or a nightly job, the tenant's first branch) |
| `id` | bigint, identity | no | AUD-1 |
| `occurred_at` | timestamptz, default `now()` | no | AUD-1 |
| `actor_user_id` | bigint | yes | AUD-1 (the tenant user; for support, the tenant's `support` user) |
| `staff_user_id` | bigint | yes | PRM-4 (the Netrex staff member acting through a grant) |
| `device_id` | bigint | yes | AUD-1 (online counter commands) |
| `action` | text | no | AUD-1 (e.g. `sign_in`, `user.role`, `setting.discount_limit`, `document.purchase`, `approval`, `support.grant`, `support.page_view`) |
| `outcome` | text, `CHECK IN ('done','refused')` | no | AUD-1 |
| `reason` | text | yes | AUD-1 (the user's reason, or why it was refused) |
| `subject_type`, `subject_id` | text | yes | AUD-1 (e.g. `user`/`12`, `document`/`345`, `tenant`/`1`) |
| `before`, `after` | jsonb | yes | AUD-1 (the changed columns' old and new values, or references such as a document id; never a password or PIN) |
| `server_login` | text | yes | PRM-4, AUD-1 (Q-193, Q-197: the operating-system user that ran an operator command; null otherwise. Part of the chained hash line only when not null, so windows closed before it existed still verify) |

- Primary key `(tenant_id, id)`; index `(tenant_id, occurred_at)`.
- A `done` event is written in its command's transaction and rolls back with it. A `refused` event is written on a second connection (`pgsql_audit`, the same application role, its own transaction with `app.tenant_id` set), so it survives the command's rollback.
- Device documents are not events; their inbox hashes are chained instead (AUD-1).

### `audit_windows`

Insert-only. One row per tenant per closed day (Q-185). Tenant-level, like `tenant_keys`.

| Column | Type | Null | Rule |
|---|---|---|---|
| `tenant_id` | bigint | no | TEN-3 |
| `window_date` | date | no | Q-185 (a day in Asia/Karachi, `[00:00, next 00:00)`) |
| `audit_count` | integer | no | AUD-1 |
| `inbox_count` | integer | no | AUD-1 |
| `previous_sha256` | bytea, `CHECK (length = 32)` | no | AUD-1 (32 zero bytes for a tenant's first window) |
| `sha256` | bytea, `CHECK (length = 32)` | no | AUD-1 |
| `closed_at` | timestamptz | no | AUD-1 |

- Primary key `(tenant_id, window_date)`.
- `sha256` = SHA-256 of `previous_sha256`, then the SHA-256 of each audit row's line in `id` order (rows with `occurred_at` in the window), then each `inbox.sha256` in `id` order (rows with `received_at` in the window). An audit row's line is the UTF-8 text PostgreSQL gives for `json_build_array(id, to_char(occurred_at at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US'), actor_user_id, staff_user_id, device_id, action, outcome, reason, subject_type, subject_id, before, after)::text`, with `server_login` appended as a 13th element when it is not null (Q-197). This line is internal to the chain; it is not a document hash (TXN-2).
- Index `inbox (tenant_id, received_at)` for the windows.
- `audit:chain` (nightly, 02:15 Asia/Karachi) closes every day before today that has no window, oldest first, from the tenant's first audit or inbox row (or yesterday). Days with no rows are chained too. No lock is taken on writes.
- `audit:verify` recomputes every window and reports the first that differs.
- The audit trail has no tenant screen (Q-188). `audit:trail --tenant --staff` lists a tenant's events for an enabled staff member, only while that tenant has an active support grant; each listing is an audit event `audit.view` carrying `staff_user_id`.

### `tenants.activity_summary`

text, `CHECK IN ('off','daily','weekly')`, default `'off'` (Q-185, Q-188; was `audit_digest`, renamed by migration 000032). A premium setting: Netrex sets it with `tenant:activity-summary --tenant --frequency`, run as the owner role. The application role cannot change it and the store screen does not show it.

After `audit:chain`, one email goes to the tenant's enabled owners:
- `off`: on Mondays, the fingerprints (each closed day's date and hash) for the last 7 days;
- `weekly`: on Mondays, the activity summary for the last 7 days with their fingerprints;
- `daily`: every day, the activity summary for yesterday with its fingerprint.

The activity summary counts, over the period's business dates or event times (Asia/Karachi): sales and their net total; returns and exchanges, voids and cancellations; wrong PINs, failed sign-ins and other refused actions; back-office stock documents; store setting changes; users added or disabled; support grants. Sending is an audit event `audit.digest_sent`.

### `role_permissions`

Tenant-level. The owner's choices per role (PRM-1, Q-186). A missing row means the default.

| Column | Type | Null | Rule |
|---|---|---|---|
| `tenant_id` | bigint | no | TEN-3 |
| `role` | text, `CHECK IN ('manager','qp','cashier')` | no | PRM-1 (the owner always has every permission and is not stored) |
| `permission` | text | no | PRM-1 (one of the list below) |
| `allowed` | boolean | no | PRM-1 |
| `updated_at` | timestamptz | no | AUD-1 |
| `updated_by_user_id` | bigint | no | AUD-1 |

- Primary key `(tenant_id, role, permission)`. The application role has `SELECT, INSERT` and column `UPDATE (allowed, updated_at, updated_by_user_id)`.
- The permissions, with defaults (manager / qp / cashier):
  - `approve_return_without_bill`, `void_bill`, `release_quarantine`: yes / no / no;
  - `stock_and_purchases` (suppliers, invoices, quick-receives, counts, opening stock, stock screen, batch search, products, receipt lots): yes / no / no;
  - `supplier_returns`, `supplier_payments`, `customers`, `promo_codes`, `reports` (including the reconciliation screen), `set_pins`, `devices`: yes / no / no;
  - `run_reconciliation`: no / no / no;
  - `recalls` (record, pull and withdraw recalls, RX-5, Q-227): yes / no / no;
  - `override_stock` (approve an online sale line beyond counted stock, STK-5, Q-194): yes / no / no.
- Owner-only, and never in this table: store settings, users and roles, permissions and support access. The audit trail is not a tenant screen (Q-188).
- The `support` role holds every permission in the list and none of the owner-only screens (PRM-4).

### `staff_users`

Global, not tenant-owned and without row-level security; read-only to the application role (used only to check a staff sign-in). Netrex staff (PRM-1, PRM-4, Q-187).

| Column | Type | Null | Rule |
|---|---|---|---|
| `id` | bigint, identity | no | PRM-4 |
| `email` | text, unique | no | PRM-4 |
| `name` | text | no | PRM-4 |
| `password_hash` | text | no | PRM-4 |
| `role` | text, `CHECK IN ('support','super_admin')` | no | PRM-1 |
| `disabled_at` | timestamptz | yes | PRM-4 |
| `app_code_secret` | text | yes | PRM-4 (Q-254; the authenticator-app secret, encrypted by the application with `APP_KEY`; null until set up, and after a reset) |
| `created_at` | timestamptz | no | PRM-4 |

- Created by `staff:create` and disabled by `staff:disable`, operator commands run as the owner role. Super admin has no business-data screens; it enters a store, or reads its audit trail, only through a grant, as support does.

### The Netrex panel (slice 23; Q-253 to Q-256)

A second Filament panel for Netrex staff, only on the host `netrex.<product domain>`; every other host answers 404 for it, and that host answers 404 for a store's back office. The slug `netrex` cannot be given to a store. It adds no table and no API endpoint.

- **Sign-in:** a `staff_users` email and password, then a code from an authenticator app. A staff member with no `app_code_secret` can reach only the page that sets it up. A super admin clears a lost phone's secret in the panel, or `staff:reset-code --email --staff` does. A disabled staff member's session ends at their next request. Sign-ins and failed sign-ins go to the application log, since they belong to no store. A wrong code is logged like a wrong password (Q-263).
- **Writing:** the panel calls the same services as the operator commands, on the owner connection (Q-253). Every action checks the staff member again in `staff_users` (enabled, and the role below) and writes the same audit event as its command, with `staff_user_id` and a null `server_login`. A refused action on a known store is a `refused` event, as for commands (Q-193).

| Screen | Support | Super admin | Command it matches |
|---|---|---|---|
| Dashboard (the super admin's first page; Q-257): the figures below | no | yes | |
| Stores: slug, name, paid-through date, billing state, activity summary, support access open until | see | see | |
| Create a store; paid-through date; activity summary | no | yes | `tenants:create`, `tenants:paid-through`, `tenant:activity-summary` |
| Linking queue; add a concept; link a product; link a provisional item; a store's unlinked products | yes | yes | `catalog:queue`, `concepts:create`, `catalog:link`, `catalog:link-provisional`, `catalog:unlinked` |
| Catalog import; classification worksheet out and in | no | yes | `catalog:import`, `concepts:worksheet`, `concepts:classify` |
| A store's audit trail, only while the store has an active support grant; each reading is an `audit.view` event | yes | yes | `audit:trail` |
| Staff accounts: list, create, disable, reset the code | no | yes | `staff:create`, `staff:disable`, `staff:reset-code` |

The dashboard counts, across stores: stores by billing state (`StoreBilling`); stores whose paid-through date is past or within 14 days, soonest first; enrolled counters, and those of stores not yet unpaid with no sync for `monitoring.unsynced_max_hours`; stores with support access open; linking-queue rows open and past due; catalog products with no concept; and concepts not classified under the rule version in force. "Needs attention" is the messages of the monitoring checks `Stores`, `Hosts` and `LinkQueue` only: `Queues` and `WalArchive` remember what they last reported, so running them for a page would hide a failure from `monitor:check`'s emails. It shows no sales, stock or khata figure.

The panel shows no other store data: a staff member opens a store's back office on the store's own address, under a grant, as before. PINs and enrolment codes stay in the store's back office and on commands.

### `support_grants`

Tenant-level. Access the owner gives Netrex staff (PRM-4, Q-187).

| Column | Type | Null | Rule |
|---|---|---|---|
| `tenant_id` | bigint | no | TEN-3 |
| `id` | bigint, identity | no | PRM-4 |
| `granted_by_user_id` | bigint | no | PRM-4 |
| `granted_at` | timestamptz | no | PRM-4 |
| `ends_at` | timestamptz | no | PRM-4 (`granted_at` plus 1 hour to 7 days) |
| `allow_changes` | boolean | no | PRM-4 (false: read-only) |
| `reason` | text | yes | PRM-4 |
| `ended_at` | timestamptz | yes | PRM-4 (the owner ended it early) |
| `ended_by_user_id` | bigint | yes | PRM-4 |

- Primary key `(tenant_id, id)`. The application role has `SELECT, INSERT` and column `UPDATE (ended_at, ended_by_user_id)`, set once from null.
- A grant is active while `ended_at` is null and `now() < ends_at`. Only the owner grants or ends one.
- An enabled staff user signs in on the store's login page while a grant is active and acts as the tenant's `support` user. Each tenant has one such user (`users.role = 'support'`), created with the first grant, with an unusable password and no PIN. It cannot sign in itself, is hidden from the Users screen and is never sent to counters.
- Signing in on the store's page takes the staff member's password and then their authenticator code, as on the Netrex panel; staff with no code set one up there first (Q-263).
- Each request checks the grant and ends the session once it is no longer active. Under a read-only grant the request's transaction is `READ ONLY`. Sign-ins and page views are audit events carrying `staff_user_id` (page views on the audit connection).
- The owner's Support access page lists the grants (given when and by whom, until when, read-only or changes, reason, active or ended). It does not list staff page views or changes; those stay in the audit trail for Netrex (Q-188).
- `users.role` gains `support`; `app.user_role` may be `support`.

## 19g. Monitoring (slice 16a)

### `host_status`

Global, not tenant-owned and without row-level security: it holds no store data. One row per server (REC-1, REC-5; Q-210). The owner role writes it: `ops/report-host.sh` from cron every 5 minutes on each server (disk use, and on the database server the backup times from `pgbackrest info`), and the backup scripts after each run. The application role has `SELECT` only.

| Column | Type | Null | Rule |
|---|---|---|---|
| `host` | text, primary key | no | REC-5 (the server's name, for example `db1`) |
| `reported_at` | timestamptz | no | REC-5 (server time of the latest report; `monitor:check` alerts when it is more than 15 minutes old) |
| `disk_used_percent` | smallint, `CHECK BETWEEN 0 AND 100` | yes | REC-5 (the fullest watched volume: the database data directory, the app's storage) |
| `last_backup_ok_at` | timestamptz | yes | REC-2, REC-5 (the latest successful pgBackRest backup) |
| `last_backup_failed_at` | timestamptz | yes | REC-2, REC-5 |
| `last_dump_ok_at` | timestamptz | yes | REC-2, REC-5 (the latest successful nightly encrypted dump) |
| `last_dump_failed_at` | timestamptz | yes | REC-2, REC-5 |

A backup or dump has failed when its `failed_at` is later than its `ok_at`. The rows with backup columns are the database servers; `monitor:check` alerts when none has a successful backup or dump in the last 26 hours (Q-207).

## 19h. Catalog linking queue (slice 18)

### `catalog_link_queue`

Global, without row-level security, and with no grant to the application role: Netrex reads and works it through operator commands as the owner role, and the application reaches it only through the functions below (CAT-3; Q-211 to Q-215). One row per product to link (`kind` `product`) or per provisional item sold (`kind` `provisional`).

| Column | Type | Null | Rule |
|---|---|---|---|
| `id` | bigint identity, primary key | no | CAT-3 |
| `kind` | text, `CHECK IN ('product','provisional')` | no | CAT-3 |
| `source` | text, `CHECK IN ('import','purchase_entry','sale')` | no | CAT-3 (`import`: `catalog:import` or the slice 18 backfill; `purchase_entry`: Q-212; `sale`: a provisional line, Q-215) |
| `product_id` | bigint, FK `products` | yes | CAT-3 (required for `product`; for `provisional`, set when linked) |
| `scan_code` | text | yes | CAT-3 (`provisional` only) |
| `name` | text | yes | CAT-3 (`provisional` only; at least one of `scan_code` and `name`) |
| `client_uuid` | uuid | yes | CAT-3 (`provisional`: the first sale line's item) |
| `requested_tenant_id`, `requested_branch_id`, `requested_user_id` | bigint | yes | CAT-3 (who asked: the store user at purchase entry, the cashier of the first sale; null for `import`. Not named `tenant_id`: the queue is global, and a `tenant_id` column marks a tenant-owned table, TEN-1) |
| `requested_at` | timestamptz | no | CAT-3 |
| `due_at` | timestamptz | no | CAT-3 (`link_due_at(requested_at)`, Q-213) |
| `linked_at` | timestamptz | yes | CAT-3 |
| `linked_by_staff_user_id` | bigint, FK `staff_users` | yes | CAT-3, PRM-4 (Q-193) |

- `CHECK (kind = 'provisional' OR (product_id IS NOT NULL AND scan_code IS NULL AND name IS NULL))`; `CHECK (kind = 'product' OR scan_code IS NOT NULL OR name IS NOT NULL)`.
- Unique `(product_id) WHERE kind = 'product'`; unique `(scan_code) WHERE kind = 'provisional' AND linked_at IS NULL AND scan_code IS NOT NULL`; unique `(requested_tenant_id, lower(name)) WHERE kind = 'provisional' AND linked_at IS NULL AND scan_code IS NULL`.
- Linking a product (`catalog:link`) sets `products.concept_id` and closes its open `product` row. Linking a provisional item (`catalog:link-provisional`) records the product on its row and closes it; it never changes a posted document or moves suspense stock (Q-215).

### Function `link_due_at(p_requested timestamptz)`
The same-day target (Q-213): 23:59 Asia/Karachi on the day of `p_requested`, or 12:00 the next day when `p_requested` is at or after 18:00 Asia/Karachi. Owner role; `EXECUTE` not granted to the application role.

### Function `add_store_product(p_branch_id bigint, p_user_id bigint, p_brand_name text, p_manufacturer text, p_pack_units integer, p_pack_name text, p_gtin text, p_reference_mrp_paisa bigint)`
A new product at purchase entry (Q-212). `SECURITY DEFINER`, owned by the owner role, fixed `search_path`, `EXECUTE` granted only to the application role. Reads the tenant from `app.tenant_id` as the policies do; raises `no_data_found` when the branch is not the tenant's, or the user is not an enabled owner or manager of the tenant. Raises `unique_violation` when `p_gtin` (when not null) already belongs to a pack. Inserts an unlinked, non-suspense product (`registration_number` null) with one pack (`conversion_version` 1, `catalog_trade_price_paisa` null) and a `product` queue row with `source` `purchase_entry`. Returns `(product_id, pack_id)`.

### Function `queue_provisional_item(p_branch_id bigint, p_user_id bigint, p_client_uuid uuid, p_scan_code text, p_name text)`
Called by sale posting for each provisional line (Q-215). `SECURITY DEFINER` as above, `EXECUTE` only to the application role; tenant from `app.tenant_id`. Inserts a `provisional` row with `source` `sale` unless an open row already holds the same scan code, or, for a name-only item, the same tenant and name (case ignored). Returns void.

### Function `overdue_link_queue()`
For `monitor:check` (Q-213). `SECURITY DEFINER`, `EXECUTE` only to the application role. Returns one row `(overdue bigint, oldest_due_at timestamptz)` over the open rows whose `due_at` is past.

## 19i. Recalls (slice 25)

RX-5, SAF-1; Q-222 to Q-227. Recorded for the user's branch by a user with the `recalls` permission. Nothing here is ever deleted.

### `recalls`

Insert-only, except the withdrawal, set once.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RX-5 |
| `product_id` | bigint | no | RX-5 (any catalog product but the suspense product) |
| `issued_by` | text, `CHECK IN ('drap','manufacturer','distributor','other')` | no | RX-5 |
| `issued_on` | date | no | RX-5 (not after today, Asia/Karachi) |
| `reference` | text | yes | RX-5 (the notice's number) |
| `reason` | text, not empty | no | RX-5 |
| `recorded_at` | timestamptz | no | RX-5 |
| `recorded_by_user_id` | bigint | no | AUD-1 |
| `withdrawn_at` | timestamptz | yes | Q-227 |
| `withdrawn_by_user_id` | bigint | yes | Q-227 |
| `withdrawn_reason` | text, not empty | yes | Q-227 |
| `change_xid` | xid8 | no | SYN-5 |

Primary key `(tenant_id, id)`. The three withdrawal columns are set together. The application role has `SELECT, INSERT` and column `UPDATE (withdrawn_at, withdrawn_by_user_id, withdrawn_reason)`; a trigger refuses any other change and a second withdrawal.

### `recall_batches`

Insert-only. One row per batch number of a recall.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RX-5 |
| `recall_id` | bigint | no | RX-5 |
| `number` | text | no | RX-5 (as entered, spaces at the ends removed) |
| `number_key` | text | no | Q-222 (`upper(number)`; compared with `upper(btrim(batches.number))`) |

Primary key `(tenant_id, id)`; unique `(tenant_id, recall_id, number_key)`; index `(tenant_id, branch_id, number_key)`. A number already under a standing recall of the same product and branch is refused.

### `recall_pulls`

Insert-only. One row per shelf check of a recalled number (Q-225).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RX-5 |
| `recall_batch_id` | bigint | no | RX-5 |
| `document_id` | bigint | no | TXN-5 (the back-office `recall_pull` document) |
| `units_base_units` | bigint, `CHECK (>= 0)` | no | RX-5 (0: none found) |
| `pulled_at` | timestamptz | no | RX-5 |
| `pulled_by_user_id` | bigint | no | AUD-1 |
| `change_xid` | xid8 | no | SYN-5 |

- Primary key `(tenant_id, id)`; unique `(tenant_id, document_id)`.
- A pull with units moves them from `saleable` to `quarantine` at average cost (the rate for an uncounted product), with no posting fact, and creates one quarantine lot in `return_lines`. More units than the saleable stock on hand of a counted product is refused. The movement and lot name the batch when exactly one batch on record has the number, else no batch.
- Every pull, zero included, marks every batch on record with the number `batch_gone` (`stock_marks`).
- A number is **to pull** until it has a pull and every batch on record with the number is confirmed gone. A batch received or seen again after the pull makes it to pull again.
- Releasing a lot that a since-withdrawn recall pulled records a `batch_seen` mark for its batch (units: the lot's), so the counter knows the batch is on the shelf again.
- Receiving a batch under a recalled number raises the receiving warning `batch_recalled`, which needs the user's tick.

## 19j. Prescriptions (slice 22b)

RX-1, RX-4, SAF-5, PRM-3, PRM-5; Q-234 to Q-240. Written only at posting, from the signed sale or an exchange's new lines, by `record_prescription`. Never edited or deleted. A voided bill's prescriptions stay, shown as voided (`sale_bills.voided`).

Row-level security reads `app.user_role` as well as the tenant (PRM-5, TEN-2). For the application role: `patients`, `prescriptions`, `prescription_lines` and `prescription_photos` are visible only to `owner`, `manager` and `qp`; `prescribers` also to `device`, which sends them to the counters. `cashier`, `support` and a session with no role see no row. The owner cannot change this (it is not in `role_permissions`).

### `prescribers`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RX-4 |
| `client_uuid` | uuid | yes | RX-4 (from the document that created it) |
| `name` | text | no | RX-4 |
| `registration_number` | text | no | SAF-4 |
| `match_key` | bytea, length 32 | no | Q-237 |
| `created_at` | timestamptz | no | RX-4 |
| `change_xid` | xid8 | no | SYN-5 |

Primary key `(tenant_id, id)`; unique `(tenant_id, match_key)`. `match_key` is the SHA-256 of the registration number and name, each in lower case with outer spaces removed and inner runs of spaces made one.

### `patients`

As `prescribers`, with `address` (text, not null) in place of `registration_number` and no `change_xid`; `match_key` is taken over the name and address. Never sent to a counter (SAF-5, Q-237).

### `prescriptions`

One row per different prescription on a bill: lines with the same prescriber, number, patient and reference share it.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RX-4 |
| `document_id` | bigint | no | RX-4 (the sale or exchange) |
| `level` | text, `CHECK IN ('prescription_reference','full_record')` | no | RX-1 |
| `prescriber_name` | text | yes | RX-1 (as typed, or the known prescriber's; null only for an unknown `prescriber_id`) |
| `prescription_number` | text | yes | RX-1 (set for `prescription_reference` only) |
| `prescriber_id` | bigint | yes | RX-4 (`full_record`) |
| `patient_id` | bigint | yes | RX-4 (`full_record`) |
| `original_reference` | text | yes | RX-4 (set for `full_record` only) |

Primary key `(tenant_id, id)`; index `(tenant_id, document_id)`.

### `prescription_lines`

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RX-4 |
| `prescription_id` | bigint | no | RX-4 |
| `line_id` | uuid | no | TXN-3 |
| `product_id` | bigint | no | RX-4 |
| `batch_id` | bigint | yes | STK-2 |
| `quantity_base_units` | bigint, `CHECK (> 0)` | no | RX-4 |
| `directions` | text | yes | RX-4 (`full_record`) |
| `dispensed_by_user_id` | bigint | yes | PRM-3 (as sent; no foreign key, so an unknown user never stops posting) |

Primary key `(tenant_id, id)`; unique `(tenant_id, prescription_id, line_id)`.

### `prescription_photos`

Insert-only. A photo is an attachment, not the original (RX-4, Q-236).

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | RX-4 |
| `prescription_id` | bigint | no | RX-4 |
| `path` | text, unique per tenant | no | SAF-5 (on the private `prescriptions` disk; a random name) |
| `mime` | text, `CHECK IN ('image/jpeg','image/png')` | no | SAF-5 |
| `bytes` | bigint, `CHECK (> 0)` | no | SAF-5 |
| `sha256` | bytea, length 32 | no | SAF-5 |
| `added_at` | timestamptz | no | AUD-1 |
| `added_by_user_id` | bigint | no | AUD-1 |

Primary key `(tenant_id, id)`. At most 10 photos per prescription and 8 MB each. The application role has `SELECT, INSERT` for `owner`, `manager` and `qp`.

### Function `record_prescription(p_document_id bigint, p_prescription jsonb)`

The only writer of the first four tables. `SECURITY DEFINER`, owned by `pharmica_owner`, fixed `search_path`, `EXECUTE` only to the application role; refuses any `app.user_role` but `device`. Finds or creates the prescriber and the patient by `match_key`, writes the prescription and its lines, and returns nothing.

### Function `unknown_prescription_people(p_prescriber_id bigint, p_patient_id bigint)`

For posting's `CAPTURE_INCOMPLETE` flag: returns which of `prescriber` and `patient` the current tenant has no row for, and nothing else about them. `SECURITY DEFINER` as above.

### Access and audit (SAF-5, AUD-1, Q-240)

- Opening a prescription is the audit event `prescription.open`; opening a photo `prescription.photo_open`; adding one `prescription.photo_add`; a search by patient name `prescription.patient_search`. `after` carries no patient detail and no search text.
- The list shows no patient detail and is not an access.
- A database error is logged without its values, so no log line carries patient data.

### Reading signed bytes

- The application role has no `SELECT` on `inbox.raw_bytes` or `sync_conflicts.new_raw_bytes`.
- `signed_document(p_inbox_id bigint) RETURNS jsonb`: the signed document of the current tenant, with `rx` and `dispensed_by_user_id` removed from every line. For screens, reports and nightly checks, for every role. Null when the bytes are not UTF-8 JSON.
- `signed_bytes(p_inbox_id bigint) RETURNS bytea`: the exact bytes, only when `app.user_role` is `device` (posting); refuses every other role.
- Both `SECURITY DEFINER` as above, `EXECUTE` only to the application role.

## 19k. Controlled register (slice 22c)

SAF-4, PRM-3, PRM-5, RX-5, STK-7; Q-242 to Q-248. A numbered record of every movement of a controlled product, written by `StockLedger` in the movement's own transaction. A product is controlled when its concept's classification under the rule version in force at posting says so (`concept_classifications.controlled`).

### `register_entries`

Insert-only.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `id` | bigint | no | SAF-4 |
| `number` | bigint, `CHECK (> 0)` | no | SAF-4 (one series per branch from 1, in posting order, no gaps; Q-243) |
| `kind` | text, `CHECK IN ('movement','opening','discrepancy')` | no | SAF-4 (Q-244, Q-245) |
| `product_id` | bigint | no | SAF-4 |
| `document_id` | bigint | no | TXN-5 (the document that moved the stock; for `opening` and `discrepancy`, the one that caused the entry) |
| `line_id` | uuid | yes | TXN-3 (the movement's `source_line_id`) |
| `batch_id` | bigint | yes | STK-2 |
| `quantity_base_units` | bigint | no | SAF-4 (signed; not 0 for `movement`, 0 for `discrepancy`) |
| `missing_base_units` | bigint, `CHECK (> 0)` | yes | SAF-4 (`discrepancy` only) |
| `balance_base_units` | bigint | no | SAF-4 (after the entry; may be negative, STK-5) |
| `counted` | boolean | no | STK-7 (the product had been counted, or this is its count) |
| `late` | boolean | no | SAF-4 (Q-243) |
| `reissued` | boolean | no | SAF-4 (Q-247) |
| `occurred_at` | timestamptz | no | ACC-5 (the document's) |
| `numbered_at` | timestamptz | no | SAF-4 (when it was numbered; never earlier than a lower number's) |

Primary key `(tenant_id, id)`; unique `(tenant_id, branch_id, number)`; index `(tenant_id, branch_id, product_id, number)`.

- The balance counts what the store holds: `saleable` plus `quarantine` (Q-242). A movement in another state is no entry, and neither is a line that moves units between those two.
- `opening`: before a product's first entry, and whenever the last balance is not the stock before the movement because the product was not controlled for a while. Its quantity brings the balance to that stock. When the product's first count causes it, it is not `counted`: that stock is from before the count.
- `discrepancy`: after a sale line that leaves a counted product's saleable stock below zero (the condition of `NEGATIVE_STOCK`, `STOCK_OVERRIDE` and `SELL_THROUGH`), with the units of the line the stock did not show. It moves nothing.
- `late`: a movement of the same product in the branch that happened later, in another document, already has a number. An entry's time is never taken as later than when it was numbered, so a counter's fast clock does not mark everything after it.
- `reissued`: the document happened before `SERVER_EPOCH_STARTED_AT` and the entry is numbered after it. The setting is an RFC 3339 time with its offset, empty before any restore, and is set with `SERVER_EPOCH`.
- Numbering takes an advisory lock per branch, held to the end of the transaction and taken after the cost and balance locks (STK-9).
- Row-level security: tenant, and for the application role only `owner`, `manager` and `qp` (PRM-5). The application role has `SELECT` only. The table holds no patient detail; those stay in section 19j and are joined by document and line.

### Function `record_register_entries(p_document_id bigint, p_movements jsonb, p_epoch_started_at timestamptz)`

The only writer. `SECURITY DEFINER`, owned by `pharmica_owner`, fixed `search_path`, `EXECUTE` only to the application role. Refuses a document not posted by the current transaction. `p_movements` is an array in posting order of `{product_id, batch_id, line_id, quantity_base_units, missing_base_units}`, after `stock_balances` holds them. Returns `line_id`, `kind`, `number`, `missing_base_units`, `late` and `reissued` of the entries written.

### Function `register_balances(p_branch_id bigint)`

For the nightly `register` check, which runs without a reader's role: `product_id` and the last balance, nothing else.

### The screen and the printout (Q-246)

- `/admin/controlled-register`: for `owner`, `manager` and `qp`, always. No patient detail. It also lists the branch's controlled products never counted (STK-7).
- `/admin/controlled-register/print?from=…&to=…&product=…`: entries by the Asia/Karachi day of `numbered_at`, at most 31 days, none in the future. Audit event `register.print`; `after` is `{from, to, product_id, entries}`.

### Keeping records (RX-5, Q-248)

The application role cannot delete register entries, prescriptions or recalls, nor change register entries or prescriptions. Nothing deletes old records, so there are no legal holds; they come with the first feature that would.

## 19l. Substitutions (slice 24)

SAF-3, PRM-3, TXN-3; Q-249 to Q-252. Written only at posting, from a sale line's `substitution` (sale.v3.schema.json). A version 1 or 2 sale and an exchange have none.

### `sale_substitutions`

Insert-only: the application role has `SELECT, INSERT`.

| Column | Type | Null | Rule |
|---|---|---|---|
| tenancy columns | | no | TEN-3 |
| `document_id` | bigint | no | SAF-3 (the sale) |
| `line_id` | uuid | no | TXN-3 |
| `product_id` | bigint | no | SAF-3 (the product sold, as posted) |
| `requested_product_id` | bigint | no | SAF-3 (as sent; no foreign key, so an unknown product never stops posting) |
| `confirmed_by_user_id` | bigint | no | SAF-3 (as sent; no foreign key) |
| `dispensed_by_user_id` | bigint | no | PRM-3 (as sent; no foreign key) |

Primary key `(tenant_id, document_id, line_id)`; FK `(tenant_id, document_id)` → `documents`, `product_id` → `products`.

- A row whose confirming user is not a qualified person of the store is also flagged `SUBSTITUTE_NOT_CONFIRMED` (flags.md). A user disabled at or before the sale's `occurred_at` does not count as one; a role changed since then is read as it is at posting.
- A substitution on a voided bill stays, shown as voided.
- `/admin/substitutions`: read-only, for `owner`, `manager` and `qp`, always. The owner sees every branch, the others their own. It shows no patient detail.

## 19m. The store dashboard

PRM-1, PRM-5, ACC-1, ACC-2, ACC-5; Q-258 to Q-260. `/admin`, the first page of a store's back office, for every user who can sign in. It adds no table, column or endpoint, changes nothing, and shows only what the user could already open: a figure whose permission the user lacks is not computed or shown, and is no refused event.

Every figure is for the user's own branch, as on the page it links to, except counters, which the owner sees for every branch (Q-117).

| Figure | Needs | Links to |
|---|---|---|
| Today so far and yesterday (business dates, Asia/Karachi): number of bills, net takings and refunding documents, as the Daily report has them; late documents stay on that report | `reports` | Daily report of that date |
| Khata owed to the store: the Khata report's "Owed at the end" today, and how many customers owe | `reports` | Khata report |
| Owed to distributors: that page's "Total owed", and how many are owed | `reports` | Distributor dues |
| Differences in the branch's latest reconciliation, and when it ran | `reports` | Reconciliation |
| Products out, negative, expiring within the store's margin, and uncounted: the Stock screen's statuses, one per product | `stock_and_purchases` | Stock |
| Quick-receives received 48 hours ago or more with a line no invoice line settles | `stock_and_purchases` | Quick-receives |
| Lots in quarantine | `release_quarantine` | Quarantine |
| Batch numbers of standing recalls still to pull | `recalls` | Recalls |
| Enrolled counters, and those with no sync (or, never synced, enrolled) for more than `monitoring.unsynced_max_hours`; none counts as behind while the store is unpaid | `devices` | Devices |
| Controlled medicines never counted, by name (STK-7, Q-245), with links to Prescriptions, Controlled register and Substitutions | role `qp`, `manager` or `owner`, always (PRM-5) | Controlled register |

It never shows profit or cost (Q-258) or any patient detail (SAF-5). A user with none of these, by default a cashier, sees a note that their work is at the counter.

## 20. Not in this contract

- Users, sessions and device tokens: slice 2 (TEN). `created_by_user_id` references the users table defined there.
- Branch pack selling prices (`pack_prices` in `/sync/state`): its own slice.

# Build slices (in order)

Each slice: fresh Claude Code session, plan mode, approve the test list, implement, review the diff in a second fresh session against `docs/rules` and `docs/deferred.md`, read money, stock, tenancy, signature-verification and migration code yourself, commit.

| # | Slice | Rules in scope |
|---|---|---|
| 1 | Contracts (plan mode, reviewed line by line, committed to `docs/contracts/`): document envelope (fields, signature, schema version, device sequence, install epoch; hash = exact bytes), sale JSON schema, flag codes, posting-fact categories, OpenAPI for `/sync/documents` and `/sync/state`, core tables | TXN, SYN-3 |
| 2 | Foundation: tenancy, row-level security, transaction middleware, CI with cross-tenant tests and the rule-ID test check | TEN-1–TEN-4, ENG-1, ENG-5 |
| 3 | Walking skeleton (no UI): a script signs a sale, posts it to the inbox, stage 2 posts it, stock moves | TXN-1, TXN-2, TXN-5, STK-1 |
| 4 | Shell skeleton: Tauri, encrypted SQLite, one sale screen, receipt print, sync with the skeleton, device registration and `/sync/state` (Q-050) | SYN-2 (SQLite full-sync save before printing, database key in Windows secure storage; Q-047), SYN-3, SYN-5 |
| 5a | Costing and purchases (Q-099), using the provisional worked examples (`docs/worked-examples/costing.md`, Q-091) as tests: cost state, COGS on sales, purchases with the two tax profiles, quick-receive, back-office entry screens | STK-3, STK-6, STK-7 (uncounted costing only) |
| 5b | Opening stock, progressive onboarding and counts (Q-099) | STK-7, STK-10 |
| 6 | Khata, tenders and cash closing | ACC-1, ACC-4, SYN-6 |
| 7 | Offline hardening: lease, clocks, epochs, journal drive, update rings | SYN-2 (journal and database key backup; Q-047, Q-048), SYN-4, SYN-7, SYN-8, SYN-9 |
| 8 | Store setup for the online MVP (Q-099): back-office screens for the store, users and roles, PINs, device enrolment codes, product activation with trade prices; CSV catalog import; a runbook for running on a Mac with Laravel Herd | TEN, STK-7 (activation) |

Slices 1 to 8 were the first build scope. What still blocks the pilot is in the "Blocks pilot" column of the remaining slices below.

### Built after slice 8 (state in `docs/build-log.md`)

| # | Slice | Rules in scope |
|---|---|---|
| 9 | POS screens (Q-126, Q-127) | LOC, SYN |
| 10 | Customers by phone, promo codes, Urdu, own profile, pack names (Q-128 to Q-131) | ACC-1, LOC, PRM-1 |
| 11 | Counter error handling, customers and khata payments (Q-157, Q-158) | ACC-1, ACC-4, SYN-6, LOC-2 |
| 12 | Returns, exchanges, voids and cancellations (Q-162) | RET-1, RET-2, RET-3, PRM-2 |
| 13a | Batches at receiving and the counter's shelf MRP (Q-170, Q-174, Q-175) | STK-2, SAF-2 |
| 13b | Stock screen, batch search, shelf checks and returns to a distributor (Q-171 to Q-176) | STK-2, STK-4, RET-4 |
| 14 | Reports and reconciliation (Q-167, Q-177, Q-181 to Q-183) | ACC-2, ACC-5, ACC-1 |
| 15 | Users, permissions and audit (Q-184 to Q-188) | AUD-1, PRM-1, PRM-4 |

### Remaining slices (order agreed 2026-12-20 after an outside review)

The numbers are names; the Order column is the build order. Each slice still starts with its own plan, contracts and question batch. "Blocks pilot" means no pharmacy uses the product until the slice is merged. Slice 19 runs in parallel with the others: it waits on a contracted pharmacist and catalog data, which take calendar time, not code.

| Order | # | Slice | Blocks pilot | Rules in scope |
|---|---|---|---|---|
| 1 | 21 | Rule coverage: rule-ID tests, and any fixes they show, for behaviour with no rule-named tests yet. Replay tests: the same documents delivered shuffled, duplicated and delayed give the same final stock and khata balances. The registry check fails on a `not_yet` rule with no slice or deferral (Q-192). Staff identity on Netrex operator commands, checked against `staff_users`, with the server login recorded (Q-193). The stale registry entries for RET-4 and STK-4 (built in 13b) become `required` | yes | TXN-3, TXN-4, STK-5, STK-8, STK-9, ACC-3, ENG-1 |
| 2 | 22a | Batch pick and expiry block: batch scan or pick at the counter whenever the product has a received batch that is expired or within the owner's margin and not confirmed gone, ignoring estimated batch quantities (Q-190); blocking a picked batch that is expired; batch and expiry printed on the receipt for those lines; opening stock without batches is a stated blind spot; expiry checks use the later of the PC clock and the last server time; offline sales made before the counter knew are kept and flagged. Recalls are slice 25 | yes | SAF-1 (expiry), STK-2 |
| 3 | 16a | Monitoring, backup scripts and runbook, before the VPS (Q-205): the alert checks for database health, WAL archive age, backup failures, queue and inbox backlog, review-queue growth, disk, failed jobs and counters unsynced for more than 24 hours, plus the alerts in Q-191 (product-quantity and khata reconciliation differences; leases ending within 3 days, shown to the store too); backup and restore scripts (pgBackRest with `archive_timeout = 60`, the nightly encrypted dump) tested against the local PostgreSQL on the Mac; a deploy and operations runbook. Not on cPanel: shared hosting cannot run PostgreSQL 18 with the app roles, Redis and Horizon, or pgBackRest | yes | REC-2, REC-5 |
| 4 | 18 | Catalog linking and provisional items: each pilot store's active products are linked to the global catalog before go-live; new products from purchase entry go to a linking queue with a same-day target, worked by Netrex staff through operator commands that require a staff identity (Q-193). The owner names who staffs the queue | yes | CAT-3 |
| 5 | 20 | Unpaid stores: online, an unpaid store is read-only for new documents but can always sync pending bills and export its data; Netrex sets billing status by an operator command with a staff identity. The offline lease is already built (SYN-4, slice 7). Before the first invoice is due | before first invoice | PRM-6 |
| 6 | 16b | Production server, once the VPS is bought (Q-205): one app server (Laravel, Redis, Horizon) and one database server; WAL push to object storage in a second location and the nightly encrypted dump to a second provider, wired and checked; the uptime check run outside the hosting provider, alerting through a channel independent of the app server; the runbook followed end to end | yes | REC-1, REC-2, REC-3, REC-5 |
| 7 | 17 | Restore drill (on the VPS, after 16b; Q-205): a scripted, timed full restore with its runbook, from pgBackRest and, separately, from the nightly dump. Cases: counters keep selling, and after the `server_epoch` change re-send every bill they hold, acknowledged ones included (SYN-5); records created or changed on the server inside the lost window, of any length (Q-189): an unknown device gets "unknown device, re-enrol" with nothing stored, and the counter keeps selling until the owner re-approves it; bills from known devices naming lost users, products or customers park in the review queue until the record is re-created with its original ID; every identity sequence is advanced by a large margin before the app reopens, and the drill tests it; the runbook redoes revocations made in the window. The restore report lists the actual window, so the owner can re-enter back-office work, and each unknown device with its lease deadline. Register numbers are reissued in posting order once SAF-4 exists. It must pass before any pharmacy depends on the product, then monthly. Target 4 hours, signed by the business owner | yes | REC-3, REC-4, SYN-5 |
| before a registered store | 26 | Output tax for registered stores (Q-195): a tax rate per product (with the exempt medicines), output tax on each sale line's `tax_treatment` for a store on the `registered` profile, and the receipt's tax line; the accountant's worked examples first (ENG-2). Until it is merged, no pilot store is registered | for a registered store | ACC-3 (output tax) |
| parallel | 19 | Medicine classification: a contracted pharmacist verifies each medicine concept's classification per rule version (medicinal or not, capture level, controlled register, licence restrictions, QP supervision). Rule versions: Punjab Drugs Rules 2007, and the 2026 draft as an unverified, configurable version. Punjab only: confirm every pilot store is in Punjab | no | CAT-2, RX-2 |
| now | 25 | Recalls (brought forward 2026-12-22 while the VPS is delayed): recall records on the web; blocking recalled batches at the sale, with a warning for other listed batches (Q-173: recalls follow batch scanning) | no | SAF-1 (recalls), RX-5 (recalls) |
| now | 22b | Prescription module (hold lifted by the owner 2026-12-22), part 2: capture level per classification inside the sale (none, acknowledgement, prescription reference, full record), offline too; prescription records on the web, readable only by QP, manager and owner and enforced by RLS; private photos and patient data, every access logged. Needs slice 19's classifications | no | RX-1, RX-4, SAF-5, PRM-3, PRM-5 |
| now | 22c | Prescription module, part 3 (hold lifted by the owner 2026-12-22): the controlled register (Schedule B/D), written in the movement's transaction; numbers in posting order; late entries marked; web register and printouts. Needs 22a's batches | no | SAF-4, PRM-3, RX-5 (retention) |
| on hold | 22d | Licence restriction warning: a licence type (Form 9 or 10) on each branch, and `LICENCE_RESTRICTION` raised on purchases and sales, shown to the owner only, never blocking. Waits for the legal advice on who can demand such records and for the confirmed mapping (Q-233) | no | STK-6 (licence restriction) |
| now | 23 | Super admin panel (brought forward by the owner 2026-12-23; Q-253 to Q-256): Filament screens for Netrex staff, including a tenant's audit trail read only under an active support grant (Q-188). Reads a tenant as its support user under a grant, never through a role that bypasses RLS | no | PRM-4, AUD-1 |
| now | 24 | Substitute suggestions by salt (brought forward by the owner 2026-12-22): salt search at the counter; another brand of the same verified concept in place of the one asked for, confirmed by a QP, never automatic; recorded on the sale and listed on the web. Useful only once products are linked and classified (18, 19) | no | SAF-3, PRM-3 |

### Pilot gates (checks, sign-offs and owner actions, not slices)

- Buy the VPS (Q-205): slices 16b and 17 need it and both block the pilot, so its purchase sets the pilot date. ENG-3 and ENG-4 run on it.

- Windows, now rather than late, on real pilot hardware: silent printing, cash drawer, install and update (the slices marked "manual acceptance pending" in the build log); Urdu on the thermal printer, which may have to print as an image; confirm from discovery that no pilot PC runs Windows 7 or 8 (D1); code signing for the installer, so SmartScreen and antivirus do not warn (SYN-9).
- ENG-2: accountant sign-off of the worked examples (`costing.md` and the two tax profiles). Claude acts as the accountant for the online MVP; book a real accountant before the first real purchase is entered, because re-costing is free while there is no history.
- ENG-3: 200 timed five-item sales on the minimum supported PC, under 20 seconds at p95, online and offline, run on a typical low-end shop PC with a hard disk.
- ENG-4: a load test at twice the peak measured in discovery, plus the reconnect storm after an outage, when every counter sends its backlog at once; pass and fail limits written down first.
- REC-4: the owner signs the 4-hour restore target knowing that counters keep selling but back-office work stops during a restore.
- Catalog: start the pharmacist contract and the catalog and salt data now (slices 18, 19, 22b, 24 depend on them).
- Every pilot store is on the `unregistered` tax profile until slice 26 is merged (Q-195); confirm each store's sales-tax registration in discovery.
- Pilot stores are told in writing to keep their paper prescription and controlled-drug registers (D7, SAF-4); until 22c is merged, the paper registers are the only ones.
- Controlled medicines are counted before go-live (STK-7, Q-245): Reports > Controlled register lists none as never counted before the store's first sale.
- Catalog linking (Q-216): `php artisan catalog:unlinked --tenant=<store> --staff=<email>` prints nothing before the store's first sale, and `php artisan catalog:queue --staff=<email>` has no row past its due time.
- Open questions marked "pending owner review" or "open" in `docs/questions.md`, reviewed by the owner.

### Later, not slices yet

- After ten paying stores, and R3: everything in `docs/deferred.md`. This includes REC-6, the warm standby, and ACC-6, the journal and accounting screens in R3.

## Prompt template

> Read CLAUDE.md, docs/decisions.md, docs/deferred.md, docs/rules/<families>.md and docs/contracts/. Implement slice <n>: <description>. Rules in scope: <IDs>. Out of scope: everything else. First list the tests you will write per rule ID and the files you will touch. Do not write code until I approve.

## Review prompt (fresh session)

> Read CLAUDE.md, docs/rules/ and docs/deferred.md. Review this diff only for: does it violate any rule in docs/rules, or build anything in docs/deferred.md? List violations with rule IDs. Do not suggest improvements.

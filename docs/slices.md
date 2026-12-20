# Build slices (in order)

Each slice: fresh Claude Code session, plan mode, approve the test list, implement, review the diff in a second fresh session against `docs/rules` and `docs/deferred.md`, read money and stock code yourself, commit.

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

Slices 2–7 are the first pilot scope.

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

### Remaining slices (listed 2026-12-20; the owner picks the order)

The numbers are names, not a fixed order. Each slice still starts with its own plan, contracts and question batch.

| # | Slice | Rules in scope |
|---|---|---|
| 16 | Production server, backups and monitoring: one app server (Laravel, Redis, Horizon) and one database server; pgBackRest WAL push to object storage in a second location (`archive_timeout = 60`); a nightly encrypted dump to a second provider; alerts for database health, WAL archive age, backup failures, queue and inbox backlog, review-queue growth, disk, failed jobs and counters unsynced for more than 24 hours; a deploy and operations runbook | REC-1, REC-2, REC-3, REC-5 |
| 17 | Restore drill: a scripted, timed full restore with its runbook. Counters keep selling and re-send unacknowledged bills; register numbers are reissued in posting order (SAF-4, once it exists). It must pass before any pharmacy depends on the product, then monthly. Target 4 hours, signed by the business owner | REC-3, REC-4 |
| 18 | Catalog linking and provisional items: each pilot store's active products are linked to the global catalog before go-live; new products from purchase entry go to a linking queue with a same-day target | CAT-3 |
| 19 | Medicine classification: a contracted pharmacist verifies each medicine concept's classification per rule version (medicinal or not, capture level, controlled register, licence restrictions, QP supervision). Rule versions: Punjab Drugs Rules 2007, and the 2026 draft as an unverified, configurable version | CAT-2, RX-2 |
| 20 | Unpaid stores: online, an unpaid store is read-only for new documents but can always sync pending bills and export its data. The offline lease is already built (SYN-4, slice 7) | PRM-6 |
| 21 | Rule coverage: rule-ID tests, and any fixes they show, for behaviour that has no tests named by rule yet | TXN-3, TXN-4, STK-5, STK-8, STK-9, ACC-3 |
| 22a | Prescription module, part 1: batch scan or pick at the counter; recall records on the web; blocking expired and recalled batches at the sale, with a warning for other listed batches; offline sales made before the counter knew are kept and flagged (Q-173: recalls follow batch scanning). On hold by the owner (2026-12-20) | SAF-1, RX-5 (recalls), STK-2 |
| 22b | Prescription module, part 2: capture level per classification inside the sale (none, acknowledgement, prescription reference, full record), offline too; prescription records on the web, readable only by QP, manager and owner and enforced by RLS; private photos and patient data, every access logged. Needs slice 19's classifications. On hold | RX-1, RX-4, SAF-5, PRM-3, PRM-5 |
| 22c | Prescription module, part 3: the controlled register (Schedule B/D), written in the movement's transaction; numbers in posting order; late entries marked; web register and printouts. Needs 22a's batches. On hold | SAF-4, PRM-3, RX-5 (retention) |
| 23 | Super admin panel: Filament screens for Netrex staff, including a tenant's audit trail read only under an active support grant (Q-188). After pilots | PRM-4, AUD-1 |
| 24 | Substitute suggestions by salt, a QP confirms, never automatic. Needs salt data in the catalog. After pilots | SAF-3 |

### Pilot gates (checks and sign-offs, not slices)

- Manual acceptance on a real Windows 10 or 11 PC for the slices marked "manual acceptance pending" in the build log: silent printing, cash drawer, install and update.
- ENG-2: accountant sign-off of the worked examples. Claude acts as the accountant for the online MVP.
- ENG-3: 200 timed five-item sales on the minimum supported PC, under 20 seconds at p95, online and offline.
- ENG-4: a load test at twice the peak measured in discovery, with pass and fail limits written down first.
- Open questions marked "pending owner review" or "open" in `docs/questions.md`, reviewed by the owner.

### Later, not slices yet

- After ten paying stores, and R3: everything in `docs/deferred.md`. This includes REC-6, the warm standby, and ACC-6, the journal and accounting screens in R3.

## Prompt template

> Read CLAUDE.md, docs/decisions.md, docs/deferred.md, docs/rules/<families>.md and docs/contracts/. Implement slice <n>: <description>. Rules in scope: <IDs>. Out of scope: everything else. First list the tests you will write per rule ID and the files you will touch. Do not write code until I approve.

## Review prompt (fresh session)

> Read CLAUDE.md, docs/rules/ and docs/deferred.md. Review this diff only for: does it violate any rule in docs/rules, or build anything in docs/deferred.md? List violations with rule IDs. Do not suggest improvements.

# PharmicaPro: Product and Technical Plan (R1)

10 Dec 2026 · Asad Ali Haider

## Summary

PharmicaPro is a pharmacy POS and inventory SaaS for Pakistani medical stores, built by Netrex Solutions in Gujranwala. **The goal for R1 is a small, stable MVP:** every counter keeps selling when the internet or the server is down, stock and money stay correct, and records support the store at inspection. Anything that only protects against rare events, or that only larger customers need, waits until the first ten paying stores.

The most important design choice: **the POS is a thin desktop app holding its own data**, and the server first stores each signed bill safely and only then posts it. An internet drop, a long shutdown and a server outage are all survivable, and a sale that happened is never thrown away.

## Decision log (settled)

These decisions are settled. Reopen one only with a new fact (usually from discovery).

| # | Decision | Why | New fact that would reopen it |
|---|---|---|---|
| D1 | POS runs in a thin desktop shell (Tauri) around the React POS, on Windows 10 or later counter PCs; phones are for the back office and owner dashboard only | Durable local storage, silent printing, cash drawer; counters keep selling through internet and server outages | More than about 30% of surveyed counter PCs run Windows 7 |
| D2 | Offline-first with two-stage ingest: the server first stores each signed bill in an append-only inbox and acknowledges it, then posts it; a valid signed sale is always posted, possibly with flags | A sale that happened is never rejected, and one bad document never blocks the rest | — |
| D3 | One app server and one database server, with asynchronous WAL archiving to a second location and nightly dumps; no synchronous replication and no warm standby in R1 | Synchronous replication adds an everyday failure mode to guard a rare one; devices hold signed acknowledgements to restore what a server loss drops | Losing two minutes of back-office entries proves unacceptable to stores |
| D4 | Moving weighted average cost per product and branch; batch tracked from scans and open packs, strictly for controlled products | Loose strips carry no batch code; weighted average is allowed under IAS 2 (accountant to confirm) | The accountant rejects weighted average |
| D5 | No QP duty tracking in R1: controlled entries record who dispensed, as a paper register does, and nothing flags or reports QP presence | Tracking creates records about the store that others may demand, and its passkey and re-verification build is large for a legally gated feature | Legal advice confirms duty records are safe to hold and stores ask for them |
| D6 | Medicine classification verified per medicine concept by a contracted pharmacist; products link to a concept; unlinked products sell with a flag | One verification covers every brand; sales are never blocked by catalog work | No pharmacist can be contracted |
| D7 | Controlled (Schedule B/D) sales can be captured offline as full provisional register entries; register numbers are assigned at sync; the paper register remains the store's legal record | The electronic number has no legal weight in R1, so forcing an online number only pushed stores onto paper during outages | The authority accepts an electronic register, so numbers gain legal weight |
| D8 | One legal entity and one branch per pilot store; the schema carries `legal_entity_id` and `branch_id` from day one | Keeps multi-entity chains and transfers possible later without building them now | Most pilot stores run two or more counters, which needs shared local state |
| D9 | R1 keeps sub-ledgers (stock, khata, distributor, cash and tenders) reconciled nightly; the double-entry journal comes with R3's accounting screens and is generated from the immutable documents | No one reads a journal until R3; the documents allow posting history later | — |
| D10 | Default tax profile is "unregistered retailer": no output tax on bills, purchase tax goes into cost; a registered profile adds output and input tax | Most target stores are not registered for sales tax, and MRPs are tax-inclusive | A meaningful share of stores are registered for sales tax |
| D11 | Stack: Laravel 13 on PHP 8.5, PostgreSQL 18.7, Redis + Horizon, Filament back office, React + TypeScript POS inside Tauri | Founder's strengths; boring, proven parts | — |
| D12 | Pilot price PKR 1,000 per branch per month, free setup; non-pilot price includes the contracted pharmacist and support | Pilots prove value; real pricing set after pilots | — |
| D13 | Tax planning for Netrex: PRA rate 0%, 5% or 16%, pending written advice | Classification of the service is not yet confirmed | — |

**Deferred until after ten paying stores:** branch transfers and multi-branch tenants, multi-entity accounting, warm standby and failover, tamper-proof audit copies, serialized packages, QP duty tracking and the cross-tenant QP registry, prescription refill logic, self-signup, settlement of card and wallet payments, expiry-claim workflow states, SMS and WhatsApp, custom domains. **R3:** double-entry journal and accounting screens (from stored posting facts), FBR integration (earlier if chains need it), HR and payroll, customer mobile app.

## About Netrex Solutions and the product

Netrex Solutions ([netrexsol.com](https://netrexsol.com)) is a software company in Gujranwala, registered as a sole proprietorship on its founder's NTN. Its founder, Asad Ali Haider, is a full-stack developer with 7+ years in Laravel, PHP, Vue/React, Node.js and React Native, and has built products for clients in Pakistan and abroad, including the City Care Lab app and website.

**PharmicaPro** is a multi-tenant pharmacy POS and inventory SaaS sold as "PharmicaPro by Netrex Solutions".

**Why pharmacies first:**

- Punjab has about 75.6k valid drug-sale licences (CDSL portal, checked Dec 2026). A 2024 survey of 598 Punjab outlets found 31.9% had no computerized technology.
- Warm introductions through family-owned medical stores and the City Care Lab network.
- DRAP's 2D barcode rule gives stores a new reason to adopt software that scans batch and expiry.
- Being in Gujranwala allows in-person setup and support.

## Market and pilot pricing

The market already has a dozen Pakistani pharmacy products priced from PKR 600 to about 7,000 a month, so the product competes on reliability during outages, local service and setup.

**Target customers, in order:** independent single-branch medical stores (Form 10, 1–3 staff) in Gujranwala; pharmacies (Form 9); small chains after ten paying stores.

| Product | Model | Plan and price (PKR) | Checked |
|---|---|---|---|
| [Moneypex](https://moneypex.com/pk/pharmacy-management-pos-software) | Cloud | Pharmacy POS 2,500/mo; FBR add-on 2,000/mo | Dec 2026 |
| [HysabOne](https://hysabone.com/industries/pharmacy/) | Cloud | From 3,499/mo billed yearly | Dec 2026 |
| [JPharmaPlus](https://jantrah.com/pharmacy-management-software) | Cloud | 1,500/mo (3 users); 3,000/mo (8 users) | Dec 2026 |
| [PharNix](https://pharnix.com/) | Cloud + desktop sync | 600/mo promo (1,200 regular) | Dec 2026 |
| [Mint POS](https://www.mintpos.pk/pos-for/pharmacy) | Offline-first hybrid | 2,499 / 4,499 / 6,999 per branch/mo | Dec 2026 |
| MediPOS (Innobrains) | Desktop or cloud | 23,750 one-time, or 23,750/yr cloud | Dec 2026 |
| RxVault / SignaDesk / PharmaPro | Desktop | 38,000–42,600 one-time | Dec 2026 |

**Pilot pricing:** PKR 1,000 per branch per month (PKR 12,000 yearly preferred); free setup (catalog import, opening stock, printer and training); price set per tenant by super admin. At PKR 1,000 about 150–180 branches would be needed to net PKR 120,000 a month, so non-pilot prices will be higher.

## Releases

| Release | Contents |
|---|---|
| R1: Lean core | Desktop POS shell with offline-first billing, returns and exchanges, pay-outs; customers and khata; prescriptions and controlled register; cash closing; catalog with concept verification; stock, purchases, distributors, reorder; expenses; sub-ledgers, reconciliation and reports; users, roles, audit; email notifications; Urdu and English; Filament back office and super admin; manual onboarding |
| After ten paying stores | Branch transfers and multi-branch tenants; multi-entity; warm standby and failover; tamper-proof audit copies; serialized packages; cross-tenant QP registry; self-signup; payment settlement; expiry-claim states; SMS and WhatsApp; custom domains |
| R3: Extras | Double-entry journal and accounting screens; FBR via PRAL (earlier if chains need it); HR and payroll; customer mobile app |
| On request | One-time-licence offline edition; macOS build |

## Modules in R1

| Module | What it does | Rules |
|---|---|---|
| POS / billing (desktop shell) | Search by name, salt or barcode; box/strip/tablet units; discounts within limits; hold and resume; cash, card, JazzCash, Easypaisa, Raast and split tender; provisional items for products not in the catalog; pay-outs from the till; Urdu or English receipts; works offline | STK, SAF, SYN, ACC-4 |
| Returns and exchanges | Returns and exchanges linked to the original line, offline too; no-invoice returns with approval; quarantine; voids; cancelling an unsynced bill | RET |
| Customers and khata | Profiles, udhaar within credit limits, payments, ageing | ACC-1 |
| Prescriptions and controlled register | Capture levels per rule; prescription records; register as a running record of every movement of scheduled drugs, offline too; daily printout | RX, SAF-4 |
| Cash closing | Shift and day-end per counter, pay-outs, cash difference, roznamcha | SYN-6 |
| Catalog | DRAP-based list; medicine concepts verified by a contracted pharmacist; brand-to-concept links; salt search and substitute suggestions; unit conversions; trade price required at activation | CAT |
| Stock | Movement ledger; expiry and recall pull lists; adjustments and rolling counts; progressive onboarding; optional sell-through | STK |
| Purchases and distributors | Quick-receive; invoices with TP, bonus, discount; purchase returns and expiry credits; distributor ledger | STK-6, RET-4 |
| Reorder | Short list, reorder levels, POs per distributor | — |
| Expenses | Rent, electricity, salaries, petty cash | ACC-1 |
| Sub-ledgers and reports | Stock value, khata, distributor dues, cash and tenders, reconciled nightly; sales, profit, expiry and top-item reports | ACC |
| Users, roles and audit | Roles including QP (for controlled entries); sole-operator mode; 2FA for owners; append-only audit log with a daily hash digest | PRM, AUD |
| Notifications | Email (daily summary with audit digest, low stock, near-expiry, dues) | AUD-1 |
| Onboarding and billing | Manual onboarding; Excel import; per-tenant price; payment links; read-only when unpaid | STK-7 |
| Super admin | Tenants, prices, catalog moderation, audited support access | PRM-4 |
| Settings and language | Full Urdu (right-to-left) and English UI; receipt templates; tax profile | ACC-3 |

## Core rules (authoritative)

Each rule is defined once here. Every rule has a test, check or sign-off in the traceability table.

### Stock and costing (STK)

- **STK-1 Ledger:** `stock_movements` is the source of truth; `stock_balances` is a projection updated in the same transaction, with a nightly recompute that alerts on any difference. Quantities are integers in a base unit (tablet, mL, piece); pack conversions are versioned and never changed once used.
- **STK-2 Product quantity is the hard rule; batches are tracked honestly:** stock per product must be correct. A DataMatrix scan always confirms the batch. Scanning a box and choosing the strip or tablet unit sets that product's open-pack pointer, and loose sales take the open pack's batch, never an assumed earliest expiry. If the batch is unconfirmed and stock with different MRPs may be on hand, the POS charges the lowest such MRP or asks for a pick. A batch is presumed gone once units sold since its receipt exceed everything received up to and including it, plus a margin; counts and expiry pulls confirm it. Expiry warnings and recalls work from the batches not yet presumed or confirmed gone. Controlled products need a scanned or picked batch (SAF-4).
- **STK-3 Weighted average cost:** each product carries a moving weighted average cost, updated on every receipt (line cost after bonus and discounts, plus non-recoverable tax, divided by billed plus bonus units). If counted on-hand stock is zero or negative when a receipt arrives, the new average is the receipt cost, and the cost difference on the negative units goes to a cost variance account. Uncounted products follow STK-7 instead. COGS uses the average at the time the sale is posted. Every amount derived at posting (COGS, variances, true-up splits) is stored as an immutable posting fact (document, category, amount); reports read these facts and R3 maps them to accounts. The accountant confirms the method (ENG-2).
- **STK-4 Stock states:** saleable, quarantine, with supplier, written off. Only saleable stock can be sold.
- **STK-5 Negative stock:** online, insufficient stock is rejected unless a manager overrides or the store has switched on sell-through. Sales that happened offline are always posted, even if stock goes negative, and are flagged for reconciliation.
- **STK-6 Purchases and quick-receive:** receiving is online. A quick-receive puts stock on the shelf at the last trade price (or the catalog TP for a new product) before the invoice is keyed. When the invoice arrives, the cost difference is split: the lesser of the quick-received quantity and current on-hand stock adjusts the average, and the rest goes to the cost variance account. Quick-receives unmatched after 48 hours are flagged. Duplicate supplier invoices (same supplier, number and date) are rejected unless a manager confirms a re-issue. Licence restrictions (for example, products limited to Form 9 pharmacies) show a warning to the owner only and never block.
- **STK-7 Opening stock and progressive onboarding:** every product needs a trade price when it is activated. Opening stock loads through an auditable document. A store may start progressively: a product stays "uncounted" until its first count. Its quantity is treated as unknown, not negative: sales post COGS at the last receipt cost, receipts post no variance, and it is left out of stock value, with reports showing how many products are uncounted. The first count sets opening stock as counted quantity plus units sold minus units received (plus or minus other movements) since go-live, recorded against opening balance. Controlled products are counted before go-live.
- **STK-8 Branches:** stock, prices and reports are kept per branch from day one; pilots are single-branch, and transfers between branches come after ten paying stores.
- **STK-9 Locking:** multi-line documents lock stock rows in sorted product order; posting uses a short lock timeout; deadlocks retry with the same document ID.
- **STK-10 Counts and unsynced bills:** each count records every device's posted-through sequence mark (TXN-1). A bill that happened before the count but posts after it adjusts the count variance, not the balance. The count screen warns if a device has not synced since before the count started.

### Returns (RET)

- **RET-1 Returns and exchanges:** a return or exchange is linked to the original sale line and capped at its remaining quantity; every device keeps 90 days of the store's sale lines so it can link any counter's receipt offline. Returned stock re-enters at the original line's cost, into quarantine until a manager releases or writes it off. Offline, the cash refunded or collected is recorded at once, refunds are capped in value per shift, and the server flags any receipt refunded at two counters. An exchange is one document: the return line and the new sale line together.
- **RET-2 No-invoice returns:** need a reason and a manager's approval and never add saleable stock directly. Offline, the manager approves with their PIN; such approvals are marked as weaker and listed for the owner.
- **RET-3 Voids and cancellations:** a void of a synced bill is a reversal document, approved and online. A bill not yet synced can be cancelled on the same counter with a reason; both sync together.
- **RET-4 Purchase returns and expiry credits:** purchase returns credit the distributor at the billed rate; the difference from average cost goes to a purchase-return variance account. Expiry stock sent back is recorded as with supplier; the distributor's credit, when it arrives, is posted as a purchase return.

### Sub-ledgers and accounting (ACC)

- **ACC-1 Sub-ledgers in the same transaction:** each document updates stock, khata, distributor, cash and tender sub-ledgers in the same transaction. Documents are never edited; corrections are new documents. Each record carries tenant, legal entity and branch.
- **ACC-2 Nightly reconciliation:** a nightly job checks stock value against movements, khata and distributor balances against their documents, and cash and tenders against closings, and shows differences on a screen.
- **ACC-3 Tax profiles:** the default profile is "unregistered retailer": bills show no output tax line and purchase tax goes into cost. A "registered" profile records output and input tax. Each line keeps a snapshot of its tax treatment; changing settings never changes posted lines.
- **ACC-4 Tenders, pay-outs and rounding:** each sale records its tenders (cash, card, JazzCash, Easypaisa, Raast, or a split), with a reference for non-cash payments; non-cash tenders can be recorded offline. Pay-outs from the till are documents. Cash rounding is recorded per bill. Settlement of provider payments comes later.
- **ACC-5 Dates:** each document keeps its occurrence time, business date and posting time; daily reports close by business date, and late documents are marked rather than changing closed days.
- **ACC-6 Journal later:** the double-entry journal and accounting screens come in R3, mapped from the stored posting facts (STK-3) and documents; the accountant signs off the posting map before R3 starts.

### Permissions (PRM)

- **PRM-1 Roles:** super admin, support, owner, manager, qualified person (QP), cashier.
- **PRM-2 Approvals:** discounts above limit, overrides, no-invoice returns, voids, adjustments and quarantine release need a manager or owner other than the person who started them. **Sole-operator mode:** a one-person shift lets the owner approve their own action after a passkey or 2FA check; each one appears on an exception report.
- **PRM-3 Dispensed by:** controlled entries and substitute confirmations record the user who dispensed, as a paper register does. R1 has no QP duty state, flag or pending list.
- **PRM-4 Support and super admin:** support access is read-only by default, time-limited, logged and shown to the owner; super admin cannot read business data outside audited support access and cannot delete tenant data.
- **PRM-5 Patient data access:** prescriptions, patient details and register entries are readable only by the store's QP, manager and owner; cashiers can create them but not browse them. This is also enforced by row-level security using the role set in the transaction context (TEN-2).
- **PRM-6 Unpaid stores:** become read-only for new documents online but can always sync pending bills and export data; offline, the device follows its licence lease, which never runs past the paid-through date plus grace (SYN-4).

### Counter safety (SAF)

- **SAF-1 Expired and recalled:** a batch confirmed as expired or recalled is blocked; for other batches still on the list the POS warns (STK-2). Expiry checks use the later of the PC clock and the last server time. A sale that happened offline before the device knew is kept and flagged.
- **SAF-2 MRP:** a line's price is quantity × pack MRP ÷ pack units, rounded once per line; unit prices are never stored rounded. Selling above that is blocked. Until legal advice decides the rounding stance, a bill may exceed the exact total by at most Rs 1, and such bills are flagged.
- **SAF-3 Substitutes:** salt search only suggests; a QP confirms; never automatic.
- **SAF-4 Controlled register:** a running record of every movement of controlled (Schedule B/D) products, written in the same transaction as the movement, so its balance always equals stock. A controlled sale can be captured offline as a full entry (prescriber and registration, patient name and address, drug, manufacturer, scanned or picked batch, quantity, dispensed by). Register numbers are assigned at posting in posting order; entries that arrive late are marked, and printed balances never change retroactively. After a server restore, numbers are reassigned in posting order and affected printouts are marked "reissued". A real sale is never refused: missing stock posts with a discrepancy entry. Stores keep their paper register as the legal record and write its serial on the prescription until the drug authority confirms what it accepts.
- **SAF-5 Health data:** prescription images and patient details are stored privately, accessed only per PRM-5, every access logged; the counter caches only what offline capture needs; logs and error tracking never contain patient data.

### Catalog (CAT)

- **CAT-1 Structure:** medicine concept (ingredients, strength, form) → product (brand, manufacturer, registration) → pack (pack size, units, GTIN, trade price, reference MRP) → batch (number, expiry, printed MRP). The printed batch MRP is authoritative.
- **CAT-2 Concept verification:** a contracted pharmacist verifies each medicine concept's classification per rule version: medicinal or not, prescription capture level (RX-1), controlled register, licence restrictions (such as Form 9 only), QP supervision. Products inherit classification through a verified link; nothing is guessed from names. A store's own catalog edits never touch regulatory fields. The pharmacist and a lawyer confirm the schedule mapping.
- **CAT-3 Linking and provisional items:** each device holds the global catalog (GTIN to product to classification). Each pilot store's active products are linked before go-live; new products from purchase entry go to a linking queue with a same-day target, and unlinked products sell as medicinal with a flag. A scan that resolves to a known product is always sold as that product, never as a provisional item. A product not in the catalog at all can be sold as a provisional item (scan or name, MRP, quantity) and linked later; name-only provisional items are capped per shift and listed for the owner daily.

### Pharmacy compliance (RX)

- **RX-1 Capture levels:** each classification sets what the counter must capture: none; acknowledgement (one tap); prescription reference (prescriber and number, typed or photographed); or full record (structured prescription and register entry, for controlled drugs). This keeps ordinary sales fast.
- **RX-2 Rule versions:** classifications are held per rule version (Punjab Drugs Rules 2007; the 2026 draft as an unverified, configurable version until gazetted).
- **RX-3 QP duty tracking (deferred):** not in R1 (D5). If added later, it needs the legal advice on data custody first.
- **RX-4 Prescriptions:** a full record holds prescriber, patient, drug, quantity, directions and a reference to the retained original; prescribers and patients created offline travel inside the first document that uses them. Refill logic comes later. A photo is an attachment, not the original.
- **RX-5 Recalls and retention:** a recall record lists affected batches and drives the pull lists (STK-2). Records are kept for the legal period (assumed at least 3 years), with legal holds blocking deletion.

### Audit (AUD)

- **AUD-1 Append-only, hash-chained log:** the application database role cannot change or delete audit rows. Each event records actor, reason, tenant, branch and before/after references, in the same transaction as its command; refusals and conflicts are logged on a separate connection so a rollback cannot erase them. A background job hash-chains each closed time window of audit rows and inbox hashes per tenant (no lock on every write), and the day's digest appears in the owner's daily summary email, so later tampering by anyone, including Netrex, would be visible.

## Architecture

One Laravel backend serves the desktop POS shells (through a versioned sync API) and the Filament back office.

ARCHDIAGRAMPLACEHOLDER

The desktop shell holds its own data and sends signed documents; the server stores them in an inbox, then posts them and derives stock and sub-ledgers. The dashed box is the future one-time-licence edition.

### Stack

| Layer | Choice | Notes |
|---|---|---|
| Backend | Laravel 13, PHP 8.5 (current patch, pinned) | Modular monolith in `app/Modules/*`; business logic in plain PHP services; boundaries checked in CI |
| Database | PostgreSQL 18.7 on its own server | 19 is adopted after its first minor release; row-level security; encrypted volume |
| Queues | Redis + Horizon on the app server | Stage-2 posting and notifications run as idempotent jobs |
| POS | React + TypeScript inside Tauri 2 | Needs WebView2, so Windows 10 or later; local SQLite; silent ESC/POS printing; cash drawer; signed updates |
| Back office | Filament | Owners, managers, super admin; works on phones |
| Auth | Laravel Sanctum | Per-device tokens for POS shells; `__Host-` session cookies for the back office |
| Files | S3-compatible object storage | Private buckets for prescription images and backups |
| Errors | Sentry | Allowlisted fields only |

### Tenancy (TEN)

- **TEN-1 Two walls:** application scopes plus PostgreSQL row-level security with `FORCE`; the application role does not own tables and has no `BYPASSRLS`; migrations run from CI with a separate owner role and short-lived credentials.
- **TEN-2 Context:** every request and job runs in one transaction (enforced by middleware) that sets `SET LOCAL app.tenant_id` and the user's role; policies read these through a sub-select; missing context fails closed.
- **TEN-3 Keys:** tenant-owned tables carry `tenant_id` first in unique constraints and foreign keys, plus `legal_entity_id` and `branch_id`; tenant and branch always come from the authenticated user or device, never request data.
- **TEN-4 Subdomains:** each tenant gets `{slug}.<product domain>` for its back office login; a user is refused on another tenant's subdomain.

### Documents and sync (TXN)

- **TXN-1 Two-stage ingest:** stage 1 checks the device signature, appends the raw signed bytes to an append-only inbox and acknowledges; that acknowledgement is what "backed up" means on the device. Stage 2 posts each device's documents one at a time in device-sequence order, each in its own transaction. Invariant, proven by a fuzz test: any decodable signed sale posts, possibly with flags; unknown references map to suspense records (unknown product, unknown customer). Only undecodable bytes go to review, and documents that depend on one under review are held, not failed. A gap in a device's sequence is flagged after a timeout and never waited on. A sweeper re-queues any unposted inbox rows, so Redis is never the source of truth. Rejection exists only for a bad or missing signature.
- **TXN-2 Idempotency:** each document has a UUIDv7 created on the device, unique per tenant and device, with a SHA-256 hash of the exact bytes first sent (`INSERT … ON CONFLICT DO NOTHING`). Same ID and hash returns the original result; a different hash is a logged conflict for review.
- **TXN-3 Immutable documents:** posted documents are never edited; corrections are new documents. Sale lines keep price, MRP, tax treatment, batch, unit conversion and cost.
- **TXN-4 Schema versions:** a document keeps the schema version it was created in; the server keeps a decoder for every past version forever, so a device that was off for weeks can still sync.
- **TXN-5 One transaction:** stage 2 writes a document, its stock movements, sub-ledger entries and register entries together or not at all; notifications go through a transactional outbox after commit.

### API

- Versioned REST API (`/api/v1`) with OpenAPI types generated for the POS.
- `POST /sync/documents` accepts batches of signed documents (sales, exchanges, returns, cancellations, pay-outs, customer payments, cash closings, controlled entries) into the inbox.
- `GET /sync/state` returns catalog, prices, stock snapshot and credit limits changed since the device's cursor, plus a "posted through device sequence N" mark for each device; the shell re-applies its own documents above N so stock and credit headroom are never overstated. The cursor is gap-safe (a transaction-snapshot watermark, so rows committed out of order are never skipped) and includes deletions.
- Every response carries the server epoch; after a server restore the epoch changes and devices re-send their documents and re-download full state.
- Back-office commands (purchases, quick-receives, adjustments, approvals, catalog, users) go through the same server command handlers; Filament never edits posted records directly.

### Printing and scanning

- The shell prints receipts silently in ESC/POS (Urdu rendered as an image) and opens the cash drawer.
- Certified bundle: Windows 10 or later PC, 80mm thermal printer, DataMatrix-capable scanner, UPS for PC and router.
- The scanner parser handles GS1 DataMatrix and 1D codes, keeps the raw scan, and copes with missing separators.

## Offline and sync (SYN)

- **SYN-1 Offline scope:** offline, a counter can make cash, non-cash (recorded reference) and udhaar sales (within the cached credit limit); sell OTC, prescription and controlled medicines with their capture level (RX-1, SAF-4); sell provisional items (CAT-3); take returns and exchanges (RET-1); record pay-outs; and close cash. Online only: receiving stock, voids of synced bills, adjustments, approvals and catalog changes.
- **SYN-2 Durable local save:** every bill is saved to the shell's SQLite database (full sync to disk) before the receipt prints, and appended to a journal on a second drive or USB stick at the same moment. Each journal entry is encrypted to a tenant public key, so the counter can write the journal but not read it, and a lost stick exposes no patient data. A missing or failing journal drive shows a banner and alerts the owner but never blocks a sale. The local database key is kept in Windows secure storage and also wrapped with a tenant recovery key held on the server.
- **SYN-3 Receipt numbers:** each counter's identity includes an install epoch issued by the server at every install or restore, and receipts print as branch-device-epoch-sequence (e.g. `B2-W3-E2-000453`). A restored or cloned disk therefore never reuses a number. If a duplicate still arrives, it posts with a flag and is never rejected.
- **SYN-4 No selling cap; licence lease:** local storage has no hard limit, so the counter keeps selling through long outages and shutdowns. The licence is a server-signed lease measured from the last server time plus the monotonic counter (so a wrong PC clock cannot end it), ending at the earlier of 14 days or the paid-through date plus grace, and renewed at every sync. It lapses only at the next shift close, after which the counter is read-only for new sales until it syncs. A phone hotspot is the standard way to sync during long outages.
- **SYN-5 Retention and restore:** the shell keeps every document until the server's inbox has acknowledged it, and keeps acknowledged documents for 14 days. If the server epoch changes, it re-sends everything it holds and re-downloads full state; duplicates are ignored (TXN-2).
- **SYN-6 Cash closing:** a shift closes with its sales, pay-outs and refunds; the shell knows all its own bills, so its closing is final even before they sync.
- **SYN-7 Device identity:** each shell signs every document with a device key held in Windows secure storage. This identifies the device but does not protect against someone using the cashier's Windows session, so the server also detects forks in a device's sequence. The POS locks after inactivity and unlocks with the cashier's PIN.
- **SYN-8 Dates and clocks:** each bill takes the business date of its shift. If the PC clock looks wrong at shift open (earlier than the last server time, or far from it), the cashier confirms today's date, which also fixes the printed receipts. Bills are ordered by device sequence, never by timestamp. A wrong clock never blocks selling.
- **SYN-9 Safe updates:** shell updates are signed and released in rings: the founder's machine, then one pilot store, then the rest. Before a local migration the shell copies the SQLite file, keeps the previous version for rollback, and never updates during trading hours. An update never deletes unsynced data. Code signing for a sole proprietorship is arranged before the first pilot.

## Hosting and recovery (REC)

- **REC-1 Servers:** one app server (Laravel, Redis, Horizon) and one database server, in the region with the best measured latency from Gujranwala.
- **REC-2 Backups:** pgBackRest pushes WAL asynchronously to object storage in a second location, with `archive_timeout = 60` seconds so a quiet database still ships a segment every minute; plus a nightly encrypted dump to a second provider; prescription files are copied off-site. No synchronous replication.
- **REC-3 What a server loss costs:** up to about two minutes of server-only data. Counters keep selling, keep every bill until it is acknowledged and re-send after the restore, so sales are not lost; the loss can only affect back-office entries. The restore report states the lost time window so the owner can re-enter back-office work from that window.
- **REC-4 Restore drill and targets:** a full timed restore passes before any pharmacy depends on the product, then monthly. Target, signed by the business owner: restore within 4 hours; counters keep selling throughout.
- **REC-5 Monitoring:** alerts for database health, WAL archive age, backup failures, queue and inbox backlog, review-queue growth, disk, failed jobs and counters unsynced for more than 24 hours; a difference in product quantity or khata balances found by the nightly reconciliation (batch estimates are left out); and a counter whose licence lease ends within 3 days, which the store sees too (Q-191). An uptime check runs outside the hosting provider and alerts through a channel that does not depend on the app server.
- **REC-6 Later:** a warm standby with scripted, fenced failover is added after ten paying stores.

## Legal, tax and compliance

| Item | Status | Action |
|---|---|---|
| Business registration | Sole proprietorship on founder's NTN | Single Member Company (SECP) at about ten paying stores |
| FBR income tax | Personal slab rates; 0.25% export rate only with PSEB registration | Annual return; keep records |
| PRA sales tax on services | Not registered | Register before the first paid invoice |
| PRA rate | 0%, 5% or 16% depending on classification | Written advice from a PRA-registered adviser |
| Trademark | Not filed | File "PharmicaPro" with IPO Pakistan (classes 9 and 42) after a clearance search; it is close to the existing PharmaPro |
| Code signing | Not arranged | Obtain a code-signing route for a sole proprietorship before the first pilot |

**Store-side rules the product supports:**

- **Punjab Drugs Rules 2007:** purchase and sale records kept at least 3 years; licence restrictions (such as drugs a Form 10 store may not stock) are enforced at receipt and sale once the pharmacist and lawyer confirm the mapping.
- **Schedule B/D register:** SAF-4; the paper register stays the legal record until the authority confirms an electronic one.
- **Narcotics:** separate legislation with its own records; sold as ordinary lines with a reminder to write the statutory register; no electronic register for them in R1.
- **DRAP MRP and 2D barcodes:** SAF-2; batch and expiry captured from DataMatrix scans. S.R.O. 963(I)/2026 makes 2D barcodes mandatory for products made or imported from 9 Oct 2026; no retailer reporting duty is confirmed, so no compliance claim is made.
- **Draft Punjab Drugs and Therapeutic Goods Rules 2026:** still a draft; held as an unverified rule version (RX-2).
- **Store tax:** the default "unregistered retailer" profile prints no tax the store may not charge (ACC-3); the adviser confirms.
- **Health data:** minimum patient data, restricted and logged access, encryption, and a check on whether hosting outside Pakistan is allowed.

**Legal advice in discovery (before any pilot):** who can demand the records the product holds about a store (controlled entries, licence-restriction warnings, audit logs) and Netrex's position as their holder; offline controlled and prescription sales; MRP rounding; the schedule and licence-restriction mapping; the store tax default; hosting health data abroad. These are from general knowledge of Pakistani rules and must be confirmed by advisers.

## Discovery (before the first pilot)

Visit 15–20 stores and spend one evening behind a counter. Record for each store:

1. Licence type (Form 9 or 10), counters, staff, opening hours, single or multiple branches.
2. QP: whether the named QP works there or only lends the licence, and how many hours a day one is present.
3. Internet and power: outages per week, their usual length, and any multi-day shutdowns.
4. Basket mix: share of sales that are OTC, prescription and controlled; share of loose sales; how returns and exchanges happen.
5. Current system (paper, software) and what they would pay; one-time versus monthly preference.
6. Purchase routine: when invoices are keyed versus when stock is shelved; deliveries during outages; distributors' invoice formats.
7. Counter PC: Windows version (Tauri needs Windows 10 or later), RAM, printer, scanner.
8. Sales tax registration status.
9. Peak load: bills per hour at the busiest time (sets the capacity test, ENG-4).

**Also during discovery:** legal advice (above); a contracted pharmacist (scope, availability, cost); an accountant for weighted average cost and tax profiles; DRAP data format; PRA registration; PharmicaPro trademark search and domain.

## Build plan and gates

One developer (the founder) builds R1 with Claude Code; a contracted pharmacist handles concept verification. R1 is planned at about 6–9 months, with pilot stores running alongside their existing system from around month 4.

**First pilot scope:** sales, purchases, khata and cash closing only; the rest of R1 follows once that runs cleanly.

**Order of work:**

1. Tenancy, row-level security and transaction middleware; stock ledger; signed inbox and stage-2 posting.
2. Desktop shell with local SQLite, journal file, sale screen, printing, offline sync and safe updates.
3. Purchases, quick-receive, khata, cash closing, returns and exchanges, pay-outs.
4. Catalog and concept linking; prescriptions and controlled register.
5. Sub-ledger reports, onboarding, backups, restore drill.

**Gates:**

- **Before the first paid invoice:** tax requirements confirmed by an adviser.
- **Before any pilot:** discovery done; legal advice (above); accountant sign-off on costing and tax profiles (ENG-2); code signing arranged.
- **Before a store relies on the product alone:** all rules for the modules it uses pass their tests; a timed restore has passed; the counter-speed target is met (ENG-3).
- **Before adding the deferred items:** ten paying stores.

### Engineering process (ENG)

- **ENG-1 Rules registry:** the rules live in the repository with their tests; CI fails if a rule has no test. This doc is regenerated from the registry once the repository exists.
- **ENG-2 Accountant sign-off:** worked examples for weighted average cost (including zero and negative stock), quick-receive true-ups, purchase returns, the two tax profiles, progressive onboarding and the sub-ledger reports; disputed treatments go on an unresolved list. The R3 posting map is signed off before R3.
- **ENG-3 Counter speed:** a five-item sale from first scan to printed receipt in under 20 seconds at p95 over 200 timed runs, online and offline, on the minimum supported PC.
- **ENG-4 Capacity:** a load test at twice the peak measured in discovery, with pass/fail limits written down first.
- **ENG-5 Migrations:** server migrations are versioned and checksummed, forward-repair only, with a restore test before any schema change in production; shell migrations follow SYN-9.

## Risks

| # | Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|---|
| 1 | Long outages push sales off the system | Medium | High | No selling cap, 14-day lease, hotspot sync (SYN-4) |
| 2 | Counter PCs run Windows 7, which Tauri cannot support | Medium | High | Measured in discovery; certified Windows 10+ bundle or refurbished PC option |
| 3 | A bad shell update breaks every store at once | Low | Very high | Update rings, SQLite copy, rollback, no updates in trading hours (SYN-9) |
| 4 | Server or database lost | Low | High | Counters keep selling and re-send; asynchronous WAL archive; restore drills (REC) |
| 5 | Product records are used against a store | Medium | High | No QP tracking in R1; licence warnings owner-only; legal advice on data custody first (D5) |
| 6 | Classification data missing or wrong | High | Medium | Concept-level verification; unlinked and provisional items sell with flags (CAT) |
| 7 | Opening stock too slow | High | High | Progressive onboarding and quick-receive (STK-6, STK-7) |
| 8 | Costs wrong at zero or negative stock | Medium | Medium | Defined weighted-average rules and variance accounts; accountant sign-off (STK-3, ENG-2) |
| 9 | Data leak between tenants | Low | Very high | Row-level security, transaction middleware, cross-tenant tests (TEN, PRM-5) |
| 10 | Founder is a single point of failure | High | High | Runbooks; second person with sealed credentials and restore steps |
| 11 | Pilot price too low | High | Medium | Per-tenant pricing; non-pilot prices include pharmacist and support |

## Requirement-to-test traceability

Types: U unit, I integration (real database role), C concurrency, H hardware/manual, R restore drill, G recorded sign-off.

| Rule | Test | Type |
|---|---|---|
| STK-1 | Balances equal the sum of movements; nightly recompute catches injected drift; used conversions immutable | I |
| STK-2 | Scan confirms batch; scanning a box and choosing a unit sets the open pack; loose sale takes the open-pack batch; mixed MRPs charge the lowest or force a pick; batch presumed gone by the sales rule; controlled sale needs a batch | I |
| STK-3 | Average updates with bonus and discounts; receipt into counted zero or negative stock resets the average and posts variance; COGS uses the average at posting; posting facts stored and immutable | U, I |
| STK-4 / STK-5 | Only saleable stock sells online; overrides and sell-through flagged; offline sales always post | I |
| STK-6 | Quick-receive true-up splits by the lesser of quick-received and on-hand quantity; duplicate invoice rejected; licence restriction warns the owner only | I |
| STK-7 | Activation needs a trade price; uncounted product posts no variance and is left out of stock value; first count sets opening stock as counted + sold − received | I |
| STK-9 / STK-10 | Overlapping multi-line documents never deadlock; a bill posted after a count adjusts the count variance, not the balance; stale-device warning on counts | C, I |
| RET-1–RET-4 | Offline return links any counter's receipt within 90 days; stock re-enters at original line cost; offline refund cap; double refund flagged; offline PIN approval listed for the owner; purchase-return variance; expiry credit posts as purchase return | I |
| ACC-1–ACC-5 | Sub-ledgers update with the document; reconciliation finds injected mismatch; unregistered profile prints no tax; split tenders, pay-outs and rounding recorded; late documents marked | I |
| PRM-1–PRM-6 | Role matrix; no self-approval except sole-operator mode with exception report; controlled entries record dispensed by with no QP flag; cashier creates but cannot browse patient data; support access logged; lease never runs past paid-through plus grace | I |
| SAF-1 / SAF-2 | Confirmed expired or recalled batch blocked; expiry uses the later of PC clock and last server time; line price computed from pack MRP and rounded once; Rs 1 tolerance flagged | U, I |
| SAF-4 | Offline controlled entry gets its number at posting; late entries marked; printed balances unchanged; after a restore numbers are reassigned and marked reissued; missing stock posts a discrepancy entry; balance equals stock | I |
| SAF-5 | Patient data only visible to the QP, manager and owner; access logged; none in logs | I |
| CAT-1–CAT-3 | Batch MRP authoritative; classification only through a verified link; store edits cannot change regulatory fields; a known scan cannot be sold as provisional; name-only provisional items capped and listed | I |
| RX-1 | Each capture level enforced at the counter, online and offline | I |
| RX-4 / RX-5 | Offline prescriber and patient travel inside their first document; recall drives the pull list | I |
| AUD-1 | App role cannot change audit rows; refusals logged despite rollback; windowed chain detects an altered row; digest appears in the daily email | I |
| TEN-1–TEN-4 | Raw SQL as the app role sees one tenant; job context never leaks; request IDs ignored; wrong subdomain refused | I |
| TXN-1–TXN-5 | Signed document acknowledged at the inbox; fuzz test: every decodable signed sale posts; bad signature rejected; dependents of a reviewed document held; device documents post in sequence; sweeper re-queues unposted rows; duplicates return original; old schemas decode | I, C |
| SYN-1–SYN-9 | Offline scope enforced; power cut or disk loss loses nothing; journal unreadable on the device and its failure never blocks; restored disk gets a new epoch; lease measured from server time lapses only at shift close; state response re-applies documents above the posted-through mark; clock confirmation at shift open; update rollback works | I, H |
| REC-1–REC-5 | Timed restore within 4 hours; forced WAL segment every 60 seconds; restore report states the lost window; alerts fire | R, I |
| ENG-2 / ENG-3 / ENG-4 | Accountant sign-off recorded; 200-run speed test; capacity test passes | G, H |

## How to request reviews

Whole-document reviews tend to reopen settled decisions, but per-rule reviews miss problems that sit between decisions. So: **one cross-decision review per release**, given the decision log as fixed context, asking "Where do these decisions conflict with each other or with the rules, and what new fact would change a decision?". A finding that reverses a decision needs a new fact to be accepted. Between releases, ask about one decision at a time.

## Glossary of local terms

| Term | Meaning |
|---|---|
| Medical store | Retail drug shop, Form 10 licence |
| Pharmacy | Form 9 licence, qualified (Category-A) pharmacist |
| Distributor | Licensed wholesaler supplying the store, usually on credit |
| TP (trade price) | Price the store pays the distributor |
| MRP | Maximum retail price printed on the pack |
| Scheme / bonus | Free quantity from the distributor, e.g. 10+1 |
| Expiry claim | Returning expired stock to the distributor for credit |
| Wapsi | Return |
| Udhaar / khata | Credit sale / credit ledger |
| Roznamcha | Daily cash book |
| Parchi / nuskha | Receipt or prescription / prescription |
| Patta, dabba, khula | Strip, box, loose sale |
| Salt / formula | Active ingredient |
| QP | Qualified person named on the licence |
| DI | Drug inspector |
| Schedule B / D | Drugs needing a prescription and a sale register |
| DRAP / CDSL | Drug Regulatory Authority of Pakistan / Punjab drug sale licensing portal |
| FBR / PRAL / PRA | Federal tax board / its integrator / Punjab Revenue Authority |
| Load shedding | Scheduled power cuts |

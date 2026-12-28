# Open questions

Add an entry when a rule is ambiguous or seems wrong. Do not resolve it in code.

Format: `## Q-001 <rule ID>: <short title>` then the question, options seen, and status (open / answered with date and answer).

## Q-001 SYN-7: Device signature algorithm and key registration
Question: Which signature algorithm and key encoding does the device use, and how does a device register its public key?
Options seen: Ed25519; ECDSA P-256.
Status: answered 2026-12-10. Ed25519. The public key is 32 raw bytes, base64url in JSON. `POST /devices/register` is added to sync-api.yaml now; the device receives `device_id`, `device_code`, `install_epoch` and a per-device token. Every reinstall or restore registers again and gets a new epoch (SYN-3, SYN-7). How registration is authorised: see Q-019.

## Q-002 TXN-1, TXN-2: What the signature and hash cover
Question: Does "raw signed bytes" mean the document bytes with a detached signature, and does the SHA-256 hash cover the signature?
Options seen: detached signature, hash over document only; signature embedded in hashed bytes.
Status: answered 2026-12-10. The signature is detached and covers exactly the document bytes. The SHA-256 hash covers the document bytes only, not the signature.

## Q-003 TXN-1, TXN-2: Stage-1 key fields for undecodable bytes
Question: Undecodable bytes still need `doc_id` and sequence for the inbox key. Should these travel in clear text next to the bytes, and what happens if they differ from the signed copy?
Options seen: clear-text copy; parse at stage 1 only.
Status: answered 2026-12-10. Send `doc_id`, `doc_type`, `schema_version`, `install_epoch` and `device_sequence` in clear text next to the bytes. If they differ from the decoded copy, the document goes to review with reason `ENVELOPE_MISMATCH` (added to the review reasons in flags.md).

## Q-004 SYN-3, TXN-1: Device sequence scope
Question: Does the device sequence restart per install epoch, and is posting order and `posted_through` keyed by (device, epoch)?
Options seen: restart per epoch; continuous across epochs.
Status: answered 2026-12-10. The sequence restarts at 1 for each install epoch. Posting order and `posted_through` are keyed by (device_id, install_epoch).

## Q-005 TXN-4: Schema version format
Question: What format does `schema_version` take?
Options seen: integer per document type; global semver.
Status: answered 2026-12-10. An integer per document type, starting at 1.

## Q-006 TXN-3, STK-3: Cost on sale lines
Question: TXN-3 says sale lines keep cost, but STK-3 sets COGS at posting, which the device cannot know. Is cost a posting fact only?
Options seen: device sends cost; server stores cost as posting fact.
Status: answered 2026-12-10. The device sends no cost. Cost is stored as a COGS posting fact linked to the sale line at posting, and that satisfies TXN-3's "lines keep cost".

## Q-007 STK-5, PRM-2, SYN-1: Approvals inside a sale
Question: How do approvals (stock override, discount above limit) appear in a sale, given SYN-1 makes approvals online only?
Options seen: approval reference on the line; approver user ID; none.
Status: answered 2026-12-10. A nullable `approval_ref` (the ID of a server-side approval) on the line, used only for online overrides and discounts above the limit. Offline, the device refuses discounts above the limit, and negative stock simply posts with a flag (STK-5).

## Q-008 ACC-1, TXN-1: New customer created offline
Question: Can a sale carry a customer created offline inline, as RX-4 allows for patients?
Options seen: inline customer; customer must exist on the server.
Status: answered 2026-12-10. Yes. A new customer travels inline (client UUID, name, phone). A customer created offline gets a credit limit of 0 until approved, so udhaar for them is refused offline.

## Q-009 STK-5, SAF-1: Offline capture marker
Question: How does the server tell an offline-captured sale from an online one?
Options seen: device-set flag; inferred from timing.
Status: answered 2026-12-10. Add `captured_offline` (boolean, set by the device) to the envelope.

## Q-010 D3, TXN-2: Acknowledgement content and signing
Question: What does the acknowledgement contain, which key signs it, and is the "original result" the stage-1 ack or the posting outcome?
Options seen: server-signed ack; unsigned ack over TLS.
Status: answered 2026-12-10. The acknowledgement is the stage-1 result: `doc_id`, `sha256`, `inbox_id`, `received_at`, `server_epoch`. It is not signed, because TLS is enough now that register numbers are re-issued after a restore. The "original result" for a duplicate is this same acknowledgement. The D3 "Why" column in docs/decisions.md was corrected accordingly (approved by the founder).

## Q-011 TXN-1: Where posting status lives
Question: The inbox is append-only. Should posting, review and held status live on the inbox row or in a separate table?
Options seen: mutable status column on inbox; separate table.
Status: answered 2026-12-10. A separate table, `document_postings`, keyed by `inbox_id`, with status (pending, posted, posted_flagged, review, held), review reason, attempts and posted_at. The inbox stays insert-only.

## Q-012 TXN-2, AUD-1: Where hash conflicts are logged
Question: Where are hash conflicts logged before the audit slice exists?
Options seen: audit log; dedicated table.
Status: answered 2026-12-10. A `sync_conflicts` table (tenancy, device_id, doc_id, existing sha256, new sha256, new raw bytes, received_at), separate from the audit log.

## Q-013 STK-1, STK-2, STK-4: stock_balances grain
Question: Is `stock_balances` one row per product × state, or product × batch × state?
Options seen: product × state; product × batch × state.
Status: answered 2026-12-10. One row per (tenant, branch, product, stock_state). Batch lives only on movements.

## Q-014 STK-3, STK-7, STK-10, ACC-4: Posting-fact categories
Question: Are count variance, opening balance and cash rounding posting-fact categories?
Options seen: yes; no.
Status: answered 2026-12-10. Yes. The full category list is COGS, COGS_REVERSAL (returns at original line cost), COST_VARIANCE, QUICK_RECEIVE_TRUE_UP, PURCHASE_RETURN_VARIANCE, COUNT_VARIANCE, OPENING_BALANCE and CASH_ROUNDING.

## Q-015 architecture, SYN-4: /sync/state item schemas and lease
Question: What item schemas do `/sync/state` changes use, and does the lease belong in this contract now?
Options seen: define now; defer.
Status: answered 2026-12-10. Define minimal item schemas now for products, packs, prices, stock snapshot, credit limits and deletions. The lease comes in slice 7, so leave it out. (Prices: see Q-020.)

## Q-016 none: Raw scan on the line
Question: The raw scan is in architecture.md but has no rule ID. Include it?
Options seen: include; leave out.
Status: answered 2026-12-10. Include an optional `scan_raw` string on the line, with rule STK-2 (batch confirmation from DataMatrix scans).

## Q-017 TXN-1: doc_type values
Question: Should the envelope's `doc_type` list name all architecture document types now, or only `sale`?
Options seen: all types; sale only.
Status: answered 2026-12-10. Only `sale` for now. Each later slice adds its own type.

## Q-018 TXN-1, STK-3: Storage for flags and posting facts
Question: Where are flags and posting facts stored? These tables were not in this slice.
Options seen: add now; add in a later slice.
Status: answered 2026-12-10. Add a `document_flags` table (doc, optional line, code, details) and a `posting_facts` table (doc, line, product, category, amount_paisa) to core-tables.md now, because slice 3 posts sales.

## Q-019 TEN-3, SYN-7: Device registration vs branch from request data
Question: Device registration as first described sends `branch` in the request, but TEN-3 says branch never comes from request data. How is the branch determined, and how is the register call authorised without a login endpoint in this contract?
Options seen: branch from the manager's assignment; request value checked against the manager's tenant; one-time enrolment code.
Status: answered 2026-12-10. Devices enrol with a one-time code, not a manager's login on the shell. A manager or owner creates an enrolment code in the back office (Filament). The code is 8 characters, single use, expires in 15 minutes, and is bound server-side to that tenant and branch. `POST /devices/register` takes `{enrolment_code, public_key}` and nothing else. Tenant and branch come from the code, never from the request (TEN-3). An `enrolment_codes` table (tenancy columns, code hash, branch_id, created_by_user_id, expires_at, used_at; rules SYN-3, SYN-7, TEN-3) is added to core-tables.md.

## Q-020 Q-015, CAT-1: What a prices item is
Question: CAT-1 makes the batch's printed MRP authoritative, and the pack already carries the reference MRP. What does a `/sync/state` prices item contain?
Options seen: batch MRPs; branch selling prices.
Status: answered 2026-12-10. Replace prices with two items. `pack_prices`: {pack_id, selling_price_paisa}, the branch's normal selling price per pack, at most the MRP (STK-8, SAF-2); without one, the device sells at MRP. `batches`: {batch_id, product_id, number, expiry, printed_mrp_paisa, presumed_gone, recalled}, which the device needs for batch pick, the lowest-MRP rule, and expiry and recall warnings (STK-2, SAF-1, SAF-2, CAT-1).

## Q-021 SYN-1, ACC-1, ACC-4: How an udhaar amount appears in a sale
Question: SYN-1 allows udhaar (credit) sales offline within the cached credit limit, and ACC-1 posts them to the khata. ACC-4 lists the tenders as cash, card, JazzCash, Easypaisa, Raast or a split, which does not include udhaar. How does a sale carry the amount put on credit, including a part-credit, part-cash bill?
Options seen: an `udhaar` tender method (needs `customer`); a separate `udhaar_paisa` field on the sale (needs `customer`); credit is whatever the tenders leave unpaid.
Status: answered 2026-12-10. Add tender method `udhaar`. It requires `customer` in the header, and a bill can split (for example cash plus udhaar). It posts to the khata (ACC-1). Credit is never inferred from unpaid amounts. Offline, the device refuses udhaar beyond the cached limit. If an udhaar sale arrives over the limit anyway, it still posts, with flag `CREDIT_LIMIT_EXCEEDED` (SYN-1).

## Q-022 RX-1, RX-4: Photographed prescription references
Question: RX-1 allows the prescription reference to be "typed or photographed", and RX-4 says a photo is an attachment. Neither the sale schema nor sync-api.yaml has a way to send an attachment. How does a photo travel from the counter (an attachment ID on the line plus an upload endpoint, or not in R1 slice 1)?
Options seen: optional `photo_attachment_id` on `prescription_ref` plus a later upload endpoint; typed only for now.
Status: answered 2026-12-10. Typed references only for now. Photographed prescriptions come with the prescriptions slice as `schema_version` 2 of the sale, plus an upload endpoint. sale.schema.json keeps a note. Changed 2026-12-22 by Q-236: photos are added to the record on the web; no new sale version or endpoint.

## Q-023 SYN-3, SYN-7: Re-registering an existing device
Question: Registration takes only `{enrolment_code, public_key}`. When a counter reinstalls or restores, SYN-3 expects the same device code to get a new epoch (`W3` going from `E1` to `E2`). How does the server know the request is for the existing device `W3` and not a new device?
Options seen: the manager picks the device to re-enrol when creating the code (the code is bound to a device as well as a branch); the shell sends its old device_id (request data, so it must be checked); every registration is a new device with epoch 1.
Status: answered 2026-12-10. When creating an enrolment code, the manager can optionally pick an existing device to re-enrol, and the code is bound to that device server-side. A bound code gives the same device code a new install epoch and revokes the old epoch's token. An unbound code creates a new device with epoch 1. `enrolment_codes` gets a nullable `device_id`.

## Q-024 TEN-2, TEN-3, SYN-7: Finding an enrolment code before any tenant context exists
Question: `POST /devices/register` has no token, so no `app.tenant_id` is set, and TEN-2 says missing context fails closed under row-level security. How does the server look up the enrolment code?
Options seen: a narrow `SECURITY DEFINER` function that looks up by code hash and returns only tenant and branch; a separate non-tenant lookup table of code hashes; a tenant part inside the code.
Status: answered 2026-12-10. A narrow `SECURITY DEFINER` function, `find_enrolment(code_hash)`, returns only the tenant ID and enrolment code ID of an unexpired, unused code. The server then sets `app.tenant_id` and continues normally. The code hash is SHA-256 of the code plus a server-side pepper. `POST /devices/register` is rate-limited per IP and per code, because 8 characters can be brute-forced.

## Q-025 TXN-5, STK-1, STK-3: Document references and catalog tables
Question: `stock_movements`, `document_flags` and `posting_facts` point at the source document. For device documents that is `inbox_id`, because `doc_id` is only unique per tenant and device (TXN-2). Back-office documents (purchases, adjustments, counts) do not pass through the inbox. What should they reference? Also, which contract defines the catalog tables (products, packs, batches, customers) that `product_id`, `batch_id` and `customer_id` point to, which slice 3 needs for posting?
Options seen: one `documents` table for all document types referenced by every ledger row; `inbox_id` now plus a separate column per source later; a catalog contract added before slice 3.
Status: answered 2026-12-10. One `documents` table for every document type: tenancy columns, `id`, `doc_type`, `source` (`device` or `back_office`), nullable `inbox_id`, nullable `created_by_user_id`, `occurred_at`, `business_date`, `posted_at`. Stage 2 creates a documents row for each device document. `stock_movements`, `document_flags` and `posting_facts` reference `document_id` instead of `inbox_id`. Catalog tables go into core-tables.md now, minimal: global and read-only to the app role `concepts`, `products`, `packs`; tenant-owned `tenant_products` (activation, trade price), `batches`, `customers`; one global suspense product and one suspense customer per tenant.

## Q-026 TEN-3, Q-024: Uniqueness of live enrolment codes across tenants
Question: `find_enrolment(code_hash)` searches all tenants and must match at most one row. TEN-3 says `tenant_id` comes first in every unique constraint, so a plain unique index on `code_hash` breaks that rule, and without one, two tenants could hold live codes with the same hash. How is a live code kept unique?
Options seen: a global unique index on `code_hash` as a stated exception to TEN-3; the server regenerates a code until `find_enrolment` returns nothing for it before saving (racy without a lock); `find_enrolment` treats more than one match as no match.
Status: answered 2026-12-10. A global unique index on `enrolment_codes.code_hash` across all rows, not only live ones. Recorded in TEN-3's rule file and in core-tables.md as the single stated exception: the enrolment code is the lookup key used before the tenant is known. If code creation hits a unique violation, the server generates a new code and retries, up to 5 times. `find_enrolment` relies on matching at most one row.

## Q-027 CAT-2, RX-2: Classification per rule version
Question: CAT-2 and RX-2 hold a concept's classification per rule version (Punjab Drugs Rules 2007, and the 2026 draft as an unverified version). The minimal `concepts` table has a single `capture_level` and `controlled`. Is one current classification enough for slice 3, or should classifications live in a per-rule-version table now?
Options seen: single columns for the rule version in force, with history added by the catalog slice; a `concept_classifications` table keyed by (concept, rule version) now.
Status: answered 2026-12-10. Classification goes in a per-rule-version table now. Both tables are global, not tenant-owned, and read-only to the app role. `rule_versions`: id, code (e.g. `PB_DR_2007`, `PB_DRAFT_2026`), name, verified boolean, in_force_from (nullable date); exactly one row is in force at a time. `concept_classifications`: concept_id, rule_version_id, capture_level, controlled, verified_by, verified_at; primary key (concept_id, rule_version_id). `capture_level` and `controlled` are removed from `concepts`. Posting reads the classification for the rule version in force. `CAPTURE_INCOMPLETE` stores that rule version's code in its flag details.

## Q-028 TEN-4, TEN-2: Tenant slug and finding the tenant from the subdomain
Question: TEN-4 gives each tenant `{slug}.<product domain>`, but `tenants` in core-tables.md has only `id`. Back-office login has to find the tenant from the host before any `app.tenant_id` exists. Where does the slug live, and how is it looked up under row-level security?
Options seen: add `tenants.slug` (text, globally unique, lowercase DNS label) plus a narrow `SECURITY DEFINER` function `find_tenant_by_slug(slug)` that returns only the tenant ID, like `find_enrolment` (Q-024); a separate global lookup table.
Status: answered 2026-12-11. Accepted. `tenants.slug` is globally unique, lowercase, with `CHECK (slug ~ '^[a-z0-9-]{3,30}$')`. `find_tenant_by_slug(slug)` is `SECURITY DEFINER`, has a fixed `search_path`, and returns only the tenant ID.

## Q-029 TEN-2, TEN-3, PRM-1: Users table and the role set in the transaction
Question: core-tables.md leaves users to slice 2. What columns does `users` have, and what does TEN-2's "user's role" contain? PRM-1 lists super admin and support, who belong to no tenant. And what role is set for a device request, which has no user?
Options seen: `users` as a tenant-owned table (tenancy columns, `id`, `email`, `password_hash`, `role` with `CHECK IN ('owner','manager','qp','cashier')`, unique `(tenant_id, email)`), with super admin and support left to the PRM slice; `app.user_role` set to the user's role, and to `device` for device requests.
Status: answered 2026-12-11. Accepted with one change. Each user carries the full tenancy columns; `branch_id` is the user's home branch. Owners see every branch in their tenant; per-branch access lists for other roles come with the PRM slice. Roles: owner, manager, qp, cashier. Super admin and support wait for PRM-4. `app.user_role` is the user's role, or `device` for device requests.

## Q-030 TEN-3, SYN-7: Device token storage
Question: core-tables.md says device token storage is defined in slice 2. Sanctum's `personal_access_tokens` table has no tenancy columns and a global unique token, which breaks TEN-3. A token also has to be found before the tenant is known, like an enrolment code. How are device tokens stored and looked up? And does slice 2 build device-token authentication at all, or only user context, leaving devices to the slice that adds `/devices/register`?
Options seen: (a) tenant-owned `device_tokens` (tenancy columns, `id`, `device_id`, `install_epoch`, `token_hash` bytea(32), `revoked_at`) with a global unique `token_hash` (a second exception to TEN-3) and a `SECURITY DEFINER` `find_device_token(token_hash)`; (b) the same table, but the token carries the tenant ID as a prefix, so the unique key stays `(tenant_id, token_hash)` and no exception is needed; (c) leave device tokens to a later slice.
Status: answered 2026-12-11. Option (b), no Sanctum. Token format `{tenant_id}.{random 32 bytes, base64url}`. Store only its SHA-256 in `device_tokens` (tenancy columns, `id`, `device_id`, `install_epoch`, `token_hash`, `created_at`, nullable `revoked_at`), unique `(tenant_id, token_hash)`. The middleware parses the prefix, sets `app.tenant_id`, then looks up the hash under row-level security. Malformed tokens, unknown hashes and revoked tokens all get the same 401. Slice 2 builds device-token context (with `devices`, `device_epochs`, `device_tokens`) for the TEN-3 device tests; `enrolment_codes`, `find_enrolment` and `/devices/register` are out of slice 2.

## Q-031 ENG-1: What the rule-ID test check covers before all rules are built
Question: ENG-1 says CI fails if a rule has no test. Read literally, CI stays red until every rule in docs/rules is built, and some rules (ENG-2, ENG-3, ENG-4, REC-1) are proven by sign-off, hardware runs or restore drills, not automated tests. What does the check cover? And "this doc is regenerated from the registry": does slice 2 generate docs/traceability.md?
Options seen: check only the rules of slices built so far (read from docs/slices.md up to the current slice); a registry file that lists rule IDs with their status (`required`, `manual`, `not_yet`); check every rule and accept a red CI. Leave traceability.md generation for later, or generate it now.
Status: answered 2026-12-11. Accepted: `docs/rules/registry.yml` lists every rule ID with status `required`, `manual` or `not_yet`. CI fails if a `required` rule has no test. Each slice flips its in-scope rules to `required` as part of that slice, and the reviewer checks that the slice's in-scope rules are marked `required` (added to reviewer.md). traceability.md generation is left for later.

## Q-032 ENG-5, TEN-1: Checksums, restore test and migrating from CI in slice 2
Question: (1) Where are migration checksums stored: a committed manifest file checked in CI, a `checksum` column added to Laravel's `migrations` table and checked at migrate time, or both? (2) "A restore test before any schema change in production" and TEN-1's "migrations run from CI with a separate owner role and short-lived credentials" both describe a production deploy pipeline, which does not exist yet. Does slice 2 build that, or only the CI test job with separate owner and app roles, with the deploy gate added in the restore slice (REC)?
Options seen: manifest plus column; manifest only. Slice 2 builds the CI test job only and the deploy gate comes later; slice 2 also builds the deploy workflow.
Status: answered 2026-12-11. Both: a committed checksum manifest checked in CI, and a `checksum` column on the `migrations` table checked at migrate time. Slice 2 builds only the CI test job with separate owner and app roles; the production deploy gate (restore test, short-lived owner credentials) waits for the REC slice.

## Q-033 TEN-2, Q-029: app.user_role for a guest on a tenant's login page
Question: Q-029 sets `app.user_role` to the user's role, or `device` for device requests. A request to a tenant's login page runs in that tenant's transaction (TEN-2) before anyone has logged in. What role is set there?
Options seen: an empty string (no role; any future role-based policy fails closed); a named `guest` role.
Status: answered 2026-12-11. The empty string: no role, so any future role-based policy fails closed. No `guest` role is added.

## Q-034 TXN-1: What makes a sale depend on another document (HELD_DEPENDENT)
Question: TXN-1 holds documents that depend on one under review. Sale `schema_version` 1 never refers to another document: inline new customers, prescribers and patients travel again in each document that uses them, and nothing points at another `doc_id`. Undecodable bytes cannot say what they introduced. When is a sale "dependent" in slice 3?
Options seen: no sale depends on another in v1, so nothing is held until a document type that refers to another (returns) exists, and slice 3 only proves a document under review never blocks later ones; every later document of the same device is held behind a review (contradicts D2: one bad document never blocks the rest); a later sale that reuses a `client_uuid` first seen in a document under review is held.
Status: answered 2026-12-11. No sale depends on another in `schema_version` 1, so nothing is held until a document type that refers to another (returns) exists. Slice 3 proves that a document under review never blocks later ones.

## Q-035 TXN-1: Sequence gap timeout and where SEQUENCE_GAP goes
Question: TXN-1 flags a gap "after a timeout" but gives no value or starting point, and a gap has no document of its own to carry the flag.
Options seen: a configurable timeout (proposed 10 minutes) measured from `received_at` of the earliest document waiting behind the gap; the flag goes on the first document posted past the gap, with `details` `{"missing_from": n, "missing_to": m}`. A missing document that arrives later posts on arrival, out of order.
Status: answered 2026-12-11. Accepted as proposed. The 10-minute timeout is a config value.

## Q-036 TXN-1, STK-1, TEN-2: How scheduled jobs find tenants
Question: The sweeper (TXN-1) and the nightly balance recompute (STK-1) run for every tenant, each in its own tenant transaction (TEN-2). The application role sees only the `tenants` row matching `app.tenant_id`, so a scheduler cannot list tenants.
Options seen: a narrow `SECURITY DEFINER` function `list_tenant_ids()` returning only IDs, like `find_tenant_by_slug` (Q-028); running the scheduler as the owner role (breaks TEN-1); a non-RLS copy of tenant IDs.
Status: answered 2026-12-11. A narrow `SECURITY DEFINER` function `list_tenant_ids()`, with a fixed `search_path`, returning only tenant IDs.

## Q-037 STK-1: What "alerts" means for the nightly recompute before alerting exists
Question: STK-1's nightly recompute "alerts on any difference". No alert channel exists yet (alerts come with REC), and no outbox or alert table is in core-tables.md. Does the recompute also correct the balance?
Options seen: report only, never correct; log each difference at error level (tenant, branch, product, state, balance, sum of movements) and exit non-zero; the alert channel is wired in the REC slice. Or add an alerts table now (not in the contract).
Status: answered 2026-12-11. Report only, never correct: each difference is logged at error level (tenant, branch, product, state, balance, sum of movements) and the command exits non-zero. The alert channel is wired in the REC slice.

## Q-038 TXN-1, CAT-3: Stock for a provisional item line
Question: A provisional item has no product, but `stock_movements.product_id` is required. Does a provisional line move stock, and against what?
Options seen: a movement against the global suspense product (flags `PROVISIONAL_ITEM` / `PROVISIONAL_NAME_ONLY` come with the CAT slice); no movement at all.
Status: answered 2026-12-11. A movement against the suspense product, with no flag until the CAT slice. Addition: the posting records the line's `client_uuid` and `scan_code` or `name` against the movement's source line, so the CAT slice can trace suspense units back to the item, without a new column (if it needs a column, ask first). Resolved by Q-040: traced through `source_line_id` and the inbox's raw bytes.

## Q-039 SYN-5, TXN-2: Where server_epoch comes from before SYN-5
Question: Every acknowledgement and response carries `server_epoch`, but no table or setting holds it and SYN-5 is slice 4.
Options seen: a config value from the environment (`SERVER_EPOCH`, default 1), changed by the restore runbook; a table.
Status: answered 2026-12-11. A config value from the environment (`SERVER_EPOCH`, default 1). Revisit in the SYN-5 slice. A forgotten bump after a restore must not silently skip re-sends; consider combining the setting with the PostgreSQL timeline ID.

## Q-040 Q-038, CAT-3, TXN-5: Where the provisional item's details are stored
Question: Q-038's answer asks the posting to record a provisional line's `client_uuid` and `scan_code` or `name` against the movement's source line, without a new column. No contracted column can hold them: `stock_movements` and `document_postings` have no details column, `posting_facts` has none, and `document_flags.details` needs a flag, while Q-038 says no `PROVISIONAL_*` flag until the CAT slice.
Options seen: (a) no new storage: `stock_movements.source_line_id` plus `documents.inbox_id` already lead to the exact line in `inbox.raw_bytes`, which is kept forever and never changes, so the CAT slice decodes the item from there; (b) a nullable `details jsonb` on `stock_movements` (a contract change to core-tables.md); (c) raise `PROVISIONAL_ITEM` / `PROVISIONAL_NAME_ONLY` now with the item in `details` (brings CAT-3 flags into slice 3).
Status: answered 2026-12-11. (a). No new storage: the movement's `source_line_id` and its document's `inbox_id` lead to the exact line in `inbox.raw_bytes`, from which the CAT slice reads `client_uuid` and `scan_code` or `name`.

## Q-041 TXN-1, sync-api.yaml: A transport item with no signature
Question: TXN-1 and envelope.md say a bad or missing signature rejects that one document (`rejected_signature`), and one bad document never blocks the rest. sync-api.yaml marks `signature` as required in DocumentItem with pattern `^[A-Za-z0-9_-]+$`, so an item without a signature (or with an empty one) fails the request body schema, which returns 400 for the whole batch.
Options seen: keep the OpenAPI schema as is (a missing or empty `signature` field is a malformed request, 400; any present signature that does not verify, including a wrong length, is `rejected_signature`); relax the transport schema so a missing or empty signature gives `rejected_signature` for that item only.
Status: answered 2026-12-11, together with Q-044. **Contract amendment** (sync-api.yaml, envelope.md; allowed because no device has shipped): the request schema checks only the batch shape (an array of objects, with a maximum count), and each item is validated on its own. An item that fails gets the new per-item status `rejected_malformed`, and the other items are processed normally. This covers a missing or empty signature. The device treats `rejected_malformed` like `rejected_signature`: it keeps the document and raises a local error. Only a batch whose shape is invalid returns 400. (The maximum count and the `doc_id` echoed for a malformed item: Q-045.) **Rule edit 2026-12-11** (founder's instruction): TXN-1 in docs/rules/txn.md now reads "Rejection exists only for a bad or missing signature, or a transport item that fails item validation (`rejected_malformed`, Q-041/Q-044); either rejects that item only, never the batch."

## Q-042 TXN-1, D2: A decodable sale whose posting fails every time
Question: Stage 2 rolls back a posting that throws, counts the attempt, leaves the document `pending` and stops that device's stream there, so posting order holds and the sweeper retries. A failure that repeats on every attempt (for example Q-043's unstorable values, or a missing suspense customer) therefore blocks every later document from that device for good. TXN-1 says any decodable signed sale posts and D2 says one bad document never blocks the rest, but the review reasons in flags.md cover only undecodable bytes, envelope mismatches and held dependents.
Options seen: (a) after N failed attempts (for example 5), move the document to review with a new review reason (for example `POSTING_FAILED`, added to flags.md and the `document_postings` check) and continue the stream past it; (b) keep retrying forever and alert, accepting the block; (c) skip past it after N attempts but leave it `pending`.
Status: answered 2026-12-11. **Contract amendment** (flags.md, `document_postings.review_reason`): option (a) with 5 attempts. Only failures that are not temporary count. SQLSTATE 40001 (serialisation), 40P01 (deadlock) and connection errors retry without counting. After 5 counted failures the document's status becomes `review` with the new reason `POSTING_FAILED`, the error is logged, and the device's later documents keep posting. A document resolved from review posts out of order. **Rule edit 2026-12-11** (founder's instruction): TXN-1 in docs/rules/txn.md now reads "Only undecodable bytes, and documents whose posting fails 5 times for non-temporary reasons (Q-042), go to review".

## Q-043 TXN-1, STK-1: Values the sale schema accepts but the database cannot store
Question: sale.schema.json gives integers no maximum, so `quantity_base_units` may be anything up to 2^63−1. Two such lines of one product, or one such line plus existing stock, overflow the `bigint` balance (the server now raises an error instead of letting the sum become a float). Likewise the `date` and `date-time` formats accept year 0000, which PostgreSQL does not store, and converting a year-0001 time with a positive offset to UTC (for example `0001-01-01T00:00:00+01:00`) lands in year 0000. These sales are decodable, so TXN-1 says they post, but they cannot be posted.
Options seen: add maxima (and a year range) to the sale schema, which needs a contract change and a new `schema_version` so old documents keep their decoder (TXN-4); treat them as `UNDECODABLE` at posting; send them to review through Q-042's option (a).
Status: answered 2026-12-11. **Contract amendment** (sale.schema.json v1 changed in place, envelope.md; no new `schema_version`, because nothing has shipped): `quantity_base_units` and `pack_units` have a maximum of 1,000,000; every `*_paisa` field has a maximum of 10^12, and `cash_rounding_paisa` also a minimum of −10^12; `lines` has maxItems 500 and `tenders` maxItems 20; dates (`expiry`, and `occurred_at` and `business_date` in envelope.md) must fall in years 2000 to 2100, enforced with a pattern. A sale that breaks a limit is `UNDECODABLE`, as flags.md already says for schema failures. Anything that still fails at posting is caught by Q-042.

## Q-044 TXN-1, sync-api.yaml, core-tables.md: Transport items the inbox cannot store
Question: Two kinds of item match sync-api.yaml's DocumentItem but cannot be stored. First, `schema_version` or `install_epoch` above 2^31−1, because these are `integer` columns in core-tables.md. Second, `bytes` that match `^[A-Za-z0-9_-]+$` but are not valid base64url (length mod 4 = 1). Today either makes the whole batch fail with 400, so one bad item blocks the rest of the batch (D2).
Options seen: keep the 400 for the whole batch (treat these as malformed requests); add a per-item result for them (sync-api.yaml has no status for it); widen the inbox columns to `bigint`.
Status: answered 2026-12-11, with Q-041. **Contract amendment** (sync-api.yaml): `bytes` that are not valid base64url, and a `schema_version` or `install_epoch` above 2147483647 (now a `maximum` on both), give that item `rejected_malformed`; the rest of the batch is processed normally.

## Q-045 Q-041, Q-044: Batch maximum and the doc_id of a malformed item
Question: The answer to Q-041 and Q-044 gives the batch a maximum count but no value. Also, `DocumentResult.doc_id` is a required UUID, so what does the result for a `rejected_malformed` item carry when the item's own `doc_id` is missing or not a UUID? Results are returned in request order.
Options seen: a maximum of 100 documents per batch; echo the item's `doc_id` when it is a valid UUID string, otherwise `null` (DocumentResult.doc_id becomes nullable, only for `rejected_malformed`); or the device matches by position alone.
Status: answered 2026-12-11. **Contract amendment** (sync-api.yaml): a batch holds at most 100 documents. For `rejected_malformed`, the result echoes the item's `doc_id` when it is a valid UUID string, and otherwise `null`; `DocumentResult.doc_id` is nullable only in that case. Results stay in request order.

## Q-046 TXN-1, core-tables.md: Who creates the tenant's suspense customer
Question: core-tables.md says the suspense customer is "created with the tenant", but there is no tenant-creation path yet, so only the test fixture created it. A tenant without one could not post a sale with an unknown customer.
Status: answered 2026-12-11 (the founder's instruction labelled it Q-045; recorded here because Q-045 is the batch-maximum question). **Contract amendment** (core-tables.md `customers`): posting gets or creates the tenant's suspense customer inside the posting transaction, with `INSERT … ON CONFLICT DO NOTHING` on the per-tenant partial unique index and then a select. Its legal entity and branch come from the document being posted. The fixture-only creation is removed. The application role gets `INSERT` on `customers` for this.

## Q-047 SYN-2: Tenant public key for the journal
Question: SYN-2 says each journal entry is "encrypted to a tenant public key". No contract carries a tenant public key to the device, no table holds a tenant key pair, and no encryption scheme is named. Also, slices.md puts "journal drive" in slice 7, but SYN-2 is in slice 4: which slice builds the journal?
Options seen: a `journal_public_key` (for example X25519, sealed-box encryption) on RegisterResponse or in the state payload, with a per-tenant key pair on the server; or build the journal in slice 7 and leave it out of slice 4.
Status: answered 2026-12-11 by the owner, together with Q-048. Design decided now, built in slice 7; the **contract amendments** are written in slice 7. One X25519 recovery key pair per tenant in a `tenant_keys` table; the private key is encrypted with `RECOVERY_KEK` from the environment, not `APP_KEY`. The public key is sent as `recovery_public_key` in RegisterResponse and StateResponse. Journal entries are libsodium sealed boxes to that key. The server uses PHP's sodium extension; on the shell, `crypto_box` (sealed box) is approved for slice 7. In slice 4, SYN-2 covers only the SQLite full-sync save before printing and the database key in Windows secure storage; slices.md lists SYN-2's journal and key backup under slice 7.

## Q-048 SYN-2: Wrapping the local database key with the tenant recovery key
Question: SYN-2 says the local database key is "wrapped with a tenant recovery key held on the server". No endpoint, field, table or column covers how the wrapped key reaches the server, or how the device gets the recovery key.
Options seen: the server sends a tenant recovery public key and the device uploads the wrapped database key (a new endpoint or a field on registration, plus storage per device and epoch); or the device uploads the database key and the server wraps it.
Status: answered 2026-12-11 by the owner, together with Q-047. Design decided now, built in slice 7; the **contract amendments** are written in slice 7. After registering, the device uploads its database key sealed (libsodium sealed box) to the tenant's `recovery_public_key` through `POST /devices/key-backup`. Storage is insert-only, `device_key_backups`, one row per (tenant, device, install_epoch). Not built in slice 4.

## Q-049 SYN-3: How the device learns its branch code
Question: The receipt number is `branch-device-epoch-sequence` (`B2-W3-E2-000453`). `branches.code` holds the branch part, but RegisterResponse returns only `device_id`, `device_code`, `install_epoch` and `device_token`, and the state payload carries no branch field.
Options seen: add `branch_code` to RegisterResponse; or add it to StateResponse.
Status: answered 2026-12-11 by the owner. **Contract amendment** (sync-api.yaml): RegisterResponse carries `branch_code`, the branch part of the receipt number (`branches.code`).

## Q-050 SYN-3, SYN-5: Does slice 4 build /devices/register and /sync/state on the server?
Question: The server has only `POST /sync/documents`. Slice 4 is "sync with the skeleton" with SYN-3 (epoch issued at registration) and SYN-5 (re-download full state after a server epoch change). Q-039 says "SYN-5 is slice 4"; `/devices/register` is also tagged SYN-7 (slice 7), and Q-030 only says it is out of slice 2.
Options seen: slice 4 builds both endpoints as contracted (registration with enrolment codes, rate limits and token revocation; `/sync/state` with the gap-safe cursor and full state); or slice 4 builds only `/devices/register`, with `/sync/state` returning what exists so far; or slice 4 syncs documents only, and registration and state come in a later slice.
Status: answered 2026-12-11 by the owner. Slice 4 builds `/devices/register` and `/sync/state` as contracted. Registration: `enrolment_codes`, `find_enrolment`, the atomic claim, bound and unbound codes, revoking the old epoch's token, and rate limits. State: the gap-safe cursor and full state; lists whose tables do not exist yet (`pack_prices`, `credit_limits`) return empty arrays. An Artisan command `devices:enrolment-code {tenant} {branch} {--device=}` prints a new code; the Filament UI comes later. SYN-7 tests are added only for what slice 4 builds, and SYN-7 stays `not_yet` in the registry until slice 7.

## Q-051 SYN-3, Q-023, Q-050: How a new device's code is chosen
Question: An unbound enrolment code creates a new device with epoch 1, but nothing says how its `devices.code` (the `W3` in `B2-W3-E2-000453`) is chosen: format, numbering or who picks it. `enrolment_codes` has no device-code column and `devices:enrolment-code {tenant} {branch} {--device=}` takes no code.
Options seen: the server numbers devices per branch at registration, `W{n}` with n one more than the branch's highest (under a lock or retry on the unique index); the manager supplies the code when creating the enrolment code (a new `--code=` option and an `enrolment_codes.device_code` column).
Status: answered 2026-12-11 by the owner. **Contract amendment** (core-tables.md `devices`): at registration with an unbound code, the server assigns `devices.code` as `W{n}`, where n is one more than the highest n ever issued in that branch, retired devices included. It is assigned under `SELECT … FOR UPDATE` on the branch row, taken through `lock_branch_for_device_code` (Q-056). Codes are never reused.

## Q-052 SYN-7, Q-019, Q-050: created_by_user_id for codes made by the Artisan command
Question: `enrolment_codes.created_by_user_id` is NOT NULL ("manager or owner who created it"), but `devices:enrolment-code {tenant} {branch} {--device=}` has no user.
Options seen: add a required `--user=` option, checked to be a manager or owner of that tenant; use the tenant's owner; make the column nullable for command-line codes.
Status: answered 2026-12-11 by the owner. `devices:enrolment-code` gets a required `--user=` option. The user must be a manager or owner of that tenant; anything else is refused. `created_by_user_id` stays NOT NULL.

## Q-053 SYN-7, Q-024: Registration rate-limit numbers
Question: `POST /devices/register` is rate-limited per IP address and per code, returning 429, but no attempt counts or windows are written down.
Options seen: for example 10 attempts per IP per minute and 5 attempts per code per 15 minutes (the code's lifetime), using Laravel's rate limiter on Redis.
Status: answered 2026-12-11 by the owner. Laravel's rate limiter on Redis: 10 attempts per IP address per minute, and 5 attempts per code per 15 minutes. Both return 429.

## Q-054 SYN-5, Q-050: How /sync/state finds changes and deletions, and what it covers
Question: The cursor is "a transaction-snapshot watermark" that is gap-safe and "includes deletions", but core-tables.md has no change-tracking columns and no tombstone table. Also: (a) does `products` (and `packs`) carry all global products, or only the tenant's `tenant_products`; (b) is `stock_snapshot` the device's own branch only (`stock_balances` rows for that branch, one per product and stock state)?
Options seen: (1) changes found with PostgreSQL's `xmin` and `pg_current_snapshot()`: the cursor holds the snapshot's xmin, and rows whose `xmin` is at or above it, or in the snapshot's in-progress list, are re-sent (no new columns), with deletions recorded by triggers into a new insert-only `state_deletions` table (tenancy columns, entity, entity id, txid); (2) a `change_seq` column on each synced table, set from a sequence by trigger, with a tombstone table; for both, since nothing deletes catalog rows in slice 4, the deletions list may stay empty until catalog editing exists. Scope: products and packs of the tenant's `tenant_products`; stock for the device's branch only.
Status: answered 2026-12-11 by the owner. **Contract amendment** (core-tables.md, sync-api.yaml): every table that `/sync/state` serves gets `change_xid xid8 NOT NULL`, set by a trigger to `pg_current_xact_id()` on insert and update, with an index; not the system `xmin` column and not a sequence. The cursor is `pg_snapshot_xmin(pg_current_snapshot())`, taken in the same read transaction; a pull returns rows with `change_xid >= cursor`, and duplicates are expected. `products` and `packs` are the whole global catalog (CAT-3); `stock_snapshot` covers the device's branch only. `deletions` is an empty list until a slice deletes synced rows; `state_deletions` is built then, not now. Test: `test_SYN_5_state_cursor_never_misses_a_late_committing_transaction` (A starts before B, B commits first, a pull runs, then A commits; the next pull returns A's row).

## Q-055 SYN-5, CAT-2, CAT-3, RX-1, Q-027: capture_level and controlled in /sync/state
Question: ProductItem requires `capture_level` and `controlled`, "from the product's concept classification under the rule version in force (Q-027)". `rule_versions` and `concept_classifications` are contracted (core-tables.md §3) but were never migrated (slice 3 deferred them "for the slices that read them"). (a) Does slice 4 create them, as contracted and read-only? (b) What do the two fields carry for an unlinked product (no concept; CAT-3 "sells as medicinal with a flag") or a concept with no classification in force? (c) A classification change does not touch the `products` row, so do `rule_versions` and `concept_classifications` also get `change_xid`, with the products of a changed concept re-sent?
Options seen: (a) create both tables in slice 4; (b) unlinked or unclassified: `capture_level` `none` and `controlled` false (fast selling, flagged at posting), or the strictest level `full_record` and `controlled` false, or `acknowledgement`; (c) give both tables `change_xid` and include products whose concept's classification changed since the cursor, or defer change tracking for classifications to the CAT slice since nothing writes them yet.
Status: answered 2026-12-11 by the owner. **Contract amendment** (core-tables.md, sync-api.yaml, flags.md): (a) slice 4 creates `rule_versions` and `concept_classifications` exactly as in core-tables.md §3, global and read-only to the application role, each with `change_xid xid8` and the Q-054 trigger. (b) A product with no concept, or whose concept has no classification under the rule version in force, is sent with `capture_level` `acknowledgement` and `controlled` false; posting uses the same default for those products (ProductItem, `CAPTURE_INCOMPLETE`). (c) `/sync/state` re-sends a product when its own `change_xid` or its concept's classification `change_xid` (under the rule version in force) is at or above the cursor; a change to which rule version is in force re-sends every product. Tests added as "Slice 4 tests (fix 1)": `test_SYN_5_unclassified_product_sent_as_acknowledgement`, `test_SYN_5_classification_change_resends_product`.

## Q-056 SYN-3, Q-051: Which grant lets the app role lock the branch row
Question: Q-051 assigns the new device code "under `SELECT … FOR UPDATE` on the branch row". PostgreSQL allows `FOR UPDATE` only for a role with `UPDATE` on the table or on one of its columns, and the application role has only `SELECT` on `branches`. The contract names no other grant.
Options seen: (1) `GRANT UPDATE (code) ON branches TO pharmica_app` (also lets the app role change a branch code, still under row-level security); (2) a small `SECURITY DEFINER` function owned by the owner role that takes the row lock, with no new grant; (3) a transaction-level advisory lock keyed on the branch (departs from the wording of Q-051).
Status: answered 2026-12-11 by the owner. Option 2, with no new grant on `branches`. **Contract amendment** (core-tables.md): a function `lock_branch_for_device_code(p_branch_id bigint)`, `SECURITY DEFINER`, owned by `pharmica_owner`, fixed `search_path`, `EXECUTE` granted only to `pharmica_app`. It runs `SELECT 1 FROM branches WHERE tenant_id = <app.tenant_id read as in the policies> AND id = p_branch_id FOR UPDATE`, raises an error if no row matches (so it can never lock another tenant's branch), and returns void. Registration calls it inside its transaction before reading the highest `W{n}`; the unique `(tenant_id, branch_id, code)` index stays as the backstop. Q-051's wording now says the lock is taken through this function. Test: `test_SYN_3_lock_function_refuses_other_tenants_branch`.

## Q-057 TEN-1, Q-055: Slice-2 test lists global tables
Question: `test_TEN_1_every_tenant_owned_table_has_forced_rls_and_policy` lists the global tables (migrations, concepts, products, packs). Slice 4 creates `rule_versions` and `concept_classifications`, which are global (Q-055), so the test fails as soon as they exist. The implementer reported it as a wrong test.
Status: answered 2026-12-11 (owner confirmed). The test is wrong: its list is out of date. Add `rule_versions` and `concept_classifications` to `GLOBAL_TABLES`, citing core-tables.md §3 and Q-055. The check itself is unchanged. Relies on Q-055 and core-tables.md §1: "Global tables (section 3) have no tenancy columns and no row-level security". To be fixed by the test writer as "Slice 4 tests (fix 2)".

## Q-058 TEN-1, TEN-2, Q-050: Slice-2 test has no enrolment code fixtures
Question: `test_TEN_1_raw_sql_as_app_role_sees_only_current_tenant` requires fixture rows from more than one tenant in every tenant-owned table. Slice 4 creates the tenant-owned `enrolment_codes`, but the test's fixtures create no enrolment codes. The implementer reported it as a wrong test.
Status: answered 2026-12-11 (owner confirmed). The test is wrong: its fixtures are incomplete. They must create an enrolment code for each tenant, so `enrolment_codes` gets the same cross-tenant check; the table stays tenant-owned with forced row-level security. Relies on core-tables.md §1 ("Row-level security is enabled and `FORCE`d") and §2 `enrolment_codes` (tenancy columns), and TEN-3, whose single exception covers only the unique index. To be fixed by the test writer as "Slice 4 tests (fix 2)".

## Q-059 SAF-2: Rounding direction of a fractional line amount
Question: A line sold in loose units has amount quantity_base_units × pack price ÷ pack_units, which can be fractional. SAF-2 says "rounded once per line" and "Until legal advice decides the rounding stance, a bill may exceed the exact total by at most Rs 1, and such bills are flagged", but gives no direction. The slice-4 shell rounds half up, which the reviewer flagged as resolving an open rule in code (half up can put a line above the exact MRP amount).
Options seen: round down (never above the exact amount; the store loses under one paisa per line); round half up (within SAF-2's Rs 1 tolerance, flagged `MRP_TOLERANCE_EXCEEDED` when the bill exceeds it); round up.
Status: answered 2026-12-11 by the owner. **Contract amendment** (SAF-2 in docs/rules/saf.md; `line_amount_paisa` in sale.schema.json): line amounts round down, `intdiv(quantity_base_units × pack_price_paisa, pack_units)`, in integers, on the shell and the server alike. A line never exceeds its exact amount; the Rs 1 tolerance applies only to cash rounding. A frozen slice-4 test that assumes half up is a test fix (fix 3). Test: `test_SAF_2_line_amount_rounds_down`.

## Q-060 STK-2, SAF-2, sale.schema.json: Pack MRP on the slice-4 sale screen
Question: sale.schema.json says `pack_mrp_paisa` for an unknown batch is "the lowest MRP that may be on hand or the picked batch's MRP (STK-2)". STK-2 is not in any slice yet (registry `not_yet`). The slice-4 shell sends the pack's `reference_mrp_paisa` with `batch_source` `unconfirmed` and ignores the synced batches, so it can charge more than the lowest printed batch MRP on hand.
Options seen: slice 4 implements the lowest-MRP selection from the synced batches (STK-2's pricing part only, with a test); or slice 4 keeps the reference MRP and STK-2 pricing comes in a named later slice (an interim exception to sale.schema.json, written down).
Status: answered 2026-12-11 by the owner. Slice 4 builds the pricing part of STK-2 only. Scanned or picked batch: that batch's `printed_mrp_paisa`. Unconfirmed batch: the lowest `printed_mrp_paisa` among the product's synced batches in the branch that are not `presumed_gone`. No known batch: the pack's `reference_mrp_paisa` (**contract amendment**, `pack_mrp_paisa` in sale.schema.json). The batch MRP is prorated to the pack the same way the schema does. Tests (fix 3): `test_STK_2_unconfirmed_batch_priced_at_lowest_mrp_on_hand`, `test_STK_2_falls_back_to_reference_mrp`. STK-2 is `required` in the registry; batch tracking comes in its own slice.

## Q-061 STK-2, SAF-2, Q-060: Which pack a batch's printed MRP refers to
Question: Q-060 says the batch MRP "is prorated to the pack the same way the schema does", but sale.schema.json defines no proration. `batches` and BatchItem carry only `product_id` and `printed_mrp_paisa`, with no pack or unit basis, while a product may have several packs of different sizes (and new `conversion_version` rows). The slice-4 shell uses the lowest batch MRP unchanged as every pack's `pack_mrp_paisa`, which can price a 10-unit strip at a 100-unit box's printed MRP, above MRP.
Options seen: (1) `printed_mrp_paisa` is for the product's largest current pack; a smaller pack's MRP is `intdiv(printed_mrp_paisa × pack_units, largest pack_units)`, rounded down as in Q-059; (2) the batch records the pack it was printed on (a new `pack_id` on `batches` and BatchItem), and other packs prorate from it; (3) until batch tracking, the batch MRP applies only to a pack whose `pack_units` match the product's reference pack, and other packs use their own `reference_mrp_paisa`.
Status: answered 2026-12-11 by the owner: option (1). **Contract amendment** (`pack_mrp_paisa` in sale.schema.json): a batch's `printed_mrp_paisa` is for the product's largest current pack (the largest `pack_units` among the product's packs). A smaller pack's MRP is `intdiv(printed_mrp_paisa × pack_units, largest pack_units)`, rounded down as in Q-059. Test (fix 5): `test_STK_2_batch_mrp_prorated_from_largest_pack`.

## Q-062 STK-2, Q-061, core-tables.md `packs`: Which packs are "current"
Question: Q-061 prorates a batch MRP from "the product's largest current pack". core-tables.md `packs` keeps old rows when a conversion changes (a new `conversion_version` row), but does not say which rows are current. The slice-4 shell takes the largest `pack_units` over all of the product's synced pack rows, superseded ones included. This can only lower a price, never raise it above MRP, and no conversion changes exist yet.
Options seen: all rows (as built); only the highest `conversion_version` per GTIN; a `current` marker on packs.
Status: answered 2026-12-21 by the owner: as built (every pack row), recorded with Q-199 to Q-204.

## Q-063 ACC-4, SYN-1: Pay-out document
Question: ACC-4 says "Pay-outs from the till are documents" and SYN-1 allows them offline, but no `doc_type`, body schema, reasons or approval rule exists; `inbox.doc_type` and `documents.doc_type` allow only `sale`.
Options seen: doc_type `payout`, schema_version 1, body `{cashier_user_id, amount_paisa > 0, reason (enum: supplier, expense, owner_drawing, other), note (optional text), approval_id (null offline)}`; signed and synced like a sale; posts to the cash sub-ledger only; no approval in R1 (a later PRM slice adds limits).
Status: answered by owner 2026-12-11 (option accepted). doc_type `payout`, schema_version 1, `payout.schema.json`: `{cashier_user_id, amount_paisa > 0, reason (supplier, expense, owner_drawing, other), note (optional), approval_id (null in R1)}`. Signed and synced like a sale; posts one negative `cash` entry in `tender_entries` only. No approval in R1; a later PRM slice adds limits. Amended envelope.md, sync-api.yaml, core-tables.md.

## Q-064 SYN-6, ACC-2: Shift open and cash closing document
Question: SYN-6 says a shift closes with its sales, pay-outs and refunds and is final on the device, but no closing document, opening float or server table exists. ACC-2 (a later slice) reconciles "cash and tenders against closings".
Options seen: doc_type `shift_close`, body `{shift_id, opened_at, opening_float_paisa, expected_cash_paisa, counted_cash_paisa, variance_paisa, tender_totals: [{method, amount_paisa}], sale_count, payout_total_paisa, refund_total_paisa}`, computed on the device from its own documents and synced; the server stores it insert-only (no recomputation until ACC-2). Shift open stays device-local (a shift row with opening float); no shift-open document.
Status: answered by owner 2026-12-11 (option accepted). doc_type `shift_close`, schema_version 1, `shift_close.schema.json`, computed on the device from its own documents and synced; stored insert-only in `shift_closings`, not recomputed until ACC-2. The shift is the envelope's `shift_id`, so the body does not repeat it. Shift open stays device-local: the device keeps at most one open shift with its opening float; a document made with no open shift opens one with a float of 0 (as slice 4 did); closing a shift writes the `shift_close` document, and the next document opens a new shift. Amended envelope.md, sync-api.yaml, core-tables.md.

## Q-065 ACC-1: Khata, cash and tender sub-ledger tables
Question: ACC-1 requires khata, cash and tender sub-ledgers updated in the posting transaction, but core-tables.md defers khata balances to "their own slices" and defines none of the three.
Options seen: insert-only `khata_entries` (tenancy columns, customer_id, document_id, amount_paisa signed: + owed, − paid) with a `khata_balances` projection per customer updated in the same transaction (like stock); insert-only `tender_entries` (tenancy columns, document_id, shift_id, method, amount_paisa signed, reference) as the cash and tender sub-ledger together (cash is method `cash`); pay-outs write a negative cash entry.
Status: answered by owner 2026-12-11 (option accepted). Insert-only `khata_entries` with a `khata_balances` projection per customer updated in the same transaction; insert-only `tender_entries` as the cash and tender sub-ledger (cash is method `cash`); `udhaar` tenders go to the khata, not to `tender_entries`; pay-outs write a negative cash entry. Amended core-tables.md sections 12–14.

## Q-066 SYN-1, SYN-5, Q-050: credit_limits in /sync/state
Question: Q-050 returns `credit_limits` empty until its table exists. Which customers does slice 6 send (tenant-wide, branch, non-zero limits only, the suspense customer or not), where `balance_paisa` comes from, and how changes are tracked (Q-054 lists only catalog and stock tables)?
Options seen: every customer of the tenant except the suspense customer, `limit_paisa` from `customers.credit_limit_paisa`, `balance_paisa` from the khata balance projection; `customers` and the balance projection get `change_xid` with the Q-054 trigger.
Status: answered by owner 2026-12-11 (option accepted). Every customer of the tenant except the suspense customer; `limit_paisa` from `customers.credit_limit_paisa`; `balance_paisa` from `khata_balances` (0 with no entries); `customers` and `khata_balances` get `change_xid` with the Q-054 trigger. Amended sync-api.yaml and core-tables.md.

## Q-067 SYN-6, RET: Refunds in a slice-6 closing
Question: SYN-6 includes refunds in a closing, but returns (RET) come in a later slice.
Options seen: the closing carries `refund_total_paisa` = 0 until RET is built; or the field is added with RET (a new closing schema_version).
Status: answered by owner 2026-12-11 (option accepted). The closing carries `refund_total_paisa` = 0 (a `const` in schema_version 1) until RET is built; RET adds refunds in a new schema_version.

## Q-068 ACC-4, TXN-1, SYN-1: Which slice raises TENDER_MISMATCH, CREDIT_LIMIT_EXCEEDED and the CASH_ROUNDING fact
Question: flags.md contracts all three, but slice-3 posting raises none of them (SalePoster.php does not mention them). ACC-4 is slice 6; TXN-1 was slice 3; CREDIT_LIMIT_EXCEEDED needs a khata balance (Q-065).
Options seen: slice 6 raises all three at posting.
Status: answered by owner 2026-12-11 (option accepted). Slice 6 raises `TENDER_MISMATCH` and `CREDIT_LIMIT_EXCEEDED` and writes the `CASH_ROUNDING` posting fact at posting. Amended flags.md and core-tables.md.

## Q-069 ACC-1, Q-008, Q-034: Posting a customer created offline
Question: Q-008 lets a new customer travel inline (client UUID, name, phone, credit limit 0). No source says that stage 2 creates the `customers` row, which slice builds it, or which legal entity and branch it takes. SalePoster handles only existing customers today.
Options seen: slice 6 posting gets or creates the customer by `(tenant_id, client_uuid)` with `INSERT … ON CONFLICT DO NOTHING` then select (as Q-046), legal entity and branch from the document, credit limit 0; later documents that carry the same inline customer reuse the row.
Status: answered by owner 2026-12-11 (option accepted). Slice 6 posting gets or creates the customer by `(tenant_id, client_uuid)` with `INSERT … ON CONFLICT DO NOTHING` then select, legal entity and branch from the document, credit limit 0; later documents carrying the same customer reuse the row without updating it. Amended core-tables.md.

## Q-070 TEN-1, ACC-4, Q-058: Row-level security fixture and `posting_facts`
Question: slice 6 creates `posting_facts`. `test_TEN_1_raw_sql_as_app_role_sees_only_current_tenant` needs rows in every tenant table, but its fixture sale has `cash_rounding_paisa` 0, so no `CASH_ROUNDING` fact is written. Is the test or the code wrong?
Status: answered by arbiter 2026-12-11, confirmed by owner 2026-12-11. The test is wrong (incomplete fixture, as Q-058): flags.md section 3 writes `CASH_ROUNDING` only when the rounding is not zero. Fixed in "Slice 6 tests (fix 1)": the fixture sale has rounding -4, total 96, tenders cash 46 + udhaar 50.

## Q-071 SYN-6, SYN-8, ACC-5, Q-064: Can a device shift span business days?
Question: since slice 6, documents take their shift's business date (envelope.md), and a shift opened automatically with a float of 0 stays open until someone closes it. A counter that never closes keeps stamping later bills with the opening day's business date. Should a shift close or split at a day boundary, and does SYN-8 (slice 7) settle this?
Options seen: leave it to SYN-8 in slice 7 (business date and clock rules); or the device refuses new documents in a shift whose business date is not today until it is closed.
Status: answered by owner 2026-12-11. Deferred to slice 7 under SYN-8, with two constraints: a sale is never blocked, and an old shift stays closable, its late closing flagged rather than refused. A bill keeps its shift's business date across midnight.

## Q-072 SYN-6, Q-064: Closing with no open shift
Question: Q-064 says "a document made with no open shift opens one with a float of 0". Read literally that covers `shift_close` too. The shell refuses to close when no shift is open.
Options seen: keep the refusal (an empty closing has nothing to report); or allow an empty closing of an automatically opened shift.
Status: answered by owner 2026-12-11. Keep the refusal: a closing needs an open shift. Q-064's auto-open covers sales and pay-outs, not `shift_close`.

## Q-073 SYN-1, ACC-1: Customer selection on the sale screen
Question: slice 6 built udhaar in the shell API (existing customer or a new one created offline, checked against the cached credit limit), but the approved plan gave the sale screen only tender entry, so udhaar cannot be used from the UI. Which slice adds customer search and creation on the sale screen?
Status: answered by owner 2026-12-11. After PR #4 merges, a follow-up PR "Slice 6b: customer selection" on its own branch: search the synced customers, create a new customer offline, and show the credit remaining. It goes through the test writer, the implementer and the reviewer. Slice 7 starts after it merges.

## Q-074 SYN-1, SYN-5, Q-066, Q-073: Customer names and phones on the device
Question: slice 6b searches the synced customers, but `/sync/state` sends `credit_limits` items of only `{customer_id, limit_paisa, balance_paisa}`; no state item carries a customer's name or phone.
Options seen: add `name` and `phone` (nullable) to `CreditLimitItem`, from `customers` (core-tables.md section 3). The list already covers every customer of the tenant except the suspense customer and is re-sent when the customer row changes (Q-066), so a name or phone change reaches the device.
Status: answered by owner 2026-12-11 (option accepted). `CreditLimitItem` gains `name` and `phone` (nullable), from `customers`. Amended sync-api.yaml.

## Q-075 SYN-1, ACC-1, Q-008, Q-069: Linking a customer created offline to its server ID
Question: a customer created offline travels inline with a device-made `client_uuid`; posting creates the `customers` row with a server ID. Settled by the contracts: before sync the device keeps sending kind `new` with the same `client_uuid` (Q-069), and the customer's limit is 0 offline (Q-008). Not settled: how the device learns which server ID belongs to its `client_uuid`, so it can switch to kind `existing` and show that customer's server balance.
Options seen: add `client_uuid` (nullable) to `CreditLimitItem`. When it arrives, the device links its local customer to the server ID and uses kind `existing` from then on; until then it keeps kind `new` with the same `client_uuid` and limit 0.
Status: answered by owner 2026-12-11 (option accepted). `CreditLimitItem` gains `client_uuid` (nullable). When it arrives the device links its local customer to the server ID and sends kind `existing` from then on; until then it keeps kind `new` with the same `client_uuid` and limit 0. Amended sync-api.yaml.

## Q-076 SYN-1, ENG-1, Q-031: SYN-1 in the registry after slice 6b
Question: slice 6b adds tests named `test_SYN_1_*` (customer search, offline creation, credit remaining), but the approved plan kept SYN-1 `not_yet` in `docs/rules/registry.yml` because most of SYN-1 (offline prescriptions, controlled medicines, provisional items, returns) belongs to other slices. Q-031 says a rule in scope becomes `required`. Should SYN-1 become `required` now (with a note on what is covered), or stay `not_yet` until its last part is built?
Status: answered 2026-12-12 by the owner: SYN-1 becomes `required` now, with a note in the registry on what is covered so far (sales offline with cash, non-cash and udhaar within the cached credit limit, customer search and offline creation, pay-outs, cash closing); the rest of SYN-1 comes with its own slices.

## Q-077 SYN-2, Q-047, Q-048: Journal location, entry format and the owner alert
Question: Q-047 and Q-048 settle the keys and the sealed-box scheme. Not settled: how the journal location (second drive or USB stick) is chosen, the file and entry format, and how "alerts the owner" works when the journal is missing or failing (no alert channel exists).
Options seen:
- Location: a manager picks a folder in the shell's settings; the shell refuses a folder on the same volume as its database. No journal set counts as "missing".
- Format: one append-only file per business date (`journal-YYYY-MM-DD.pjl`); each line is base64 of a sealed box (to `recovery_public_key`) of `{doc_id, receipt_number, sha256, bytes, signature}` with the exact document bytes. Written right after the SQLite commit and before printing; a failure shows a banner and the sale continues.
- Alert: every `POST /sync/documents` request carries `journal_status` (`ok`, `missing`, `failing`) and `journal_status_since`; the server keeps the latest per device (`devices.journal_status`, `devices.journal_status_at`) for the back office to show. No push alert in R1. Reading a journal back is the restore slice (REC).
Status: answered 2026-12-11 by the owner: the options above are accepted (arbiter had escalated). Contract amendments written in slice 7.

## Q-078 SYN-4, PRM-6: Licence lease format, paid-through date and grace
Question: sync-api.yaml leaves the lease to slice 7. Not defined: lease format and signing key, where the paid-through date lives, the grace length, which responses carry the lease, and how the last server time and monotonic counter survive a restart.
Options seen:
- `tenants.paid_through_date` (date) and `LICENCE_GRACE_DAYS` (config, default 7).
- The lease is a JSON object `{tenant_id, device_id, install_epoch, issued_at, expires_at}` sent as exact bytes (base64) with an Ed25519 signature by `LEASE_SIGNING_KEY` (environment); the public key comes in RegisterResponse (`lease_public_key`). The device verifies the bytes it received (no canonical form). `expires_at` = the earlier of `issued_at` + 14 days and the end of `paid_through_date` + grace.
- Carried in StateResponse and every `POST /sync/documents` response, so every sync renews it.
- The device measures time from the last server time plus the monotonic counter while running, and saves a "device time used" checkpoint every minute; after a restart it counts from the later of that checkpoint and the last server time, so turning the PC clock back never extends the lease.
- Checked at shift close: once lapsed, new sales and pay-outs are refused until a sync renews the lease; closing, syncing and exporting always work.
Status: answered 2026-12-11 by the owner: the options above are accepted (arbiter had escalated). Contract amendments written in slice 7.

## Q-079 SYN-7: Cashier PINs and the inactivity lock
Question: "The POS locks after inactivity and unlocks with the cashier's PIN." Not defined: where PINs are stored, how they reach the device for offline unlock, the timeout and attempt limits.
Options seen:
- `users.pin_hash` (Argon2id, PHP `password_hash`), set with an Artisan command `users:set-pin` until the back office has a screen; PINs of 4 to 6 digits.
- StateResponse carries `cashiers`: `{user_id, name, pin_hash}` for users with a role in the device's branch, re-sent on change (`change_xid`). The device verifies offline with Argon2id (new Rust dependency `argon2`, RustCrypto). The hashes sit in the encrypted SQLite database.
- Lock after 5 minutes without input (config per tenant later); the sale in progress is kept. After 5 wrong PINs, wait 1 minute, doubling each further failure.
Status: answered 2026-12-11 by the owner: the options above are accepted (arbiter had escalated). Contract amendments written in slice 7.

## Q-080 SYN-7, TXN-1: Posting a sequence fork
Question: flags.md has `SEQUENCE_FORK` and the inbox keeps both rows, and both documents post (a flag never blocks). Not settled: which document is flagged, how stage 2 orders two documents with the same sequence, and what `details` holds.
Options seen: within one (device, install epoch, sequence), stage 2 posts in inbox order (`inbox.id`); the first to arrive posts normally and every later one posts with `SEQUENCE_FORK`, `details` = `{other_doc_id, other_inbox_id}`. The first document is not changed (posted documents are never edited).
Status: answered 2026-12-11 by the owner: the options above are accepted (arbiter had escalated). Contract amendments written in slice 7.

## Q-081 SYN-8, Q-071: Clock check threshold, recording the confirmation, and the late-closing flag
Question: SYN-8 does not say how far is "far", or where the cashier's date confirmation is recorded. Q-071 wants a late closing flagged, but flags.md has no such code.
Options seen:
- At shift open the clock "looks wrong" if it is earlier than the last server time, or differs by more than 10 minutes from (last server time + monotonic time since, when there was no restart), or is more than 14 days after the last server time after a restart. The cashier confirms today's date; the shift's business date is the confirmed date. Selling is never blocked.
- The confirmation is recorded in `shift_close` schema_version 2: `clock_confirmation` `{device_time, confirmed_date}` or null.
- New flag `LATE_SHIFT_CLOSE` (shift_close, document level, SYN-8, Q-071): the closing happened on a later local date than the shift's business date. It still posts.
Status: answered 2026-12-11 by the owner: the options above are accepted (arbiter had escalated). Contract amendments written in slice 7.

## Q-082 SYN-9: What slice 7 builds of safe updates
Question: signed updates in rings need an updater (not in the fixed stack), a place serving manifests per ring, ring assignment per device and a definition of "trading hours". Code signing is a person's task.
Options seen:
- Slice 7 builds the parts that need nothing new: before a local migration the shell copies the SQLite file and keeps the previous one for rollback; an update never deletes unsynced data; no update while a shift is open (that is "trading hours"). The updater (`tauri-plugin-updater`, signed manifests per ring served by the server, `devices.update_ring`) moves to a later slice once code signing is arranged.
- Or approve `tauri-plugin-updater` now and build the rings in slice 7, with Windows install tests left to manual acceptance.
Status: answered 2026-12-11 by the owner: the options above are accepted (arbiter had escalated). Contract amendments written in slice 7.

## Q-083 SYN-4, PRM-6, Q-078: A tenant with no paid-through date
Question: Q-078 puts `paid_through_date` on `tenants`, but no billing exists yet, so every current tenant has none. What lease does such a tenant get?
Options seen: only the 14-day cap applies until billing records a payment (chosen in the slice 7 contract so existing stores keep selling); or no lease at all (the counter goes read-only at its next shift close).
Status: answered 2026-12-12 by the owner: the first option. While `paid_through_date` is null, only the 14-day cap applies, so existing stores keep selling until billing records a payment. Already built in slice 7.

## Q-084 TXN-1, SYN-7, SYN-8, TEN-1: Three slice 7 tests reported wrong by the implementer
Question: (1) `SequenceForkTest` expects `posted` for later fork documents flagged `SEQUENCE_FORK`; (2) `LateShiftCloseTest` expects `posted` for a closing flagged `LATE_SHIFT_CLOSE`; (3) `RowLevelSecurityTest::test_TEN_1_raw_sql_as_app_role_sees_only_current_tenant` has no fixture rows in the new tenant-owned tables `tenant_keys` and `device_key_backups`.
Status: answered by arbiter 2026-12-12, confirmed by the owner 2026-12-12. All three tests are wrong. (1) and (2): flags.md §1, "A flagged document posts and its `document_postings.status` is `posted_flagged`"; only the first fork document is `posted` (Q-080). (3): incomplete fixtures, as Q-058 and Q-070; the fixtures must create a `tenant_keys` and a `device_key_backups` row per tenant. Fixed by the test writer as "Slice 7 tests (fix 1)".

## Q-085 SYN-7, Q-079: The PIN lock across a restart
Question: the shell opens unlocked and keeps the wrong-PIN count and wait in memory, so closing and reopening it clears the lock and resets the back-off (unlimited guesses, 5 per restart). Q-079 does not say what a restart does.
Options seen: (1) open locked, and store the wrong-PIN count and the end of the wait in the encrypted SQLite database, measured with the device-time checkpoint like the lease so turning the clock back does not shorten it; (2) open locked, count kept in memory; (3) keep what is built and accept the restart bypass.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-086 SYN-4, Q-078: The lease key for a device registered before slice 7
Question: `lease_public_key` comes only in RegisterResponse, so a device registered before slice 7 never stores a lease and never lapses until it re-enrols.
Options seen: (1) StateResponse also carries `lease_public_key` (required), so every device gets it at its next pull; (2) re-enrol every existing counter with a bound code (new install epoch); (3) build the key into the shell.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-087 SYN-2, Q-047: Creating the tenant recovery key for an existing tenant
Question: core-tables.md says the key is created when the tenant's first device registers, but StateResponse requires `recovery_public_key`, and tenants enrolled before slice 7 have none. The implementation also creates it on a state pull.
Options seen: (1) amend core-tables.md to "created on first need (registration or state pull) if missing", which is what is built; (2) an Artisan command run once to create keys for existing tenants; (3) re-enrol existing devices.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-088 SYN-2, Q-077: Who may set the journal folder
Question: Q-077 says a manager picks the folder, but CashierItem has no role, so the device cannot tell a manager from a cashier; any unlocked user can set it now.
Options seen: (1) CashierItem carries `role` (`owner`, `manager`, `qp`, `cashier`, from `users.role`) and the shell lets only an owner or manager set the folder; (2) set the folder only from the back office; (3) accept any unlocked user for R1 and amend Q-077.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-089 SYN-8, Q-081: LATE_SHIFT_CLOSE for a shift opened with a confirmed date
Question: for a shift whose date the cashier confirmed because the clock looked wrong, `closed_at` still comes from the wrong PC clock, so a fast clock flags every such closing and a slow clock hides real late closings.
Status: answered by arbiter 2026-12-12, confirmed by the owner 2026-12-12. As specified: flags.md compares the local date of `closed_at` (device clock) with the business date (the confirmed date for a confirmed shift), and a flag never blocks posting. Changing it would be a contract change.

## Q-090 SYN-7, Q-079: A sale after 5 idle minutes with no tick
Question: `lease.rs::test_SYN_4_lease_with_bad_signature_ignored` sells an hour after the last input with no tick in between and expects the sale to succeed; the shell engaged the lock only on a tick, so the sale went through.
Status: answered by arbiter 2026-12-12, confirmed by the owner 2026-12-12. The test is wrong: under Q-079 the POS is locked once 5 minutes pass without input, whether or not a tick ran ("Lock after 5 minutes without input"; SYN-7 "unlocks with the cashier's PIN"). The test must record input or unlock before selling; the shell refuses the sale (`Locked`).

## Q-091 ENG-2: Who prepares the costing worked examples
Question: slice 5 was a hard stop until an accountant's worked examples (ENG-2). No accountant can be engaged before there is a working product to show.
Status: answered 2026-12-12 by the owner: Claude acts as the accountant and prepares the examples, marked provisional (`docs/worked-examples/costing.md`). A qualified accountant reviews them before a store relies on the product alone. The MVP is tested fully online on the owner's Mac (Laravel Herd) with one pilot first; Windows install and counter hardware come after.

## Q-092 STK-3: Where the cost state lives and how it is computed
Question: core-tables.md leaves average cost to slice 5. The method needs a stored value and an average that can be fractional paisa, while money stays integer.
Options seen: (1) a `product_costs` table per (tenant, branch, product): `value_paisa`, `rate_amount_paisa`, `rate_units`, `counted` (boolean), `change_xid`; quantity stays in `stock_balances`. The value is the authority and every division rounds once, halves away from zero, as in `docs/worked-examples/costing.md`; (2) store an average per unit in a finer unit (for example 1/1000 paisa).
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-093 STK-6, STK-7, STK-10: Back-office documents and how they are entered
Question: purchases, quick-receives, opening stock and counts are online, back-office documents (`documents.source = 'back_office'`), but no doc types, tables or entry screens exist.
Options seen: (1) new doc types `purchase`, `quick_receive`, `opening_stock` and `stock_count`, created by an owner or manager in Filament screens and posted at once in one transaction through plain services in `Modules/Stock` (no inbox, no signature). Tables: `suppliers`; `supplier_invoices` with `supplier_invoice_lines`; `quick_receives` with lines; `stock_counts` with lines and the devices' posted-through marks. A product's trade price becomes a pair `trade_price_paisa` for `trade_price_units` base units (one pack), updated by each invoice line's billed rate; (2) the same documents entered through a JSON API for a later back-office app.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-094 D10, ENG-2: The two tax profiles in slice 5
Question: D10 defines an unregistered default (purchase tax into cost) and a registered profile (input and output tax). Nothing stores the profile or input tax.
Options seen: (1) `tenants.tax_profile` (`unregistered` default, `registered`); each invoice line carries `tax_paisa`; under `registered` it is left out of cost and written as a new posting-fact category `INPUT_TAX`. Output tax on sales comes with a later tax slice; (2) build only the unregistered profile now.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-095 STK-6: Matching an invoice to a quick-receive, and the 48-hour flag
Question: STK-6 does not say how an invoice is matched to a quick-receive, what happens when quantities differ, or what raises `QUICK_RECEIVE_UNMATCHED`.
Options seen: (1) each invoice line may name the quick-receive line it settles; units beyond the quick-received quantity are received as a normal receipt; fewer units than quick-received are refused (correct the shelf with a count). An hourly scheduled job flags quick-receives still unmatched 48 hours after receipt (once each).
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-096 STK-6: Duplicate supplier invoices and the licence-restriction warning
Question: a duplicate is rejected "unless a manager confirms a re-issue", and licence restrictions warn the owner; no field records a re-issue and the catalog holds no licence restriction.
Options seen: (1) unique (tenant, supplier, invoice number, invoice date) except where `reissue_confirmed_by_user_id` is set by a manager or owner; `LICENCE_RESTRICTION` is not raised until the catalog slice adds restriction data.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-097 STK-3, STK-5, STK-7: COGS on sales from slice 5
Question: sales posted so far have no COGS. From slice 5 the sale poster must write COGS, and STK-7 says an uncounted product's quantity is unknown, not negative.
Options seen: (1) from slice 5, every sale line posts a `COGS` fact at the average when it posts (no backfill of earlier sales); an uncounted product uses the last receipt cost (or the activation trade price) and raises no `NEGATIVE_STOCK` flag; existing activated products start uncounted.
Note: flags.md `NEGATIVE_STOCK` needs an exception for uncounted products if option (1) is accepted. Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-098 STK-10: Which later bills adjust a count
Question: STK-10 says a bill that happened before the count but posts after it adjusts the count variance. The server knows each device's posted-through mark but not when a bill happened except by the device clock.
Options seen: (1) the count records every device's posted-through mark and its own `counted_at` (server time). A bill that posts later adjusts the count when its device sequence is above that device's mark and its `occurred_at` is before `counted_at`; the adjustment is a stock movement back against the count and a `COUNT_VARIANCE` fact of the same cost. The count screen warns when a device's last sync is before the count started.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated). Amended by Q-104: an adjustment of a product's first count posts to `OPENING_BALANCE`.

## Q-099 Slice 5 split and what follows it
Question: slice 5 is large, and the online MVP also needs a way to set up a store without SQL.
Options seen: (1) split slice 5 into **5a** (costing and purchases: STK-3, STK-6, the tax profiles, COGS on sales) and **5b** (opening stock, progressive onboarding and counts: STK-7, STK-10). Then a new **slice 8, store setup** for the MVP: Filament screens for the store, users and roles, PINs, device enrolment codes, product activation with trade prices, and a CSV catalog import, plus a runbook for running it on a Mac with Laravel Herd; (2) one slice 5, and store setup later.
Status: answered 2026-12-12 by the owner: option (1) accepted (arbiter had escalated).

## Q-100 Q-093, TEN-4: A receiving-screen test that switches users in one session
Question: `ReceivingScreensTest::test_STK_6_cashier_cannot_open_receiving_screens` checks owner and manager get 200 and cashier and QP get 403, switching users inside one test session. The panel's `AuthenticateSession` middleware (since slice 2) logs out a session whose user changes, so the manager's request is sent to the login page. The code gives the right answer for each role with a fresh session.
Options seen: (1) the test is wrong: it must start a fresh session for each user; the middleware stays (a session that changes user is logged out); (2) remove or change the middleware.
Status: answered 2026-12-12 by the owner: option (1). The test is wrong and starts a fresh session per user; the middleware stays. Fixed as "Slice 5a tests (fix 1)".

## Q-101 STK-3, Q-097, D6: A sale line for a product with no cost
Question: a sale line whose product has no cost rate and no trade price (the suspense product, a provisional item, or a catalog product sold before it is activated in the branch) posts no COGS and nothing flags it, so margin is silently overstated. No source gives such a line a cost.
Options seen: (1) COGS 0 (no fact written) and a new line-level flag `NO_COST` on the sale, listed for the owner, so the line is visible and the product can be priced; (2) COGS 0 with no flag (as built); (3) cost at another source such as the catalog trade price where one exists, else option 1.
Status: answered 2026-12-12 by the owner: option (1): COGS 0 (no fact) and a line-level `NO_COST` flag on the sale, listed for the owner.

## Q-102 STK-6, STK-7: An uncounted product whose invoice settles a quick-receive
Question: STK-6 splits a quick-receive's cost difference by on-hand stock, but an uncounted product's on-hand is unknown and STK-7 says its receipts post no variance. The code records the difference nowhere and sets the rate from the extra units only.
Options seen: (1) rate = the whole invoice line's (cost, units) (method rule 7), and the whole difference D goes to `COST_VARIANCE`, since on-hand is unknown and the units already sold were costed at the quick-receive price; (2) rate = the whole line, difference recorded nowhere; (3) keep the code.
Status: answered 2026-12-12 by the owner: option (1): rate = the whole invoice line's (cost, units); the whole difference goes to `COST_VARIANCE`; worked example E13.

## Q-103 Q-101, TXN-1: Earlier tests that sell unpriced products
Question: after Q-101, 32 earlier tests fail: they sell products never activated in the branch (no trade price), or the suspense product, and expect `posted` or a flag list without `NO_COST`.
Status: answered by arbiter 2026-12-12, pending owner review. The tests are wrong (flags.md §1 and the `NO_COST` row; Q-101). Where a test is not about an unpriced product, its fixture activates the product with a trade price (STK-7; core-tables.md); where it is (suspense, unknown or provisional product), it expects `NO_COST` and `posted_flagged`. Fixed as "Slice 5a tests (fix 3)".

## Q-104 STK-7, STK-10, Q-098: Late bills after a first count, and opening stock for counted products
Question: (a) a bill that happened before a product's first count but posts after it: Q-098 posts the adjustment to `COUNT_VARIANCE`, but the units were really part of opening stock (STK-7 "recorded against opening balance"); worked example E17 posts it to `OPENING_BALANCE`. (b) an `opening_stock` document line for a product that is already counted.
Options seen: (a1) `OPENING_BALANCE` when the adjusted count was the product's first, `COUNT_VARIANCE` otherwise (E17; amends Q-098 and the flags.md `COUNT_VARIANCE` row); (a2) always `COUNT_VARIANCE`. (b1) refuse it (counted products change only through counts); (b2) post it as `OPENING_BALANCE`; (b3) post it as `COUNT_VARIANCE`.
Status: answered 2026-12-12 by the owner: options (a1) and (b1): a late bill adjusting a product's first count posts to `OPENING_BALANCE`, otherwise `COUNT_VARIANCE` (amends Q-098); an opening stock line for a counted product is refused.

## Q-105 Q-093, Q-098: Count tables beyond those named
Question: core-tables.md §18 adds `stock_count_adjustments` (one row per late bill line that adjusted a count, with the rule that a line adjusts only the latest count of its product it happened before, so two counts are never both adjusted), and columns `stock_counts.started_at`, `stock_count_lines.ledger_units` and `stock_count_lines.first_count`; `opening_stock` documents share `stock_counts`.
Options seen: (1) accept §18 as written; (2) drop the adjustments table and keep the adjustment only as a movement and posting fact on the late sale.
Status: answered 2026-12-12 by the owner: option 1: core-tables.md §18 as written.

## Q-106 STK-10: What "last sync" means for the count warning
Question: the count screen warns when a device has not synced since before the count started, but no table records a device's last sync.
Options seen: (1) new column `devices.last_synced_at`, set on every push and every `/sync/state` call; (2) the device's latest inbox `received_at` (misses a device that synced with no new bills); (3) the latest posting time under its posted-through mark.
Status: answered 2026-12-12 by the owner: option 1: `devices.last_synced_at`, set on every push and every `/sync/state` call.

## Q-107 STK-7: Uncounted-products report and controlled products before go-live
Question: slices.md gives slice 5b all of STK-7, but "reports showing how many products are uncounted" and "Controlled products are counted before go-live" have no home.
Options seen: (1) build both in 5b; (2) defer both (registry note, as Q-076); (3) split: 5b shows the number of uncounted products on the count and opening stock screens; "controlled products are counted before go-live" comes with the controlled register (SAF-4), with a registry note.
Status: answered 2026-12-12 by the owner: option 3: slice 5b shows the number of uncounted products on the count and opening stock screens; "controlled products are counted before go-live" comes with the controlled register (SAF-4).

## Q-108 STK-7, Q-098, Q-104: A sale dated before the opening stock in the E14 test
Question: `test_STK_7_opening_stock_document_sets_counted_value` sells after the opening stock with an `occurred_at` before it and a sequence above the recorded mark, but expects an ordinary sale (Q 190, V 85,500).
Status: answered by arbiter 2026-12-12, pending owner review. The test is wrong: the sale is a late bill against the first count (Q-098, Q-104, core-tables.md §18) and moves back to `OPENING_BALANCE`. Its sale gets an `occurred_at` after the count. Fixed as "Slice 5b tests (fix 1)".

## Q-109 Slice 8: How a store is created
Question: no source says how a tenant is created (self-signup is deferred; super admin waits for PRM-4). The app role cannot insert tenants, branches or users.
Options seen: (1) an operator Artisan command `tenants:create {slug} {branch-code} {owner-email}`, run as the owner role, that creates the tenant, legal entity, branch and first owner user and asks for the owner's password (recovery keys are created on first need, Q-087); (2) a seeder or SQL step in the runbook; (3) an operator-only Filament panel.
Status: answered 2026-12-12 by the owner: option 1.

## Q-110 Slice 8: The store screen
Question: what the store screen edits. `tax_profile` is a store setting (Q-094); `paid_through_date` is billing data and would let a store extend its own lease; there is no store or branch name.
Options seen: (1) the owner edits only `tax_profile` (it applies to invoices posted afterwards; each invoice keeps the profile it posted under); `paid_through_date` is set by an operator command `tenants:paid-through {slug} {date}`; no name columns; (2) the same plus new `tenants.name` and `branches.name`; (3) a read-only store screen.
Status: answered 2026-12-12 by the owner: option 1.

## Q-111 Slice 8: Who manages users, and removing a user
Question: no source says who creates users, changes roles or sets PINs, and there is no way to remove a user who leaves.
Options seen: (1) the owner creates users (email, role, password) and changes roles; the owner and managers set or clear PINs for cashiers and QPs; a new column `users.disabled_at`: a disabled user cannot log in, is left out of `/sync/state` `cashiers`, and has the PIN cleared; (2) the same, but managers may also create cashier and QP users; (3) removal only by clearing the PIN and the password, no new column.
Status: answered 2026-12-12 by the owner: option 1.

## Q-112 Slice 8: Enrolment codes screen
Question: owners and managers create codes (SYN-7, sync-api.yaml), but no source says which branches a manager may enrol into.
Options seen: (1) owners for any branch of the tenant, managers for their own branch only; the screen also lists the branch's devices with code, last sync and journal status, read-only; no device retirement; (2) owners and managers for any branch.
Status: answered 2026-12-12 by the owner: option 1.

## Q-113 Slice 8: CSV catalog import
Question: the catalog tables are global and read-only to the application, and linking to verified concepts (CAT-2, CAT-3) comes with the catalog slice. Q-099 asks for a CSV catalog import.
Options seen: (1) both: an operator Artisan command `catalog:import {file}`, run as the owner role, that adds products and packs to the global catalog by GTIN (brand, manufacturer, registration, pack units, reference MRP, catalog trade price), unlinked so they sell flagged `UNLINKED_PRODUCT` until the catalog slice links them; and a store-side CSV upload (GTIN, trade price) that activates the branch's products; (2) the operator import only; (3) the store activation CSV only.
Status: answered 2026-12-12 by the owner: option 1. CAT-3 "linked before go-live" stays with the catalog slice.

## Q-114 Slice 8: Product activation screen
Question: who activates products, which pack a trade price is for when a product has several packs (Q-062 is still open), and whether a product can be deactivated.
Options seen: (1) owners and managers activate products in their branch with a trade price for a chosen pack (`trade_price_units` = that pack's units); the store CSV uses the pack the GTIN names; no deactivation in R1; (2) owners only.
Status: answered 2026-12-12 by the owner: option 1.

## Q-115 Q-111, Q-088: Where owner and manager PINs come from
Question: Q-111 lets owners and managers set PINs for cashiers and QPs, but Q-088 needs an owner or manager PIN on the POS.
Status: answered by arbiter 2026-12-12, pending owner review. On the screen, owners and managers set or clear PINs only for cashiers and QPs; owner and manager PINs come only from `users:set-pin {tenant} {email}` (Q-079, Q-111).

## Q-116 SYN-7, Q-111: Telling devices that a cashier was disabled or lost their PIN
Question: `/sync/state` `cashiers` is incremental and has no way to remove a cashier, so a device keeps a disabled user's PIN hash, and accepts it, until a full reload.
Options seen: (1) a `cashier` `DeletionItem` (sync-api.yaml): `/sync/state` sends it for each user of the branch whose row changed since the cursor and who is now disabled or has no PIN, worked out from `users.change_xid` with no new table; the POS removes that cashier; (2) send the cashier with a null `pin_hash`; (3) devices learn only on a full reload.
Status: answered 2026-12-12 by the owner: option 1.

## Q-117 Q-052, Q-112: Does the own-branch enrolment limit apply to the command
Question: Q-112 limits managers to their own branch on the screen; the `devices:enrolment-code` operator command (Q-052) checks only the tenant.
Options seen: (1) the limit is on the screen only; the command stays an operator tool; (2) the limit is in the shared service (amends Q-052; two RegistrationTest tests change).
Status: answered 2026-12-12 by the owner: option 1.

## Q-118 Q-113, CAT-1: Catalog CSV lines for the same product
Question: several CSV lines can be packs of one product (a box of 30 and a strip of 10). Stock is kept per product in base units, so splitting them into separate products would split their stock.
Options seen: (1) lines with the same brand name, manufacturer and registration number (an empty registration matches only an empty one) become one product with several packs; (2) one product per line.
Status: answered 2026-12-12 by the owner: option 1.

## Q-119 Q-111: A disabled user's open back-office session
Question: Q-111 says a disabled user cannot log in, but not whether a session already open keeps working.
Options seen: (1) every back-office request from a disabled user is refused and the session ended; (2) only new logins are refused.
Status: answered 2026-12-12 by the owner: option 1.

## Q-120 Q-113, Q-118: A later import with a new pack of a product already in the catalog
Question: Q-118 groups lines within one CSV. Should a new GTIN in a later import whose brand, manufacturer and registration match a product already in the catalog join that product?
Options seen: (1) yes: it joins the existing product as a new pack, so stock stays in one product across imports; (2) no: a later import always creates a new product.
Status: answered 2026-12-12 by the owner: option 1.

## Q-121 STK-7, Q-093, Q-114: Activating a product first received on an invoice
Question: an invoice line for a product not yet activated creates its `tenant_products` row with `activated_at` null (Q-093). The application role has no `UPDATE` on `activated_at`, so the products screen cannot activate it.
Options seen: (1) grant column `UPDATE (activated_at)` on `tenant_products`; activating it sets `activated_at` and the trade price for the chosen pack like any activation; (2) refuse it (it stays inactive).
Status: answered 2026-12-12 by the owner: option 1.

## Q-122 Q-111: Protecting the owner account
Question: nothing stops the owner disabling themselves or changing their own role, which could leave a store with no owner who can log in.
Options seen: (1) a user cannot disable themselves or change their own role, and the last enabled owner of a tenant cannot be disabled or given another role; (2) no protection.
Status: answered 2026-12-12 by the owner: option 1.

## Q-123 Slice 8: A catalog test compares GTINs as array keys
Question: `test_STK_7_catalog_import_is_idempotent_and_reports_bad_rows` compares `keyBy('gtin')` keys with `assertSame`; PHP turns numeric-string keys into integers, so it can never pass.
Status: answered by arbiter 2026-12-12, pending owner review. The test is wrong (a PHP mechanic, no rule; `packs.gtin` is text). Compare the GTIN values as strings. Fixed as "Slice 8 tests (fix 2)".

## Q-124 Q-114, Q-093: Activating a product that is already active
Question: the products screen and the store CSV offer "Activate" on an active product; as built, it replaces the trade price for the chosen pack (a manual trade price edit). Invoices already update the trade price (Q-093).
Options seen: (1) keep it: re-activating sets a new trade price and keeps the first `activated_at`; (2) refuse it for an active product.
Status: open, not blocking (review round 1, slice 8). Built as option 1. Recommended: option 1.

## Q-125 Q-115: A cashier or QP promoted to manager or owner keeps their PIN
Question: a PIN set on the screen for a cashier or QP stays after the user becomes a manager or owner, though manager and owner PINs should come only from `users:set-pin` (Q-115), and the screen can no longer clear it.
Options seen: (1) changing a user's role to manager or owner clears the PIN; (2) keep it (as built).
Status: open, not blocking (review round 1, slice 8). Recommended: option 1.


## Q-126 POS screens slice: scope
Question: the approved POS mockup (design canvas "Locked: POS design v2") shows screens the code already supports (sale, lock, shift, sync, settings, today's sales, bills and reprint) and screens that need new documents or endpoints (customers with khata payments, returns, prescriptions, stock, recalls). What does the POS screens slice build?
Options seen: (1) the supported screens now; the others in their own later slices, hidden from the menu until built; (2) everything in one slice.
Status: answered 2026-12-13 by the owner: option 1.

## Q-127 PRM-2, Q-007: A discount on the whole bill
Question: the mockup takes one discount for the whole bill (Rs or %). The sale contract keeps `discount_paisa` per line, and PRM-2 needs a manager above the store's limit.
Options seen: (1) typed once and spread across the lines in proportion, so the per-line contract stays; above the limit a manager is needed (PRM-2); (2) a later slice.
Status: answered 2026-12-13 by the owner: option 1, with these details (approved by the owner 2026-12-13): each line gets `floor(discount x line amount / subtotal)`, leftover paisa go one each to the largest lines; the limit is a new store setting `max_discount_percent` (whole percent, default 0, owner sets it on the store screen); a discount above it is refused on the counter until the manager-approval flow is built (Q-007 approvals are online and not built yet).

## Q-128 ACC-1, Q-008, Q-069: One customer per phone number, and a name on the bill
Question: the owner wants one khata account per phone number, and a different name printed on a bill (a family member buying on the account). Today the phone is optional and not unique, `create_customer` always makes a new customer, and the sale contract has no bill name.
Status: answered 2026-12-13 by the owner: build it for the pilot, with these details (approved by the owner 2026-12-13): phone stored as digits only and unique per tenant when present (existing duplicates must be merged by hand before the migration runs; the migration lists them and stops); the counter looks the phone up before creating; a customer created offline whose phone already exists on the server posts against that existing customer; the sale contract gets an optional `bill_name` (text, at most 80 characters), printed on the receipt and stored on the sale. This changes `sale.schema.json` and `core-tables.md`.

## Q-129 Promo codes
Question: the owner wants promo codes at the counter. They are not in the design.
Status: answered 2026-12-13 by the owner: build it for the pilot, with these details (approved by the owner 2026-12-13): the owner or a manager creates codes in the back office (code, percent off, cap in rupees, valid from and to, active); devices get them in `/sync/state` and apply them offline; the promo amount is added to the bill discount and spread like Q-127; the sale gets an optional `promo_code`; a promo does not count against the store discount limit; no per-customer use limits. This adds a table, a `/sync/state` section and a sale contract field.

## Q-130 Urdu at the counter
Question: the owner wants the POS in Urdu as well as English. Language is not in the design.
Status: answered 2026-12-13 by the owner: build it for the pilot, with these details (approved by the owner 2026-12-13): POS screens only, chosen per counter in settings; right-to-left layout in Urdu; medicine names, numbers and receipts stay in English; Claude drafts the Urdu text and the owner checks it before the pilot.

## Q-131 PRM-1: Cashiers editing their own name and photo
Question: the owner wants each user to change their display name and photo from the POS. Today users are managed only in the back office (slice 8).
Status: answered 2026-12-13 by the owner: build it for the pilot, with these details (approved by the owner 2026-12-13): changing the name is online only and needs the user's PIN; the new name reaches other counters through `/sync/state` `cashiers`; the photo is a square image up to 200 KB stored on the server and sent with `cashiers`; role and PIN stay back-office only. This adds a POS endpoint and a column for the photo.

## Q-132 PRM-2, Q-127, SYN-5: Where the discount limit goes in /sync/state
Question: Q-127 sends `max_discount_percent` in `/sync/state`, but `sync-api.yaml` has no field for it.
Options seen: (1) a top-level integer on every StateResponse, full or incremental, like `lease_public_key`; (2) an entry inside `changes`, with its own change tracking.
Status: answered 2026-12-13 by the owner: option 1. `sync-api.yaml` amended.

## Q-133 Slice 9: Earlier sale screen tests and the new design
Question: the approved design replaces the sale screen's controls (one card per product, a quantity per line, a payment method group, Pay, the customer picker). Tests from slices 4, 6, 6b and 7 drive the old controls (`test_SYN_2_sale_screen_shows_receipt_only_after_save_confirmed`, `test_SYN_2_sale_screen_totals_are_integer_paisa`, `test_SAF_2_line_amount_rounds_down`, the ACC-4 split tenders test, both SYN-1 tests in `SaleScreen.test.tsx`, and the SYN-4 lapsed lease banner test).
Options seen: (1) rewrite them for the new controls, checking the same rules; (2) keep both sets of controls.
Status: answered 2026-12-13 by the owner: option 1.

## Q-134 ACC-4: Split payments in the new design
Question: ACC-4 allows several tenders on one bill; the design picks one payment method per bill.
Options seen: (1) one method by default as designed, and a "Split payment" link that adds another method with its own amount; (2) one method only.
Status: answered 2026-12-13 by the owner: option 1.

## Q-135 SYN-2: Choosing the journal folder
Question: the POS settings ask for the journal folder as typed text; the owner cannot pick a folder.
Options seen: (1) a "Choose folder" button using Tauri's official dialog plugin (`tauri-plugin-dialog`, a new dependency inside the fixed stack); (2) keep the typed path with an explanation.
Status: answered 2026-12-14 by the owner: option 1. The folder still goes through the existing `set_journal_folder` command and its checks.

## Q-136 CAT-1: Medicines shown on the counter, and the form icon
Question: the counter should open on the store's regular medicines, and product cards should show the dosage form.
Answer (owner, 2026-12-14): an owner or manager turns on "Show on counter" per product for their branch in the back office (`tenant_products.pinned_at`; any number; first come, first served). `/sync/state` sends `pinned_at` and the concept's `form` on each product. With no search typed, the counter shows pinned products first (oldest `pinned_at` first), then the rest by name, up to a per-counter "Medicines on screen" number in the POS settings (default 24); the product panel scrolls. A search lists all matches. Added to slice 9 at the owner's request.
Details (orchestrator, 2026-12-14, within the owner's answer): a pin change is re-sent through the existing change tracking, a `change_xid` on `tenant_products` set by the same trigger pattern as `products` (Q-054); "Medicines on screen" is stored on the counter like its other POS settings and changed by the same people who may change them (`may_change_settings`).
Status: answered 2026-12-14 by the owner.

## Q-137 Slice 9: Right side of the Bills and Shift screens
Question: the Bills and Shift screens leave the right side empty.
Answer (owner, 2026-12-14): Bills shows the selected bill (lines, discount, tenders, total) with Reprint; Shift shows today's sales by payment method, pay-outs and the cash expected in the drawer, from local documents.
Status: answered 2026-12-14 by the owner.

## Q-138 ACC-4: Change on a split payment
Question: with Received 1000 and a split of cash 85 and JazzCash 500 on a 585 bill, the counter showed change of 1000.
Answer: change is Received minus the cash part of the bill only (here 1000 − 85 = 915); Received below the cash part is refused. A bug fix inside ACC-4 and Q-134, no rule change.
The Received field shows whenever any payment on the bill is cash, not only when cash is the first method.
Status: answered 2026-12-14 (bug fix).

## Q-139 Slice 9: Screen tweaks after trying the app
Answer (owner, 2026-12-14, after using the app on the Mac): the lock screen lists the counter's staff as cards (name from the email until slice 13) with the PIN as six boxes and a number pad; a Log out button sits in the top bar (log out and lock both lock the counter, SYN-7); popovers open under their button and close on an outside click or Esc; dialogs close on a backdrop click or Esc. UI only; no rule change.
Status: answered 2026-12-14 by the owner.

## Q-140 SYN-2, Q-077: Journal folder on the counter's own disk
Question: the shell refuses a journal folder on the database's volume (Q-077), so on a Mac with no USB stick the owner cannot set one; the owner asked about Google Drive.
Options seen: (1) accept any folder, including a Google Drive for desktop folder (the journal is sealed, so a cloud copy is safe), with a warning banner when it is on the database's volume; (2) keep the refusal; (3) built-in Google Drive upload (sign-in, API, new dependency).
Status: answered 2026-12-14 by the owner: option 1. SYN-2 in docs/rules/syn.md amended. A same-volume folder is written to as usual and reports `journal_status` `ok` (no contract change); the counter shows a non-blocking banner saying the journal is on the same disk. The server sync stays the off-site copy.

## Q-141 ACC-4, Q-134, Q-138: Split payment controls
Question: on the counter an added payment cannot be removed, cash can be chosen twice, and payments larger than the bill left the first method with a negative share, so the change showed negative.
Answer (orchestrator, 2026-12-14, within ACC-4 and Q-134; owner asked for a fix): each added payment has a Remove button; each method appears once on a bill (a method already used is disabled in the other selects, including the first method); the first method takes the rest, and added payments that reach or pass the bill total are refused ("payments add up to more than the bill"); Received belongs to the one cash payment, change = Received − that cash amount, never negative (Received below it is refused, Q-138).
Status: answered 2026-12-14; owner to confirm on the Mac.

## Q-142 Slice 9: More screen tweaks after trying the app
Answer (owner, 2026-12-14): the Bills and Shift screens fill the full width; Log out is an icon-only button at the bottom of the left menu (as in the design) that locks the counter, and the top-bar Log out button goes; a product already on the bill keeps a highlighted border on its card. Amends Q-139.
Status: answered 2026-12-14 by the owner.

## Q-143 SYN-5, SYN-7, slice 9: Owner's third round on the Mac
Answers (owner, 2026-12-14, with the orchestrator's details where the owner left the how open):
- Sync runs by itself: right after each saved sale, pay-out or shift close, and every 60 seconds while the counter is open; a failed or offline attempt is silent and retried next time (the sync popover shows the last error). "Sync now" stays. Screens that list documents (Bills) refresh after every sync.
- The device signing key is read from the system key store once per app start and kept in memory, so a sale does not ask the Mac Keychain each time (SYN-7).
- After a sale the counter goes straight to a new bill: no "Next customer" button. Messages (bill saved, printing failed, refusals) show as short toasts at the top of the bill panel that hide after a few seconds; errors stay until closed. This replaces the design's "Bill saved" box.
- The "journal on this computer's own disk" warning moves from the main screen into the sync popover (Journal backup row in the warning colour); the main screen keeps banners only for a missing or failing journal.
- An added payment is removed with an icon button beside its amount (label "Remove payment"), not a button under it.
- POS settings show the chosen journal folder with a "Change" button; "Choose folder" only when none is set.
- From the design, still missing and now built: the shortcut chips in the search bar (F2 search, F4 customer, F9 lock, F12 pay) working as shortcuts; today's total on the top bar's sales button; the shift and branch labels in the top bar; the sync popover rows (bills waiting, last sync, prices and customers, journal backup, licence valid to).
Status: answered 2026-12-14 by the owner.

## Q-144 Slice 9: Matching the locked design
Answer (owner, 2026-12-14): the POS screens must match the locked design (docs/design/pos/*.dc.html) element by element; docs/design/pos/checklist.md lists every element. The PIN shows six round dots, as designed (replaces the boxes in Q-139). The language button and My profile appear now, as in the design, disabled with "coming soon" until slices 12 and 13.
Status: answered 2026-12-14 by the owner.

## Q-145 SYN-8, Q-144: Bills "Today" and the opening float
Answer (owner, 2026-12-14, after the arbiter escalated both): the Bills filters Today, Yesterday and This week use the business date (the open shift's business date, or the last shift's when none is open), so a bill after midnight stays with its shift. The opening float is typed in whole rupees with an "Rs" prefix, like Cash counted and pay-outs (converted to paisa as rupees × 100). Cash counted also takes whole rupees, as in Shift.dc.html (arbiter, 2026-12-14, under Q-144).
Status: answered 2026-12-14 by the owner.

## Q-146 Q-144, Q-137: design gaps found in review round 6
Answer (owner, 2026-12-14):
1. Store name: add `tenants.name` (text, not null, set by `tenants:create`, editable by the owner on the back-office store screen; column `UPDATE` for the application role), sent at the top level of `/sync/state` as `store_name`, and shown as designed: "<store name> · <counter>" in the top bar's BRANCH label and the store name on the lock screen.
2. Pack names ("Strip of 10", "Tablet / Strip / Box", "= 20 tablets"): a later catalogue slice. Until then the POS keeps "Pack of N" and "Unit".
3. Open shift: as designed. Takings by payment and expected cash show only after the shift closes, so the cashier counts blind. This replaces Q-137 for the Shift screen.
4. "Close shift and print summary": the POS prints the shift summary on the receipt printer when the shift closes (opening float, takings by payment, pay-outs, expected, counted, variance), using the existing printer code; a print failure does not undo the closing and is shown as a toast.
5. Stock on the medicine card: the design's cards show none, so the checklist line was wrong and is corrected (the design wins, Q-144).
Status: answered 2026-12-14 by the owner.

## Q-147 Q-146: Pack and unit names, and the next slice
Answer (owner, 2026-12-14): the pack name ("Strip", "Box", "Bottle") is a new nullable `pack_name` column on catalogue packs, filled by the CSV import; a blank name keeps "Pack of N". The single-unit name comes from the linked concept's form (Tablet, Capsule, ml for liquids and so on, a fixed map in the POS); unlinked products keep "Unit"; no new column for it. Slice 10 builds Q-128 (one customer per phone, bill name), Q-129 (promo codes), Q-130 (Urdu), Q-131 (own name and photo) and these pack and unit names together, in one branch and one PR, after PR #14 is merged.
Status: answered 2026-12-14 by the owner.

## Q-148 Rule IDs for slice 10 tests
Question (arbiter ESCALATE, 2026-12-14): no rule covers Urdu (Q-130), pack and unit names (Q-147) or users editing their own name and photo (Q-131), and every test must be named by a rule ID.
Answer (owner, 2026-12-14): add LOC-1 (counter language) in `docs/rules/loc.md`, with its traceability row; pack and unit names are tested under CAT-1; own name and photo under PRM-1, which becomes `required` for that part only. The Customers screen and khata payments are not in slice 10; they come in their own slice with their own document type.
Status: answered 2026-12-14 by the owner.

## Q-149 Q-128, Q-131, Q-147: slice 10 design gaps (arbiter ESCALATE)
Questions (arbiter ESCALATE, 2026-12-14): (1) a customer created offline whose phone already exists on the server never arrives in `credit_limits` with its `client_uuid`, so the device cannot link it; (2) the designed My profile dialog has no PIN field, though Q-131 needs the PIN, and its hint says "shown on this counter"; (3) whether the POS crops a picked photo to a square of at most 200 KB or refuses it; (4) the promo error names the sample code PILOT10; (5) Q-147's unit word map names only a few forms.
Answer (owner, 2026-12-14):
1. The device also links its local customer to the `credit_limits` item with the same digits-only phone, and sends kind `existing` from then on (note added to `CreditLimitItem.client_uuid` in `sync-api.yaml`).
2. Save in My profile opens the existing six-dot PIN pad and sends the PIN with the profile; the hint reads "JPG or PNG, shown on every counter".
3. The POS crops the centre to a square and re-compresses it to at most 204800 bytes before sending.
4. One message for every bad code: "That code is not valid."
5. Unit word map (concept `form`, case-insensitive): tablet → Tablet, capsule → Capsule, syrup / suspension / drops → ml (no plural: "= 60 ml"), sachet → Sachet, inhaler → Inhaler, anything else → Unit; plurals add "s" except ml. The owner checks it with the Urdu text before the pilot.
Status: answered 2026-12-14 by the owner.

## Q-150 Slice 10 details settled from the docs
Answers (arbiter, 2026-12-14): `bill_name` and `promo_code` live only in the sale's signed bytes (`inbox.raw_bytes`), added to sale version 1 in place (like Q-043); the phone is stored by stripping non-digits only (no +92 rewriting); a sale whose `promo_code` is unknown, inactive or out of date at posting posts as sent with no flag; the values in e95cb8d are confirmed (code `^[A-Z0-9]{1,20}$`, upper-cased and trimmed on the counter; cap above 0; tenant-wide codes; name 1 to 80 characters; photo `bytea` at most 204800 bytes, JPEG or PNG, base64url in `cashiers`; 429 on repeated wrong PINs; cashier name falls back to email); the promo is `min(cap, intdiv((subtotal − bill discount) × percent, 100))`, spread with the bill discount as Q-127, and the store limit checks the manual discount only; `valid_from` and `valid_to` are inclusive dates checked against the bill's business date; the picker searches by phone from 4 digits (digits contained), by name from 2 letters, and offers a new customer only from 10 digits; in Urdu digits stay Western, amounts keep "Rs", toasts are in Urdu, receipts stay English, labels "English", "اردو (Urdu)", "EN", "اردو" as designed; only owners and managers write promo codes, the code text never changes and codes are never deleted.
Status: answered by arbiter 2026-12-14, pending owner review.

## Q-151 ACC-4, Q-138, Q-141: Change on a split payment
Question (owner, after trying slice 10, 2026-12-14): with split payments the counter still asks for Received and works out change from it, which shows the wrong change (Rs 1000 instead of Rs 300 for a Rs 700 bill paid Rs 500 by card and Rs 500 in cash with Rs 1000 received), and payments that add up to more than the bill show no change at all.
Answer (owner, 2026-12-14): with split payments Received is hidden and not used. When the payments add up to more than the bill, the difference is shown as Change and given back out of the cash payment, so the cash tender sent is the cash paid less the change; when no cash payment covers the change, the bill is refused ("The payments add up to more than the bill. Change can only be given from a cash payment."). Payments exactly equal to the bill go through, the first method then taking nothing. Without split payments nothing changes (Received and change as Q-138). This replaces the cash-part rule of Q-138 and the refusal of payments that reach or pass the bill in Q-141 for split payments.
Status: answered 2026-12-14 by the owner.

## Q-152 ACC-1, Q-128: Format of a new customer's phone
Question (owner, 2026-12-14): a phone number should be digits only and in the standard mobile format.
Answer (owner, 2026-12-14): the counter creates a customer only for a Pakistani mobile number, 11 digits starting 03 ("0300 1234567"); for 10 digits or more in another format the picker shows "Enter a mobile number of 11 digits starting with 03, e.g. 0300 1234567." and offers no new customer. Searching existing customers is unchanged (phone digits contained, or name). The server and contracts keep "digits only" (Q-128): customers already stored with another format stay as they are.
Status: answered 2026-12-14 by the owner.

## Q-153 ACC-4, Q-141, Q-151: Received and cash on a split payment
Question (owner, 2026-12-14): with split payments the Received box disappears (Q-151), and cash cannot be added as a split payment when the first payment is cash, though customers often pay a small part in cash and the rest by card.
Answer (owner, 2026-12-14): with split payments Received stays on screen, shows 0 and is disabled. Cash can always be added as a payment; when the first payment is cash too, the first takes the rest as before and the two cash amounts go out as one cash tender. Every other method is still used once per bill (Q-141). Change on split payments stays as Q-151.
Status: answered 2026-12-14 by the owner.

## Q-154 ACC-4, Q-151, Q-153: The bill summary rows
Question (owner, 2026-12-14): with split payments the summary shows no Still to pay, and Received does not look disabled.
Answer (owner, 2026-12-14): the summary always shows Subtotal, Still to pay and Change, in every payment mode (the discount, promo, khata and "Paid by" rows still show when they apply). Still to pay is the cash still to collect (the bill's cash part less Received; with split payments, the rest the first payment takes when it is cash; otherwise 0); Change is what goes back to the customer (Received above the cash part, or the payments above the bill, Q-151), never negative. With split payments the Received box is greyed out.
Status: answered 2026-12-14 by the owner.

## Q-155 Q-146, Shift.dc.html: Quieter shift screen
Question (owner, 2026-12-14): the shift screen has too many prominent, very rounded controls.
Answer (owner, 2026-12-14): on the shift screen the Cash counted and Opening float inputs get a plain grey border (no purple), the Close shift and Open shift buttons are smaller (44 px, less rounded), the pay-out Reason is a drop-down instead of a grid of buttons, and Record pay-out is a small outlined button. Wording, fields and behaviour are unchanged. This changes the look of Shift.dc.html for these controls.
Status: answered 2026-12-14 by the owner.

## Q-156 Q-155: Shift screen, reason picker and button place
Question (owner, 2026-12-14): the native drop-down for the pay-out reason looks out of place, and the Close shift button sits far down the card on a big screen.
Answer (owner, 2026-12-14): the reason is a drop-down drawn in the app's own style (a button like the other inputs, with a list below it), not the native one. "Close shift and print summary" sits beside the Cash counted input, and "Open shift" beside the Opening float, at the same height; the card still fills the panel.
Status: answered 2026-12-14 by the owner.

## Q-157 D1, Q-126, Q-007, PRM-2: What the counter does, what the web does, and the order of the remaining slices
Question (owner and Claude, after slice 10, 2026-12-14): the approved POS design has more counter screens (Customers, Returns, Stock, Prescriptions, Recalls); building them all in the desktop app would duplicate the back office. Also: should a manager PIN approve a discount above the store limit at the counter?
Answer (owner, 2026-12-14):
1. The desktop POS stays minimal: it does only what must happen at the counter, offline if needed. Besides what is built (sale, customer picker and khata sales, split payments, discount and promo, shift and pay-outs, bills and reprint, today's sales, lock, profile, language, sync status) it gains: khata payments taken at the counter; customer returns and exchanges against a bill (and voids, RET-3); prescription and controlled-medicine capture inside the sale; blocking of expired and recalled batches at the sale (no screen). There is no browser POS (deferred.md).
2. Everything else is on the web back office, reusing the approved designs as the look: customer list, limits and statements; stock, purchases and distributor returns; recalls, prescription records and the controlled register; reports, users, permissions and audit. The Stock, Prescriptions and Recalls POS mockups become web screens; the POS Customers screen shrinks to taking a payment. This replaces Q-126 for those screens.
3. No manager PIN approval at the counter: a discount above the store limit stays refused (Q-127); managers create promo codes instead (Q-129). To be reconsidered only if a pilot asks.
4. Order: slice 11 = counter error handling (fields at fault turn red with a message, error toasts hide by themselves) together with customers and khata payments; then returns; then the web back-office slices; then the prescription module.
5. From slice 11 Claude builds directly in the main session (no separate test-writer, implementer, arbiter or reviewer agents), still test-first with rule-ID test names, contracts before code, one branch per slice, small commits, and the owner tests on the dev server before Claude pushes and opens the PR.
Status: answered 2026-12-14 by the owner.

## Q-158 ACC-1, ACC-4, SYN-1, SYN-6, Q-148, Q-157: Khata payments, the Customers screens and counter error messages (slice 11)
Questions (Claude, 2026-12-14, before slice 11's tests): what happens when a customer pays more than their khata balance; what the counter's Customers screen shows; what the owner or manager can change on the web; which rule ID the counter error handling is tested under.
Answer (owner, 2026-12-14):
1. Overpayment: the counter refuses a khata payment above the balance it shows (the posted balance from `credit_limits`, plus this counter's udhaar not yet posted, less its khata payments not yet posted): "The payment is more than the khata balance (Rs X)." The server posts whatever arrives as sent; a balance can go below 0 only when two counters take a payment at the same time.
2. Counter Customers screen: as designed in Customers.dc.html, from the counter's own data: the three cards (Customers: the number of cached customers; Total on khata: the sum of their balances as shown; Near their limit: limit above 0 and balance at or above 90 % of it), search by phone or name, rows CUSTOMER, PHONE, KHATA, LIMIT, LAST BILL (this counter's latest bill for the customer, "—" when none), the right panel (balance, bar, "Limit Rs X · Rs Y left", "Also billed as" the latest other bill name on this counter's bills, "Take khata payment" with amount and Cash / Card / Transfer, Record payment, "Received Rs X. Receipt printed.", "See this customer's bills →" opening Bills filtered to the customer). Q-157's "shrinks to taking a payment" is replaced by this.
3. Web back office Customers (owner and manager): list (name, phone, khata, limit, last bill), a statement of khata movements with running balance, and editing of the credit limit, the name and the phone (a wrong phone must be correctable). The phone stays digits only and unique per store (Q-128); devices get the change in `credit_limits`. No payments on the web.
4. Counter error handling is tested under a new rule LOC-2 "Counter messages" in docs/rules/loc.md, with its traceability row.
Details taken by Claude where the owner left the how open (within ACC-1, ACC-4, SYN-1, SYN-6, Q-157):
- A new signed document type `khata_payment`, schema version 1 (khata_payment.schema.json): `cashier_user_id`, `customer_id` (server ID; only customers known to the server can pay, a customer created offline has no balance), `amount_paisa` at least 1, one `tender` (method cash, card, jazzcash, easypaisa or raast; a reference for non-cash, as a sale's tender; never udhaar). It can be taken offline (SYN-1 amended).
- Posting: one negative `khata_entries` row for the amount and one positive `tender_entries` row for the method, in the posting transaction (ACC-1). An unknown `customer_id` posts against the suspense customer with flag `UNKNOWN_CUSTOMER`, as a sale.
- `documents` gains nullable `customer_id`, set at posting for a sale with a customer and for a khata payment, so the web can show the last bill without decoding raw bytes. Earlier rows stay null.
- Shift closing schema version 3 adds `khata_payment_count` and `khata_payment_totals` (per method); expected cash = opening float + cash sale tenders + cash khata payments − pay-outs − refunds. Versions 1 and 2 still decode; `shift_closings` gains the two columns, null for earlier versions. The shift screen shows "Khata payments" in the closed shift's takings (SYN-6 amended).
- Receipt (English, Q-130): store name, "KHATA PAYMENT", receipt number, date and time, customer name and phone, amount, paid by (with reference), "Khata balance now Rs X" as the counter shows it after the payment, cashier.
- Khata payments are not listed on the Bills screen in this slice; the payment toast and printed receipt are the record at the counter. Returns are the next slice.
- Error handling (LOC-2): a refusal names the field at fault; that field gets a red border and a short message under it, and focus moves to it (Transaction ID, split amounts, Received, discount, promo, phone and name in the picker, PIN, cash counted, opening float, pay-out amount, khata payment amount and reference). Error toasts hide by themselves after 6 seconds, or as soon as the field at fault is edited; success toasts as today.
Status: answered 2026-12-14 by the owner (points 1 to 4); details by Claude, for the owner to check on the dev server.

## Q-159 Q-145, SYN-8: a shift left open over several days
Question (owner testing slice 11, 2026-12-15): the counter's "Today's sales" showed 7 bills under 13 Dec on 15 Dec. The shift opened on 13 Dec was never closed, so every bill since took its business date (SYN-8) and "today" is that shift's business date (Q-145). Options: (1) keep as designed: the cashier closes the shift each day; (2) as designed, plus a warning on the counter when the open shift's business date is not the PC's date ("This shift opened on 13 Dec. Close it and open today's shift."); (3) "Today's sales" counts the PC's calendar date instead of the business date.
Answer (owner, 2026-12-15): option 2. Bills keep their shift's business date and "today" stays the business date (Q-145). When a shift is open and its business date is earlier than the PC's date, the counter shows a warning on every screen: "This shift opened on 13 Dec. Close it and open today's shift.", with a button to the Shift screen. Selling is not blocked (SYN-8: a wrong clock never blocks selling).
Status: answered 2026-12-15 by the owner.

## Q-160 Q-158: customers created on the counter, on the Customers screen
Question (owner testing slice 11, 2026-12-15): a customer created at the counter is found by the sale screen at once, but the Customers screen listed only customers the server has sent, so a new customer was missing there until the bill reached the server and the next sync brought them back.
Answer (owner, 2026-12-15): the Customers screen also lists customers created on this counter that the server has not sent yet, by name with the others, marked "Waiting to sync". Their limit and balance are 0; their panel says "Waiting to sync. Khata payments can be taken after the next sync.", takes no payment and has no bills link. Once a `credit_limits` item links them (by client_uuid, or by phone under Q-149) they show once, as the server's customer.
Status: answered 2026-12-15 by the owner.

## Q-161 SYN-7: unlocking from the PIN screen
Question (owner testing slice 11, 2026-12-15): after typing the PIN the screen gives no sign that it is checking, so it looks stuck, and the cashier must still press Unlock.
Answer (owner, 2026-12-15): the 6th digit (the longest PIN, Q-079) tries to unlock without pressing Unlock, whether typed or from the keypad; shorter PINs still use Unlock or Enter. While the shell checks the PIN the Unlock button is disabled and shows a small spinner with "Unlocking…".
Status: answered 2026-12-15 by the owner.

## Q-162 RET-1, RET-2, RET-3, PRM-2, SYN-1, SYN-6, Q-157: Returns at the counter (slice 12)
Questions (Claude, 2026-12-15, before slice 12's tests). Recommended option first.
1. Scope. (a) This slice: returns and exchanges against a bill (RET-1), no-invoice returns (RET-2), cancelling an unsynced bill and voiding a synced one (RET-3), and a web Quarantine screen where a manager or owner releases returned stock to saleable or writes it off. Purchase returns and expiry credits (RET-4) go to the web stock and purchases slice (Q-157). (b) As (a) without no-invoice returns and voids. (c) As (a) with RET-4 too.
2. Manager PIN at the counter. RET-2 and Returns.dc.html have the manager approve a no-invoice return with their PIN on the counter; Q-157 point 3 refused manager PINs at the counter for discounts. (a) Allow a manager or owner PIN at the counter only for no-invoice returns and voids, never the cashier's own PIN (PRM-2); offline approvals are flagged `WEAK_APPROVAL` and listed for the owner. (b) No-invoice returns only on the web.
3. How a refund is paid. (a) A bill paid on udhaar first reduces that customer's khata, up to the bill's udhaar amount; the rest is refunded in cash. Card and wallet payments are refunded in cash too (no card reversals in R1). (b) Always cash.
4. Offline refund cap per shift (RET-1). (a) Rs 5,000 per shift while the counter is offline, set by the owner in the back office (store settings); online refunds are not capped. (b) Another amount.
5. Exchanges. (a) On the Returns screen, "Exchange" carries the return to the sale screen as a credit row ("Return of B1-W1-000118 − Rs X"); the new bill and the return are one document; the customer pays the difference or gets it back in cash. (b) A return and a new sale as two separate actions (contradicts RET-1's one document).
6. Void versus return. (a) Void (synced bill, online, manager PIN, reason, from the Bills screen) reverses the whole bill and the stock goes back to saleable, because the goods never left; a return sends stock to quarantine. Cancelling an unsynced bill on the same counter needs a reason only, no PIN, and stock goes back to saleable. (b) Voids also send stock to quarantine.
7. No-invoice returns. (a) Reason from a list (Wrong medicine, Damaged, Near expiry, Doctor changed, Other), refund at the product's current price for the units returned, stock into quarantine at current average cost. (b) No refund, khata credit only.
Details Claude proposes to take unless the owner objects: new doc types `return` (covers exchanges and no-invoice returns), `sale_cancel` and `sale_void`; refund per line = returned units × the line's paid amount per unit (after its share of the bill discount and promo), rounded down, the last return of a line getting the remainder, so refunds never exceed what was paid; devices receive the store's sale lines of the last 90 days with returned quantities in `/sync/state` so any counter can link any receipt offline; the server flags `DOUBLE_REFUND` when returns at two counters together exceed a line; shift closing version 4 carries real refunds and exchange cash; refund slip printed in English.
Answer (owner, 2026-12-15): (a) for questions 1 and 3 to 7, and the details. On question 2: approvals are not tied to a manager PIN. Every user has a role, and the role's permissions decide what they may approve (a return without a bill, a void, later a discount above the limit). The person with the permission approves with their own PIN, and an approval always needs the server online: the server checks the PIN and the permission and allows it or not. The tenant owner will set roles and permissions in the dashboard later; design for that, without building it now.
Details taken by Claude from the answer:
- Permissions are named in code (`approve_return_without_bill`, `void_bill`); for now owner and manager have both and cashier and qp have neither. Editing roles and permissions on the web is the permissions slice (PRM-1); branch-level roles stay deferred (deferred.md).
- New endpoint `POST /approvals`: the counter sends the action, the approver's user ID and PIN; the server checks the PIN (with the Q-131 rate limits), the permission and that the approver is not the cashier who started it (PRM-2), records the approval in a new `approvals` table and returns its ID. The document carries the approval ID and posting checks it again. Offline, these actions are refused with "This needs the server. Try again when online."
- RET-2's offline PIN approval is removed (rule edit below); flag `WEAK_APPROVAL` stays in flags.md unused. Discounts above the store limit stay refused (Q-127, Q-157 point 3) until the permissions slice.
- **Rule edit 2026-12-15** (owner's instruction): RET-2 in docs/rules/ret.md now reads "need a reason and the approval of a user whose role has that permission, given online with their PIN, and never add saleable stock directly."
Follow-up (Claude): may the approver be the same user who started the return or void (PRM-2 says someone else)?
Answer (owner, 2026-12-15): yes, the user's own PIN is fine when their role has the permission.
- The document is flagged `SELF_APPROVAL` when the approver is the user who started it, so it appears on the owner's exception report.
- **Rule edit 2026-12-15** (owner's instruction): PRM-2 in docs/rules/prm.md now reads "discounts above limit, overrides, no-invoice returns, voids, adjustments and quarantine release need the approval of a user whose role has that permission, given online with their PIN (Q-162). The approver may be the user who started the action; such approvals are flagged and appear on an exception report."
Status: answered 2026-12-15 by the owner (approvals by permission and online only; own PIN allowed); details by Claude.

## Q-163 RET-1: return window set by the store
Question (owner testing slice 12, 2026-12-15): "bills of the last 90 days can be returned" should be set by the tenant in the back office, not fixed. RET-1 fixes 90 days ("every device keeps 90 days of the store's sale lines").
Options (Claude). Recommended first.
(a) A store setting "Returns allowed within N days", 1 to 90, default 90, next to the offline refund cap in store settings. It is sent to the counters with the bills, and the counter refuses a return on an older bill with the same message as an unknown bill. Counters still keep 90 days of bills, so lowering the window needs no change on them. A window over 90 days would need counters to keep more bills, so it is not offered.
(b) The same, but up to 365 days. Counters then keep a year of the store's bill lines (more data on each PC and a larger first sync).
(c) Keep 90 days fixed.
Rule edit if (a) or (b): RET-1 "every device keeps 90 days" becomes "every device keeps the store's return window (at most 90 days)".
Answer (owner, 2026-12-15): (a).
- **Rule edit 2026-12-15** (owner's instruction): RET-1 now says the counter accepts a return only on a bill within the store's return window, 1 to 90 days, default 90, set by the owner; devices still keep 90 days of the store's sale lines.
- **Contract amendment**: `tenants.return_window_days` (smallint, 1 to 90, default 90; column `UPDATE` for the application role); `/sync/state` sends `return_window_days` on every response. A bill older than the window is not found at the counter ("No bill"), the same message as an unknown bill, naming the window. The server does not refuse or flag a return posted against an older bill (the window is the counter's check, as the offline refund cap).
Status: answered 2026-12-15 by the owner.

## Q-164 SYN-3: receipt number prefix set by the store
Question (owner testing slice 12, 2026-12-15): receipt numbers print as `B1-W1-E1-000012` (branch, counter, install epoch, sequence; SYN-3). The owner would like the store to set part of it per branch in the back office, with a default.
Options (Claude). Recommended first.
(a) The owner may rename the branch code (today `B1`), 1 to 6 letters or digits, unique in the store, in the back office. Default stays `B1`. The counter part (`W1`), the install epoch (`E1`) and the 6-digit sequence stay as they are, because they are what keeps every number unique (SYN-3). The new code reaches the counters on their next sync and applies to new receipts only; old receipts keep their numbers and can still be found and returned.
(b) As (a), and the counter code (`W1`) can be renamed too, unique per branch.
(c) A free receipt format (template). Not recommended: a format that drops the counter or epoch can repeat numbers after a restore.
Multi-branch stays deferred (docs/deferred.md); with one branch, (a) is one code per store.
Answer (owner, 2026-12-15): (a).
- **Rule edit 2026-12-15** (owner's instruction): SYN-3 now says the owner may rename the branch code (1 to 6 capital letters or digits, unique in the store); a counter uses the new code for receipts it makes after its next sync, and earlier receipts keep their numbers.
- **Contract amendment**: the application role gets `UPDATE (code)` on `branches`; the owner renames the store's branch on the store screen (a store with more than one branch is refused, multi-branch being deferred); `/sync/state` sends `branch_code` on every response and the counter keeps it in its identity. Codes are stored in capitals; "dha" is saved as "DHA".
Status: answered 2026-12-15 by the owner.

## Q-165 RET-1, RET-3, SYN-5: returns and exchanges on the Bills screen and in today's totals
Question (owner testing slice 12, 2026-12-15): an exchange (one `return` document, Q-162) does not appear on the Bills screen, and the top bar's "today" bill count and takings ignore it and every refund. A bill that was returned against or exchanged shows nothing about it.
Options (Claude). Recommended first.
(a) The Bills screen lists returns, exchanges, cancellations and voids as rows of their own, each marked (Return, Exchange, Cancelled, Voided) with its signed total ("− Rs 145"). The right side of a bill shows a short history under its lines: "Return B1-W1-E1-000013 · 2 items · − Rs 145 · 15 Dec 14:20", "Exchanged on B1-W1-E1-000014", "Voided". It also shows the original bill on a return or exchange ("Against B1-W1-E1-000011"), each a link that opens that bill. This counter's own documents come from what it holds. Another counter's returns against this bill come from the store bills feed: returned units only, no receipt numbers.
The top bar's "today" figure becomes net: sales plus exchanges, less refunds. The bill count counts sales and exchanges. Underneath, a second line reads "Refunds − Rs X". The shift close already shows refunds (SYN-6).
(b) As (a), but the history shows only this counter's own documents. The bills feed stays as it is.
(c) Leave the Bills screen to sales only and add the history later.
Answer (owner, 2026-12-15): (a).
- The shell's `bills` list carries every sale, return, exchange, cancellation and void the counter holds, each with `kind` (`sale`, `return`, `exchange`, `cancel`, `void`), its signed total and `against_receipt_number` (the original bill) where it has one. `bill_detail` gives a bill's `history`: this counter's returns, exchanges, cancellations and voids against it (kind, receipt number, doc_id, time, units, signed amount), and one entry "returned at another counter" with the units the server reports beyond this counter's own. A return or exchange's detail shows its returned and new lines.
- `today_sales` becomes net: `total_paisa` is sales and exchanges less refunds, `bill_count` counts sales and exchanges, `refund_paisa` is what returns, cancellations and voids paid back, and tenders are net per method. The Today's sales dialog adds a Refunds row.
Status: answered 2026-12-15 by the owner.

## Q-166 RET-1: return figures on the Returns screen
Question (owner, 2026-12-15): should the Returns screen show figures, as the Customers screen does?
(a) Three tiles above the search: returns today (count), refunded today (cash and khata), exchanges today. All come from this counter's documents of the open shift's business date. Under them sit the day's returns, newest first, each opening its bill. Nothing is added to the server or the sync.
(b) Tiles only.
(c) No figures on the counter. Returns are reported on the web only.
Answer (owner, 2026-12-15): (a). Built from the same `bills` list, for the counter's business date.
Status: answered 2026-12-15 by the owner.

## Q-167 RET-1, ACC-2: returns report in the back office
Question (owner, 2026-12-15): the back office has the Quarantine screen (Q-162) but no returns report.
(a) In the next web slice (reports and reconciliation, ACC-2), a Returns report: a date range, then every return, exchange, void and cancellation with counter, cashier, approver, reason, refund (cash and khata) and flags (DOUBLE_REFUND, APPROVAL_MISSING, SELF_APPROVAL), plus totals by day and by cashier. Not built in slice 12.
(b) A simple list now in slice 12 (date range, document, counter, refund, flags), and the full report in the reports slice.
Answer (owner, 2026-12-15): (a). The returns report goes into the reports slice (ACC-2); nothing is built in slice 12.
Status: answered 2026-12-15 by the owner.

## Q-168 SYN-3, Q-164: receipt numbers shorter and without dashes
Question (owner, 2026-12-15): `B1-W1-E1-000013` is long, so it wraps on the counter. Could a receipt number be a date and a serial with no dashes, with a default and a per-branch setting?
Background: SYN-3 builds the number from branch, counter, install epoch and sequence so that two counters, or a restored PC, never print the same number while offline. A date and serial alone would repeat across counters ("15120001" on both W1 and W2), and a restore would reuse numbers, unless every counter took numbers from the server, which offline selling cannot do.
Options (Claude). Recommended first.
(a) Keep the number as it is in the data. On screens, show the short form where space is tight: "#000013" on the sale screen's exchange row (done) and on lists, with the full number on hover and on the receipt. Search accepts the short form for this counter's own bills ("13" or "000013" finds B1-W1-E1-000013).
(b) A printed format without dashes, `B1W1E1000013`, the same parts run together. It stays unique. Search accepts both forms.
(c) A date-based format, `{prefix}{YYMMDD}{counter}{serial}`, e.g. `DHA2612151013`: prefix (Q-164), date, counter number, then a serial that restarts each day per counter and install. It stays unique only while the counter number and the install epoch are kept inside it, so it is not much shorter. This is a SYN-3 rule change and a new receipt format version.
Rule edit needed for (b) or (c): SYN-3. (a) needs none.
Answer (owner, 2026-12-15): (a). Stored and printed numbers stay as SYN-3 has them. Screens show the short "#000013" where space is tight, with the full number on hover. `find_bill` also accepts a short number (digits only, leading zeros optional) for this counter's own bills, the latest install first.
Status: answered 2026-12-15 by the owner.

## Q-169 RET-1: a bill's link to its exchange
Question (owner, 2026-12-15): bill 14 (an exchange) can be returned, but nothing shows that it came from bill 11.
Covered by Q-165 (a): the exchange shows "Against B1-W1-E1-000011", and bill 11 shows "Exchanged on B1-W1-E1-000014". Answer here only if the owner wants it handled differently from Q-165.
Answer (owner, 2026-12-15): as Q-165 (a).
Status: answered 2026-12-15 by the owner.

## Q-170 Q-157: the web back-office slices, their scope and order
Question (Claude, 2026-12-15, before slice 13): Q-157 point 2 puts the rest on the web back office, and point 4 says "then the web back-office slices", but nothing splits them. Web Customers (list, limits, statements) is already built (slice 11, Q-158). Recall screens, prescription records and the controlled register need the prescription module (RX, SAF-3 to SAF-5, PRM-3, PRM-5), which comes after these.
Options (Claude). Recommended first.
(a) Three slices, in this order:
  - 13 Web stock, purchases and distributor returns: stock by product and batch in each state (STK-4), purchase returns and expiry credits (RET-4), the recall list with blocking of expired and recalled batches at the sale (SAF-1).
  - 14 Reports and reconciliation: daily sales, returns (Q-167) and khata reports by business date (ACC-5), nightly reconciliation (ACC-2).
  - 15 Users, permissions and audit: hash-chained audit log and its viewer (AUD-1), permission settings per role, support access shown to the owner (PRM-4).
(b) As (a), with reports last (after users, permissions and audit).
(c) One large web slice covering all of (a).
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-171 RET-4, STK-3, STK-4: how a purchase return is entered and credited (slice 13)
Question (Claude, 2026-12-15): RET-4 credits the distributor "at the billed rate" and puts the difference from average cost into `PURCHASE_RETURN_VARIANCE`, but nothing says where the rate comes from, which stock the units leave, or where the credit is kept. No distributor ledger exists (core-tables §20).
Options (Claude). Recommended first.
(a) Against a supplier invoice: the manager picks the supplier and one of its posted invoices, then returns lines from it. The rate is that line's billed rate per pack, and quantities are capped at what the invoice brought in less earlier returns. Units leave saleable stock (or a whole quarantine lot) at average cost. The credit is stored on the return; distributor balances come with the reports slice (ACC-2).
(b) Free lines: supplier, product, pack, packs and rate, with the rate prefilled from the supplier's latest invoice for that product and editable. Stock bought before go-live can be returned too. Otherwise as (a).
Answer (owner, 2026-12-15): free lines, in the same send-then-credit shape as Q-172: one return document to a distributor with a reason per line (saleable, expired, damaged, recall). The units go to with supplier at once; the distributor's credit is entered later, and only then is the supplier owed less. The credit is the total the distributor credited per line, entered by the user (bonus units and taxes such as advance income tax are often not credited at the billed rate). The suggested figure is the net rate after trade discount. When a batch is given, the quantity is capped at what that supplier delivered of that batch, less earlier returns. RET-4's wording changes to match (Q-171, Q-172).
Status: answered 2026-12-15 by the owner.

RET-4 wording (Claude, 2026-12-15; approved by the owner 2026-12-15):
- **RET-4 Returns to a distributor and their credits:** stock sent back to a distributor, with a reason per line (saleable, expired, damaged or recalled), leaves at average cost and is held as with supplier until the distributor credits it. Each line's credit is entered when the credit note arrives: the amount actually credited (suggested from the net billed rate after trade discount), with the credit note number and date. The supplier is owed less only from then. The difference between the credit and the cost held goes to purchase-return variance and keeps the line's reason. A credit of zero closes a rejected line as a full loss. Open lines are listed with their age and value. A line that names a batch cannot return more of it than that supplier delivered, less earlier returns.

## Q-172 RET-4, STK-4: expiry stock sent back and its credit (slice 13)
Question (Claude, 2026-12-15): RET-4 records expiry stock sent back as "with supplier" and posts the distributor's later credit as a purchase return. deferred.md forbids expiry-claim workflow states.
Options (Claude). Recommended first.
(a) Two documents only: "Send expired stock" moves the units from saleable (or a whole quarantine lot) to with supplier, holding their average cost. "Record credit" closes the whole consignment at once with the amount the distributor credited (zero if refused): the units leave with supplier, and the difference from the held cost goes to `PURCHASE_RETURN_VARIANCE`. No partial credits and no other states.
(b) As (a), but credits may arrive in parts, each closing some lines.
Answer (owner, 2026-12-15): (a), with three additions that add no stages. Credit is entered per line, because each company approves its claim separately, often months apart. A credit of zero closes a rejected line as a full loss. An open claims list shows each open line's age and value; the value stays in with supplier at cost until it is credited. Replacement stock instead of a credit is entered as a credit plus a normal purchase.
Status: answered 2026-12-15 by the owner.

## Q-173 SAF-1, RX-5, STK-2: recalls in slice 13
Question (Claude, 2026-12-15): Q-170 put recalls in slice 13. But the counter never captures a batch yet (no scan or pick, Q-061), stock balances are per product only (Q-013), and recall records are not in the contract (core-tables §20). Blocking a recalled batch at the sale can only work once batches are scanned or picked.
Options (Claude). Recommended first.
(a) Recall records on the web now. The owner or manager enters product, batch numbers and reason. `/sync/state` sends `recalled = true`, and the counter's lowest-MRP rule skips recalled and expired batches. "Pull from shelf" is a back-office document that moves units from saleable to quarantine. Records cannot be deleted (RX-5 retention). Blocking at a scanned or picked batch comes with batch capture in the prescription module (it also needs SAF-4 batches).
(b) Leave recalls to the prescription module, together with batch capture; slice 13 covers stock and distributor returns only.
Answer (owner, 2026-12-15): blocking waits for batch scanning (not the prescription module as such; if the two ship apart, recalls follow scanning). Slice 13 keeps a batch search on the Stock screen (who supplied a batch, when, how much, and what was returned) and the "recall" reason on returns to a distributor. No recall records and no promise of blocking.
Status: answered 2026-12-15 by the owner.

## Q-174 STK-2, STK-4: the web Stock screen and "presumed gone" (slice 13)
Question (Claude, 2026-12-15): Stock.dc.html lists MEDICINE, ON HAND, IN PACKS, BATCHES · NEAREST EXPIRY and STATUS. Its Receive and Count tabs already exist on the web (Quick receive, Counts). Nearest expiry should skip batches presumed gone, but STK-2's "plus a margin" has no value, and presumed gone has not been built.
Options (Claude). Recommended first.
(a) One row per product: saleable on hand, in packs, quarantine, with supplier, and nearest expiry among batches not presumed gone. Status is one of Out, Negative, Uncounted, or Expires within 90 days. A row opens the product's movements. Presumed gone uses a margin of 10 % of the batch's received units, and it is also sent to counters (`presumed_gone`, now always false).
(b) As (a) with no margin (0 units).
(c) As (a) without presumed gone: nearest expiry from every received batch not past its expiry.
Answer (owner, 2026-12-15): a margin, but worked back from stock on hand, not forward from sales. Current saleable stock is allocated to the latest receipts, newest first; older batches the allocation does not reach, beyond the margin, are presumed gone. The margin is 10 % of the batch's received units or a few units, whichever is larger. Known facts override the estimate: a return to a distributor that names a batch counts against that batch, and a user who checks the shelf can mark a batch as gone. The screen labels nearest expiry and presumed gone as estimated. Branch transfers must carry batch and expiry when they are built (deferred.md).
Status: answered 2026-12-15 by the owner.

## Q-175 STK-2, CAT-1, Q-174: batch, expiry and printed MRP at receiving (slice 13)
Question (Claude, 2026-12-15): no back-office screen records a batch. Supplier invoice and quick-receive lines have a nullable `batch_id`, but nothing asks for a batch number, expiry or printed MRP, so the `batches` table stays empty. The batch search (Q-173), presumed gone and nearest expiry (Q-174), and the counter's lowest-MRP rule all need it. `batches.printed_mrp_paisa` is required and is the authoritative MRP for the counter (SAF-2).
Options (Claude). Recommended first.
(a) Supplier invoice lines require batch number, expiry and printed MRP (distributor invoices print all three). Quick-receive lines ask for them but may leave them blank. Printed MRP is prefilled from the pack's reference MRP and can be edited. The same batch number and expiry for the same product reuse the batch row. Stock received earlier, and opening stock, stays without a batch and takes its share of the allocation (Q-174) without showing as a batch.
(b) As (a), but optional on invoices too.
Margin "a few units": one pack of the size received.
Answer (owner, 2026-12-15): (a), with these changes.
1. Batchless stock and price. Checked by Claude: the counter prices an unconfirmed batch at the lowest printed MRP among batches not presumed gone, and uses the pack's reference MRP only when the product has no batch at all (`pos.rs` `MRP_SQL`, `pack_mrp`; Q-060, Q-061). So the first batch received at Rs 120 would hide opening stock printed at Rs 100. Fix: while stock without a batch still holds a share of saleable stock on hand, the reference MRP takes part in the comparison. The server works this out from the allocation (Q-174, newest receipts first, with the margin; an uncounted product always keeps it) and sends it per product in `/sync/state`. Receiving never changes the reference MRP (the catalog's `packs` are read-only; checked).
2. Required, with a way out: each invoice line takes batch, expiry and MRP, or a deliberate "not printed".
3. One line can split its quantity over several batches.
4. Expiry is entered as month and year and means the end of that month. Warnings: already past, within 6 months, or more than 5 years away. Batch details can be corrected after posting through a correction record; the posted invoice is never changed (TXN-3).
5. MRP is prefilled from the product's last batch received, else the reference MRP. Warnings: differs from the last batch, or below the purchase rate per unit.
6. Quick-receive: MRP is required; batch and expiry are optional and can be added later (as point 4).
7. The Stock screen states the date from which expiry is known. A shelf check can add a batch (number, expiry, MRP, quantity seen), which the estimate places as the oldest stock, the mirror of "mark as gone".
Other answers: zero or negative stock on hand means every batch is gone, whatever the margin. Batch search shows the date batch records begin and falls back to the product's purchases by supplier and date. Returns store the credit note number and date. A shortfall keeps the line's reason, so the reports show expiry losses apart from rate differences; this needs no new posting-fact category, because the fact points to the line, which carries the reason.
Order: slice 13a (receiving with batches, together with the counter price fix in point 1, since batches would otherwise overcharge from the first receipt) ships first as its own PR. Slice 13b (Stock screen, batch search, returns to a distributor) follows.
Status: answered 2026-12-15 by the owner; the RET-4 wording in Q-171 approved by the owner 2026-12-15 and written to ret.md.

## Q-176 Q-175, STK-2, SAF-2, RET-4: conditions on slice 13a and additions to RET-4
Owner additions (2026-12-15), recorded:
1. Safe default: a counter keeps the reference MRP in the comparison unless the server has told it to drop it (`shelf_mrps.reference_counts` false), never the reverse. The counter prices from `shelf_mrps` only; a batch arriving alone never changes a price.
2. Batch entry at receiving stays off for a store until all its counters run the version with the fix (see the open question below).
3. Corrections (lot split and batch MRP) are in slice 13a. A corrected batch number that matches an existing batch of the product merges into it. A corrected MRP reaches counters as a receipt does (batch and `shelf_mrps` re-sent).
4. A quick-receive lot with an MRP enters the comparison at its own MRP and does not bring the reference MRP back.
5. Slice 13b: the Stock screen lists products priced below their newest batch, with the reason (old stock, uncounted, not printed); a shelf check can mark old stock as gone, as for a batch.
6. Slice 13b, shelf-check batches (replaces "the oldest"): a batch added at a shelf check stays live until sales since the sighting pass the quantity seen plus the margin, or stock reaches zero. It carries its printed MRP and relabels existing stock; it adds nothing to stock on hand.
7. Expiry warnings stay warnings, never blocks.

RET-4 additions (Claude's first wording, replaced by the owner's, see the answer):
- "No line returns more than is on the shelf in the state it leaves (saleable, or the quarantine lot)."
- "An open line can be cancelled, which puts its units back in the state they left at the cost held."
- "The credit and the cost held are on the store's cost basis (ACC-3): an unregistered retailer's include purchase tax, a registered retailer's exclude recoverable input tax. The suggested credit is the line's receipt cost (billed amount after trade discount, plus non-recoverable tax) spread over billed plus bonus units, times the units returned."

Open question (Claude): the server does not know which version a counter runs; counters send no version and no table records it.
Options (Claude). Recommended first.
(a) Counters send their shell version on every sync request (a header); the server records it per device. The owner's store screen gets a "Batches at receiving" switch, which can be turned on only when every active counter of the branch has reported the fixed version or later. Until then receiving forms do not ask for batches.
(b) The same switch, turned on by the owner by hand with a note to update every counter first; no version check.
Answer (owner, 2026-12-15): (c), enforced at sync. Counters report at every `/sync/state` call. The server sends `batches` and `shelf_mrps` only to a device whose latest call reported that it has the price fix. Any other counter gets no batches and keeps pricing at the reference MRP, as before slice 13a. The store's "Batches at receiving" switch has no precondition; the Devices screen shows which counters are outdated. Two tills may show different prices until the old one updates; the old one charges what it charges today. Checked by Claude: `/sync/state` is built per device (`StateFeed::pull` gets the device's context), so it can filter. The price rule lives in the shell (Rust, `pos.rs`), not in the React POS, so the shell reports a plain capability, `shelf-mrp`, together with its version for the Devices screen. A device that gains the capability gets `batches` and `shelf_mrps` in full on its next pull, whatever its cursor; a device that stops reporting it stops receiving them.
RET-4 additions: the owner's wording (sentence 1 with the STK-4 states named, sentence 2 with part quantities, sentence 3 replaced), written to ret.md. "Net billed cost" replaces "net billed rate after trade discount" as the one term.
Status: answered 2026-12-15 by the owner.

## Q-177 RET-4, ACC-1, D9: where "the supplier is owed less" is kept (slice 13b)
Question (Claude, 2026-12-15): RET-4 says that once a credit is entered, the supplier is owed less by the credit note total. But no distributor ledger exists (core-tables §20 "distributor ledgers: their own slices"), and supplier payments are not recorded anywhere, so there is no balance to reduce.
Options (Claude). Recommended first.
(a) The credit is a document (credit note number, date, amount) stored with the return line. Distributor dues (invoices less credits, and later payments) are worked out from documents in the reports slice (14, ACC-2), where the distributor sub-ledger (D9) is built.
(b) A supplier ledger table now (invoices plus, credits minus) with a balance on the Suppliers screen. Without payments, that balance only ever grows.
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-178 RET-4, D10: tax in a credit note for a registered store (slice 13b)
Question (Claude, 2026-12-15): RET-4 says a registered retailer's variance excludes recoverable input tax, "which is recorded separately". The credit note total may include sales tax, but nothing says how the tax part is known.
Options (Claude). Recommended first.
(a) For a registered store, the credit form also asks "of which sales tax" (default 0). The tax part is posted as a negative `INPUT_TAX` fact, and the variance is (credit − tax) against the cost held. An unregistered store sees no tax field, and the whole credit is compared with the cost held.
(b) No tax field: the credit note total is always compared with the cost held, whatever the profile.
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-179 RET-4, STK-4, RET-1: part of a quarantine lot (slice 13b)
Question (Claude, 2026-12-15): RET-4 lets a line leave "a quarantine lot", and lets an open line be cancelled "in whole or for part". But a quarantine lot (`return_lines`) is released or written off whole (Q-162), and its units cannot be changed.
Options (Claude). Recommended first.
(a) A line from quarantine sends a whole lot. Cancelling it puts the whole lot back in quarantine as it was, and a credit closes it. Part quantities, both sent and cancelled, apply to lines from saleable stock only. RET-4 gains a note.
(b) Part of a lot: a lot records how many units went to the distributor; release, write-off and returns act on what is left; a part cancel adds the units back to the lot.
Answer (owner, 2026-12-15): (a). RET-4 gains the note.
Status: answered 2026-12-15 by the owner.

## Q-180 STK-2, Q-176: does a shelf-check batch take a share of stock on hand? (slice 13b)
Question (Claude, 2026-12-15): Q-176 point 6 says a batch seen at a shelf check "relabels existing stock" and adds nothing to on hand. It does not say whether those units push older lots out of the allocation.
Options (Claude). Recommended first.
(a) No share: the seen batch adds its MRP and expiry while it is live, and every other lot stays reached as before. It can only lower the counter's price, never raise it (the Q-176 safe default).
(b) Its seen quantity takes the newest share of on hand, so older lots may drop out and the price may rise.
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-181 ACC-5, SYN-8, Q-071: when a business day closes (slice 14)
Question (Claude, 2026-12-15): ACC-5 says daily reports close by business date and `LATE_DOCUMENT` marks a document whose business date "has already closed". Nothing closes a day yet, and a shift can stay open past midnight with its opening day's date (Q-071).
Options (Claude). Recommended first.
(a) The nightly job closes a business date for the branch once every shift that carries it has closed and its closing has posted, and at the latest on the second night after it (an open shift is then listed on the daily report). A document posted later with that date is flagged `LATE_DOCUMENT`. The daily report shows the day as at closing, and lists late documents below it with their own totals. New table `business_days` (branch, date, closed at, how).
(b) The owner or manager closes each day with a button on the daily report, allowed once its shifts are closed.
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-182 ACC-1, ACC-2, D9, Q-177: the distributor sub-ledger and payments to distributors (slice 14)
Question (Claude, 2026-12-15): ACC-2 checks distributor balances against their documents and Q-177 builds the distributor sub-ledger here, but no balance is kept and payments to distributors are not recorded anywhere.
Options (Claude). Recommended first.
(a) An insert-only `supplier_entries` sub-ledger with a `supplier_balances` projection, written in the posting transaction: a purchase invoice adds what it bills, a distributor's credit takes off its credit note amount, and a new back-office document `supplier_payment` (amount, date, method cash, bank or cheque, reference) takes off what was paid. Quick-receives owe nothing until their invoice. Existing invoices and credits are back-filled by the migration. A Suppliers dues report and statement per supplier.
(b) The same sub-ledger without payments for now (dues only fall by credits).
(c) No sub-ledger: a dues report worked out from documents, and reconciliation leaves distributors out.
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-183 ACC-2, STK-1, STK-3, Q-037: what the nightly stock value check compares (slice 14)
Question (Claude, 2026-12-15): ACC-2 checks "stock value against movements". Receipts write no posting fact (flags.md §3), so the stored value (`product_costs`) can only be checked by working it out again from the documents.
Options (Claude). Recommended first.
(a) Per product, re-run the costing method (`docs/worked-examples/costing.md`) over its documents in posting order and compare value and rate with `product_costs`; compare quantities per state with movements (today's `stock:recompute`, folded in); compare each open quarantine and with-supplier lot with the stock it holds. Report only, never correct (Q-037).
(b) Quantities per state only (as today), and value just listed on the stock report without a check.
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-184 AUD-1: which events the audit log records (slice 15)
Question (Claude, 2026-12-15): AUD-1 says each event records actor, reason, tenant, branch and before/after references, and refusals and conflicts are logged on a separate connection. Nothing says which commands are events. No audit table exists yet; hash conflicts go to `sync_conflicts` (Q-012).
Options (Claude). Recommended first.
(a) Every back-office command and every online counter command: sign-in and failed sign-in, users, roles, PINs, store settings, permission changes, approvals, back-office documents (purchases, counts, returns to a distributor, supplier payments and so on), reconciliation runs and support access. Before/after is the changed columns' old and new values, or the document id. Refusals (permission refused, wrong PIN, validation refused by a service) are written on a separate connection. Device documents are not audit events: the inbox hashes are chained instead, as AUD-1 says.
(b) Security events only: sign-ins, users, roles, PINs, permissions, store settings and support access.
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-185 AUD-1: the hash chain window and the owner's daily digest (slice 15)
Question (Claude, 2026-12-15): AUD-1 hash-chains "each closed time window" of audit rows and inbox hashes per tenant, and the day's digest appears in "the owner's daily summary email". No window length is set, and no daily summary email exists (mail goes to the log on dev).
Options (Claude). Recommended first.
(a) Hourly windows, chained by a scheduled job a few minutes after each hour. A new minimal daily email to each enabled owner at 07:00 (Asia/Karachi) with the previous day's digest and counts, through Laravel's mailer (log on dev, real SMTP set by Netrex in production). The Audit page shows each window's hash, re-checks the chain on demand, and lists the digest per day.
(b) As (a) but no email in this slice; the digest is shown only on the Audit page.
(c) Daily windows instead of hourly.
Answer (owner, 2026-12-15): daily windows and the email, both set per tenant. Read by Claude as: the chain always closes one window per day, in the nightly job; the owner sets the digest email on the store screen to daily (default), weekly (each day's digest listed) or off. Emails go to the tenant's enabled owners.
Status: answered 2026-12-15 by the owner.

## Q-186 PRM-1, PRM-2: permission settings per role (slice 15)
Question (Claude, 2026-12-15): Q-170 puts "permission settings per role" in this slice. Today the permissions are fixed in code (`App\Modules\Users\Permissions`, core-tables §19b) and many screens check `owner` or `manager` directly.
Options (Claude). Recommended first.
(a) A per-tenant `role_permissions` table. The owner ticks permissions for manager, qp and cashier on a Permissions page; the owner role always has every permission and cannot be edited. The list: approve returns without a bill, void bills, release quarantine, receiving and purchases, returns to a distributor, supplier payments, customers and limits, promo codes, reports, reconciliation, set PINs, device enrolment codes. Defaults are today's behaviour. Store settings, users and roles, permissions and support access stay owner-only. Each change is audited.
(b) Keep the permissions fixed in code; the Permissions page only shows the matrix.
Answer (owner, 2026-12-15): (a). No Laravel permissions package: a plain table and a PHP service in `App\Modules\Users` (no new dependency, CLAUDE.md).
Status: answered 2026-12-15 by the owner.

## Q-187 PRM-4: how support and super admin get in (slice 15)
Question (Claude, 2026-12-15): PRM-4 says support access is read-only by default, time-limited, logged and shown to the owner, and super admin cannot read business data outside audited support access. Neither role exists yet (Q-029 deferred them). Netrex works only through operator commands today.
Options (Claude). Recommended first.
(a) Netrex staff accounts in a global `staff_users` table (role support or super_admin), not tenant users. A staff user enters a tenant's back office only through a grant the owner gives on a Support access page: length (1 hour to 7 days), read-only unless the owner ticks "allow changes". Every staff sign-in, page view and change is audited and listed for the owner, who can end a grant early. Super admin manages staff accounts and tenants by operator commands and has no business-data screens.
(b) As (a), but support opens access itself with a command (`support:open --tenant --hours --reason`); the owner is shown it and can end it, but does not grant it.
Answer (owner, 2026-12-15): (a).
Status: answered 2026-12-15 by the owner.

## Q-188 AUD-1: who sees the audit log and who sets the digest (after slice 15)
Question (owner, 2026-12-15, on testing slice 15): Owner's words, condensed: the digest is a premium feature, not given to every tenant. Netrex decides which tenant gets the email and how often: every hour, daily or weekly. The audit log is for Netrex's internal use, to look into an issue and show it when needed, not something tenants see day to day.
Slice 15 as merged: the store owner sees Setup → Audit log and sets the digest (daily, weekly or off) on Store settings.
Change asked: move both to Netrex. The audit log page and the digest setting leave the owner's back office. Netrex sets the digest per tenant (off by default; hourly, daily or weekly) and reads the log and the chain.
Open points, to settle with the owner before building:
1. Hourly: is that only how often the email goes, or should the chain close every hour too? Today a window is one day.
2. Where Netrex works: operator commands (like `staff:create`), or a Netrex-only screen.
3. Whether the owner still sees support staff activity on the Support access page (PRM-4 says support access is shown to the owner).
Answer (owner, 2026-12-15, agreeing to Claude's counter-proposal):
1. No hourly. The chain stays one window per day.
2. The audit trail is for Netrex, not tenants: the owner's Audit log page goes. Until a super admin panel exists, Netrex uses operator commands: `audit:verify`, plus a command that lists one tenant's audit trail. The super admin Filament panel, with the audit trail screen, is its own later slice.
3. Super admin reads a tenant's audit trail only while that tenant's owner has a support grant open, and each viewing is itself audited (PRM-4: no business data outside audited support access).
4. The fingerprints still reach every tenant, so tampering by anyone, Netrex included, stays visible (AUD-1): a short weekly email with one line per day's fingerprint, sent to all tenants' owners.
5. Premium: Netrex turns on, per tenant, a daily or weekly activity summary (sales, refunds, voids and cancellations, discounts above the limit, wrong PINs and refused actions, back-office price and stock changes, new or disabled users, support sessions), with the fingerprint lines. Off by default; set by an operator command, not on Store settings.
6. Support activity shown to the owner: the grants only (when, which staff member, how long, whether changes were allowed, when it ended). The owner sees no page views and no changes. Everything support does under a grant stays in the audit trail and its fingerprints, for Netrex to investigate, and is shown to a tenant only when the tenant raises a dispute (owner, 2026-12-15, revising Claude's proposal that changes be listed).
Rule changes this needs: AUD-1 (the weekly fingerprint email for all; the premium summary) and PRM-4 ("shown to the owner" means the grants; super admin reads the audit trail only under a grant).
Status: answered 2026-12-15 by the owner. To be built on its own branch after PR #21 is merged, rules first.

## Q-189 SYN-5, REC-3: server-side records lost in a restore window (slice 17)
Question (outside review, 2026-12-20, raised by the owner): a restore loses the server's records from a window: about two minutes on the pgBackRest path (REC-3), up to 24 hours if the nightly dump is the fallback. SYN-5 covers bills the counters hold, and REC-3's restore report covers back-office entries, but not server-side records that counters then rely on:
- records that vanish: a device enrolled, a user, a product activation or a customer created in the window. Bills that name them reach a server that never heard of them;
- changes that silently undo: a device revoked, a PIN disabled, a support grant ended or a billing status changed in the window are reversed by the restore. Revocations are a security matter.
Options (Claude, from the review). Recommended first.
(a) After a `server_epoch` change, stage 2 parks a bill that names an unknown device, user, customer or product in the review queue and never rejects it. An unknown device is not trusted automatically: the store owner re-approves it with a new enrolment code bound to it, and the device keeps its key pair and sequence so its earlier bills still verify (a contract change: today each install generates a new key, core-tables §devices). The restore report lists the lost time window, every unknown device, user, customer and product that arrived, and the runbook has an explicit step "redo every revocation made in the window" (devices, PINs, users, support grants, billing status), taken from the audit fingerprints and the staff's own records.
(b) As (a), but unknown devices are trusted automatically if their signature checks against the key they send.
Answer (owner, 2026-12-20, taking the outside reviewer's recommendation): (a), with these changes; (b) is refused, because a device whose key the server has lost can only be checked against the key it presents, which proves it holds a key, not that it was ever enrolled, and a device revoked inside the window would be trusted again.
1. Unknown device: the server does not store its bills, in the review queue or anywhere else, because it cannot verify them. It answers "unknown device, re-enrol" and logs only the attempt (device ID, claimed store, time) for the restore report. After a `server_epoch` change the counter treats that answer as "re-enrolment needed", not as a fatal error: it keeps every bill and keeps selling. Once the owner re-approves it with a new enrolment code bound to it, keeping its key pair and sequence, it re-sends everything it holds (SYN-5). It cannot renew its lease until re-approved, so the report shows each unknown device's lease deadline.
2. Known device, lost record: a bill from a known device that names a user, product or customer lost in the window is authentic. Stage 2 parks it in the review queue and never rejects it. The owner clears it by re-creating the record with its original ID, so the server and the counter's copy agree again.
3. Reused IDs: server IDs come from identity sequences (`GENERATED ALWAYS AS IDENTITY`), which a restore rewinds, so a record created after the restore could take an ID a counter holds for a lost record and a bill would post against the wrong one with no error. The restore script advances every sequence by a large margin before the app reopens, and the drill tests it.
4. Window length: the rules do not state "about two minutes". The answer holds for a window of any length; the restore report states the actual window, the unknown-device attempts and their lease deadlines, and the runbook has the explicit step "redo every revocation made in the window" (devices, PINs, users, support grants, billing status).
Rule changes this needs: SYN-5 (unknown device after an epoch change), REC-3 (window of any length, the report's contents, sequences advanced), REC-4 (the drill covers both restore paths and the sequence check).
Status: answered 2026-12-20 by the owner. Built in slice 17, rules first.

## Q-190 STK-2, SAF-1: is a batch pick mandatory before the expiry block (slice 22a)
Question (outside review, 2026-12-20): SAF-1 blocks a batch confirmed expired or recalled, but STK-2 lets a loose sale take the open pack's batch, or charge the lowest MRP, without a scan. If the cashier skips the pick, an expired strip can still be sold.
Options (Claude). Recommended first.
(a) The counter asks for a scan or pick only when the product may have an expired or recalled batch on hand (one not yet presumed or confirmed gone, STK-2). Otherwise it keeps today's flow. The prompt cannot be skipped; "not in this list" records the sale with a flag for the owner's review.
(b) A scan or pick for every medicine line.
(c) Keep the pick optional; a skipped pick warns and flags the sale.
Answer (owner, 2026-12-20, taking the outside reviewer's recommendation): (a), with a different trigger. (b) is refused: most packs carry no scannable batch, so a pick on every line becomes "tap the first batch", slower sales and batch data that looks reliable but is not.
1. Trigger: the counter asks whenever the product has a received batch that is expired or within the store's margin of expiry and has not been confirmed gone by a shelf check, a return to the distributor or a write-off. The estimated batch quantity (STK-2) is ignored. The owner sets the margin.
2. Expiry date: a pack that prints only month and year expires at the end of that month (already how `batches.expiry` is stored, Q-175).
3. Receipt: lines sold after this question print their batch and expiry, so a wrong pick is visible to the customer.
4. Known blind spot, stated in the rule: opening stock entered without batches never triggers the question, so the block does not cover it.
Rule changes this needs: SAF-1 and STK-2.
Status: answered 2026-12-20 by the owner. Built in slice 22a, rules first.

## Q-191 REC-5: three more alerts (slice 16)
Question (outside review, 2026-12-20): add to REC-5's alerts: (1) the nightly reconciliation (ACC-2) found a difference, such as stock against movements or khata against its entries; (2) a counter whose lease ends within 3 days (SYN-4); (3) an external uptime check from outside the hosting provider. The reviewer approves all three; this changes REC-5, so it needs the owner.
Options (Claude). Recommended first.
(a) Add all three to REC-5.
(b) Leave REC-5 as written.
Answer (owner, 2026-12-20, approving the outside reviewer's recommendation): (a), all three, with these details:
1. Reconciliation: alert on product quantity and khata balances, which are hard rules; batch estimates are left out.
2. Leases: the lease is at most 14 days (SYN-4), so 3 days' warning leaves time to sync. The store sees the warning too, not only Netrex.
3. Uptime: the check runs outside the hosting provider and alerts through a channel that does not depend on the app server.
Rule change this needs: REC-5.
Status: answered 2026-12-20 by the owner. Built in slice 16, rules first.

## Q-192 ENG-1: a `not_yet` rule with no home fails the check (slice 21)
Question (outside review, 2026-12-20): `rules:check` only enforces rules marked `required`. Six rules (TXN-3, TXN-4, STK-5, STK-8, STK-9, ACC-3) sat at `not_yet` through 15 slices because no slice was planned for them. RX-3 is `not_yet` too, although it is deferred (D5; `deferred.md` lists QP duty tracking).
Options (Claude). Recommended first.
(a) Every `not_yet` entry in `registry.yml` carries a comment naming either its slice in `docs/slices.md` (`# slice 22b`) or `# deferred`. A new status `deferred` replaces `not_yet` for rules in `deferred.md` (RX-3, REC-6, ACC-6). `rules:check` fails on a `not_yet` rule whose named slice is not in `docs/slices.md`, or that names none. Built in slice 21.
(b) The same check as a pilot-gate checklist item, not in CI.
Answer (owner, 2026-12-20, taking the outside reviewer's recommendation): (a), in CI. A manual checklist is how the six rules were missed.
Status: answered 2026-12-20 by the owner. Built in slice 21.

## Q-193 PRM-4, AUD-1: staff identity on Netrex operator commands (slice 21)
Question (outside review, 2026-12-20): until the super admin panel (slice 23), Netrex works through artisan commands, which have no signed-in user. `audit:trail` already requires `--staff`, but `tenants:create`, `tenants:paid-through`, `tenant:activity-summary`, `devices:enrolment-code`, `catalog:import` and `users:set-pin` do not, so their audit entries name no person. Support grants are not affected: the store owner opens them (Q-187).
Options (Claude). Recommended first.
(a) Every operator command that changes a tenant requires `--staff=<email>` of an enabled staff user and writes the same audit entry, with `staff_user_id`, that the panel will write. The existing commands change in slice 21; slices 18 (linking queue) and 20 (billing status) build theirs that way.
(b) Leave the existing commands as they are; only new commands require it.
Answer (owner, 2026-12-20, taking the outside reviewer's recommendation): (a), with one addition: the `--staff` name is self-declared, so it is checked against enabled `staff_users` and the server login (the operating-system user running the command) is recorded with it in the audit entry. Each operator has their own login to the server.
Status: answered 2026-12-20 by the owner. Built in slice 21.

## Q-194 STK-5: the online half of negative stock (slice 21)
Question (Claude, slice 21 survey, 2026-12-21): STK-5 says that online, a sale beyond stock is refused unless a manager overrides or the store has sell-through on. None of it is built. The counter does not know on-hand stock, there is no sell-through setting and no stock-override approval, and `approval_ref` is never sent for stock. The server never raises `NEGATIVE_STOCK` either, although flags.md defines it. Most pilot products start uncounted, and STK-7 says their quantity is unknown, so a refusal could not apply to them.
Options (Claude). Recommended first.
(a) Slice 21 raises `NEGATIVE_STOCK` on the server (a fix; offline and racing sales). It also builds the online part. The counter reads counted on-hand per product from `/sync/state`, less its own unsynced sales. Online, a counted product sold beyond it is refused unless:
- a manager approves with a PIN (`approval_ref`, the slice 12 approval flow, new permission `override_stock`), flagged `STOCK_OVERRIDE`; or
- the owner has switched on sell-through on the store screen (default off), flagged `SELL_THROUGH`.
Uncounted products are never refused.
(b) Slice 21 builds only `NEGATIVE_STOCK`. The online refusal becomes its own slice, added to slices.md before the pilot; STK-5 stays `required` with a registry comment naming that slice.
(c) As (b), with the online refusal after pilots.
Answer (owner, 2026-12-21): (a), all in slice 21.
Status: answered 2026-12-21 by the owner. Built in slice 21.

## Q-195 ACC-3: output tax for a registered store (slice 21)
Question (Claude, slice 21 survey, 2026-12-21): Q-094 built input tax for registered stores and left output tax on sales for "a later tax slice", which slices.md never planned. The counter always sends `tax_treatment = unregistered_retailer, 0`, even for a store set to `registered`. Computing output tax needs a tax rate per product (many medicines are exempt), which needs the accountant (ENG-2) and catalog data.
Options (Claude). Recommended first.
(a) Slice 21 tests what is built (unregistered bills show no tax line; purchase tax into cost; each line's snapshot never changes when the profile changes). It also adds slice 26 "Output tax for registered stores" to slices.md, blocking any registered pilot store. Until then, choosing `registered` on the store screen warns that sales still record no output tax. A pilot gate says every pilot store is unregistered.
(b) Build output tax in slice 21 with a per-product rate, after the accountant's examples.
Answer (owner, 2026-12-21): (a). Slice 26 is added to slices.md, and a pilot gate says every pilot store is unregistered.
Status: answered 2026-12-21 by the owner. Tests and the warning in slice 21; output tax in slice 26.

## Q-196 STK-9: the posting lock timeout (slice 21)
Question (Claude, slice 21 survey, 2026-12-21): STK-9 says "posting uses a short lock timeout" without a number. None is set today; stock rows are locked in sorted order and deadlocks retry (Q-042).
Options (Claude). Recommended first.
(a) Every posting transaction, stage 2 and back-office stock documents, runs `SET LOCAL lock_timeout = '2s'`. A timeout (55P03) counts as temporary like a deadlock: retried with the same document ID and not counted towards the 5 failures. A back-office user sees "busy, try again".
(b) The same with 5 seconds.
Answer (owner, 2026-12-21): (a), 2 seconds.
Status: answered 2026-12-21 by the owner. Built in slice 21.

## Q-197 PRM-4, AUD-1: details of staff identity on commands (slice 21)
Question (Claude, slice 21 survey, 2026-12-21): Q-193 names six commands and says the server login is recorded. Left open: the staff commands themselves, and where the login is stored.
Options (Claude). Recommended first.
(a)
- `staff:create` and `staff:disable` also require `--staff` of an enabled super admin. `staff:create` is the one exception: it may run without `--staff` while no staff user exists, to create the first one.
- `stock:recompute`, `inbox:sweep` and the nightly jobs are maintenance and take no `--staff`.
- The server login (the operating-system user running the command) goes in a new nullable `audit_events.server_login` column. It is added to the chained hash line only when not null, so windows already closed still verify.
- A command refused for an unknown or disabled staff email writes a refusal event.
(b) As (a), but the login goes inside the event's `after` JSON, with no new column.
Answer (owner, 2026-12-21): (a), a new `audit_events.server_login` column.
Status: answered 2026-12-21 by the owner. Built in slice 21.

## Q-198 STK-5, TXN-4: how a sale line carries a stock-override approval (slice 21)
Question (Claude, slice 21, 2026-12-21): Q-194 uses the slice 12 approval flow for stock overrides. But `sale.schema.json` v1 types a line's `approval_ref` as an integer server ID, while `approvals.id` is a UUID. No counter has ever sent a non-null `approval_ref`. The return schema's new lines have the same field.
Options (Claude). Recommended first.
(a) Sale schema version 2: a line's `approval_ref` becomes the UUID of a `stock_override` approval, and one approval may cover several lines of the same bill. The v1 decoder stays (TXN-4); an integer `approval_ref` in v1 never counts as an override. Returns keep v1: an exchange's new lines are not refused at the counter and post flagged `NEGATIVE_STOCK` when they go below zero.
(b) Keep v1 and give `approvals` a second, integer ID for `approval_ref`.
Answer (owner, 2026-12-21): (a), sale schema version 2.
Status: answered 2026-12-21 by the owner. Built in slice 21.

## Q-199 SAF-1, STK-2, Q-190: the rule wording for slice 22a
Question (Claude, slice 22a, 2026-12-21): Q-190 needs SAF-1 and STK-2 changed before the slice is built. Proposed wording:
- SAF-1: "**SAF-1 Expired and recalled:** a batch confirmed as expired or recalled is blocked; for other batches still on the list the POS warns (STK-2). The counter asks for a scan or pick whenever the product has a received batch that is expired or within the store's expiry margin and has not been confirmed gone (a shelf check, a return to the distributor or a write-off). The estimated batch quantity is ignored. The question cannot be skipped: "not in this list" sells the line without a batch and flags it for the owner. A pack printed with month and year only expires at the end of that month. Lines sold with a known batch print their batch and expiry on the receipt. Expiry checks use the later of the PC clock and the last server time. A sale that happened offline before the device knew is kept and flagged. Known blind spot: opening stock entered without batches never triggers the question, so the block does not cover it (Q-190)."
- STK-2: "Expiry warnings and recalls work from the batches not yet presumed or confirmed gone" becomes "Recall warnings work from the batches not yet presumed or confirmed gone; the expiry question at the counter works from the batches not confirmed gone, whatever the estimate (SAF-1, Q-190)."
Options (Claude). Recommended first.
(a) As written above.
(b) Changes to the wording (say which).
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 22a.

## Q-200 SAF-1, Q-190: the store's expiry margin
Question (Claude, slice 22a, 2026-12-21): Q-190 says the owner sets the margin, but not where, in what unit, or its default.
Options (Claude). Recommended first.
(a) One value per store in whole days, `tenants.expiry_margin_days`, default 90 (the Stock screen's "Expires within 90 days" status, Q-174, then uses it too), 0 to 365. The owner changes it on Store settings; the change is audited like the other settings (AUD-1). Sent on every `/sync/state` response, like `sell_through`.
(b) The same in whole months (default 3).
(c) Per branch.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 22a.

## Q-201 STK-2, SAF-1, Q-190: what "confirmed gone" is, and sending it
Question (Claude, slice 22a, 2026-12-21): the trigger skips batches "confirmed gone by a shelf check, a return to the distributor or a write-off". The server knows shelf-check `batch_gone` marks and returns to distributors that name a batch. Nothing writes off saleable stock by batch today: quarantine write-offs are customer returns already off the shelf. Counters get only `presumed_gone`, which mixes these facts with the estimate.
Options (Claude). Recommended first.
(a) BatchItem gains `confirmed_gone` (contract change, sync-api.yaml): true when a shelf check marked the batch gone after its last receipt and last sighting, or when named returns to distributors (less cancellations) cover every unit received of it. A write-off counts once a document writes off saleable stock by batch (none exists; the recall slice 25's pull from shelf may add one). Re-sent when a mark, a return or a lot of the product changes, as now.
(b) As (a), and a back-office "pulled for expiry" action now that moves a batch's units from saleable to quarantine and confirms it gone.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 22a.

## Q-202 SAF-1, flags.md, Q-190: how the server sees a skipped or missing pick
Question (Claude, slice 22a, 2026-12-21): "not in this list" must flag the sale, and so must a sale where the counter did not ask because it did not know (a batch received after its last sync, or a counter without the `shelf-mrp` capability that gets no batches). The sale schema's `batch_source` has no "not listed" value.
Options (Claude). Recommended first.
(a) No sale schema change. At posting, a line without a batch, for a product that on the sale's business date had a received batch expired or within the margin and not confirmed gone, gets a new line flag `BATCH_NOT_CONFIRMED` (flags.md), whether the cashier chose "not in this list" or the counter did not know. A line naming a batch expired on the sale's business date gets the existing `EXPIRED_BATCH_SOLD_OFFLINE` (the counter only lets this through when its trusted clock was behind). Both post; the owner sees them in the review list.
(b) Sale schema version 3 with `batch_source` `not_listed` set by the counter; the server flags only that.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 22a.

## Q-203 STK-2: scanning the batch in slice 22a
Question (Claude, slice 22a, 2026-12-21): the slice says "batch scan or pick". The counter reads barcodes as typed text and matches GTINs only; nothing reads a GS1 DataMatrix's batch and expiry yet.
Options (Claude). Recommended first.
(a) Pick, and scan: the sale screen reads GS1 element strings (01 GTIN, 17 expiry YYMMDD, 10 batch; day 00 means end of month) typed by the scanner, finds the pack by GTIN, and confirms the batch (`scanned`). A known batch number is matched; an unknown one is sent inline with its scanned expiry and still blocked if expired. The scanner must send the group separator; tested on the Mac with typed input, checked on Windows hardware at manual acceptance.
(b) Pick only; scanning comes with recalls (slice 25).
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 22a.

## Q-204 STK-2, Q-190: the pick list, price and the open pack
Question (Claude, slice 22a, 2026-12-21): what the pick shows, what it charges, and whether a pick sets STK-2's open-pack pointer.
Options (Claude). Recommended first.
(a) The list shows every synced batch of the product not confirmed gone (presumed gone included, since the trigger ignores the estimate), soonest expiry first, with number, expiry and MRP. Expired batches show but cannot be chosen ("Expired: do not sell"); those within the margin are marked. A chosen batch prices the line at its own printed MRP, prorated (Q-061), as the sale schema already says, so it can cost more than the lowest-MRP rule. "Not in this list" prices as today. No open-pack pointer in 22a: every line of such a product asks, loose or whole, because the pointer needs its own rules for when the pack is finished.
(b) As (a), with the open-pack pointer: a pick for a loose line sets the product's open pack, and later loose lines take it without asking until the next pick or a stock count.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 22a.

Also for the owner before batch tracking: Q-062 (which packs are "current" for the MRP proration). Answer (owner, 2026-12-21): keep it as built (every pack row; it can only lower a price).

## Q-205 REC-1, REC-2, REC-5: slice 16 before the VPS is bought
Question (owner, 2026-12-21): there is no VPS yet. Can slice 16 be built and tested on the owner's cPanel hosting, and moved to the VPS later, with the load tests run again there?
Options (Claude). Recommended first.
(a) Not on cPanel: shared hosting gives no PostgreSQL 18 with our owner and app roles (TEN, RLS), no always-running Redis and Horizon, and no access pgBackRest needs, so a test there proves nothing about slice 16. Split it instead. Slice 16a, now, built and tested on the Mac: the REC-5 alert checks with the Q-191 additions, backup and restore scripts tested against the local PostgreSQL, and the deploy and operations runbook. Slice 16b, once the VPS is bought: provisioning the app and database servers, WAL push and the nightly encrypted dump to object storage at two providers, and the uptime check from outside the host. Slices 18 and 20 go between them. The restore drill (17), ENG-3 and ENG-4 run on the VPS.
(b) Build and test slice 16 on cPanel, and move it to the VPS later.
(c) Wait for the VPS before any of slice 16.
Answer (owner, 2026-12-21): (a). The VPS purchase now sets the pilot date, since 16b and 17 both block the pilot.
Status: answered 2026-12-21 by the owner. Order in `docs/slices.md`.

## Q-206 REC-5, Q-191: where alerts go, how often, and where the store sees the lease warning
Question (Claude, slice 16a, 2026-12-21): REC-5 names the alerts but not the channel. SMS and WhatsApp are deferred (`deferred.md`), and the uptime check's independent channel is 16b.
Options (Claude). Recommended first.
(a) A `monitor:check` command, scheduled every 5 minutes, runs every check and emails a Netrex operations address (`MONITOR_ALERT_EMAIL`) through the app's mailer. A check that starts failing alerts once, repeats every 6 hours while it fails, and sends one "cleared" email; that state is kept in the Redis cache, so no new table. The run also writes each failure to the log at error level. `reconcile:nightly` keeps its log lines and the monitor reads the latest run's differences. The store's lease warning (Q-191 item 2) shows in two places: a banner on the counter when its own lease ends within 3 days ("Sync soon: the licence lease ends on …"), using the expiry it already holds, and a notice on the back office's Store settings page for owners and managers listing each counter whose lease ends within 3 days.
(b) As (a), with the store's lease warning in the back office only.
(c) As (a), with alerts kept in a new `monitor_alerts` table and shown on a back-office page instead of the cache.
Answer (owner, 2026-12-21): (a).
Note (Claude, slice 16a build): the Store settings page is the owner's alone, so the owners' and managers' notice is a banner at the top of every back-office page instead.
Status: answered 2026-12-21 by the owner. Built in slice 16a.

## Q-207 REC-5: alert thresholds
Question (Claude, slice 16a, 2026-12-21): REC-5 gives only "more than 24 hours" for counters. The other limits need numbers.
Options (Claude). Recommended first.
(a) Database health: the app and owner roles each connect and answer `select 1` within 5 seconds. WAL archive age: the last archived segment is more than 5 minutes old, or the archiver's failure count rose (with `archive_timeout = 60` a healthy server archives every minute); off on the Mac unless `MONITOR_WAL_REQUIRED=true`. Backup failures: no successful pgBackRest backup in the last 26 hours, or no successful nightly dump in the last 26 hours, or the last run of either failed. Queue backlog: more than 500 jobs waiting on the default queue. Inbox backlog: any document pending for more than 10 minutes (the sweeper runs every minute). Review-queue growth: per store, 10 or more documents went to review in the last 24 hours. Disk: more than 80 % used on the database data volume or the app's storage volume. Failed jobs: any job failed since the last check. Counters unsynced: an enrolled counter of an active store not synced for more than 24 hours. Reconciliation: the latest nightly run has a `stock_quantity` or `khata` difference (Q-191 item 1). Leases: a counter's lease ends within 3 days, computed as the server would issue it (the earlier of its last sync plus 14 days and the paid-through date plus grace). All limits are config values with these defaults.
(b) As (a), with review-queue growth meaning any document in review for more than 3 days instead.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 16a.

## Q-208 REC-2: tools for the backups
Question (Claude, slice 16a, 2026-12-21): REC-2 names pgBackRest but not how the nightly dump is encrypted. Neither tool is on the Mac yet.
Options (Claude). Recommended first.
(a) The nightly dump is `pg_dump --format=custom` piped through GnuPG to a Netrex public key: the server holds only the public key, so a stolen server or bucket cannot read old dumps, and the private key is kept offline by Netrex for restores. GnuPG ships with Ubuntu, so the VPS needs nothing extra. pgBackRest encrypts its own repository (`repo1-cipher-type=aes-256-cbc`). On the Mac: `brew install pgbackrest gnupg`.
(b) As (a), with `age` instead of GnuPG (smaller, but an extra package on the VPS).
(c) Symmetric `openssl enc` with a passphrase stored on the server.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 16a.

## Q-209 REC-2, ENG-1: how the backup scripts are tested
Question (Claude, slice 16a, 2026-12-21): the scripts change PostgreSQL's archive settings, which the shared Homebrew server and the CI `postgres:18.7` container should not get.
Options (Claude). Recommended first.
(a) The tests (PHPUnit, `tests/Ops`, named by rule ID, for example `test_REC_2_restore_reaches_a_point_in_time`) start a throwaway PostgreSQL 18 cluster with `initdb` in a temporary directory on port 54329, configured as production will be (`archive_mode = on`, `archive_timeout = 60`, pgBackRest `archive-push`), with a local-directory repository standing in for object storage. They take a backup, write rows, restore to a point in time and to the end, and round-trip the encrypted dump. They run with `composer test:ops`, on the Mac only, and skip when pgBackRest is missing, so `composer test` and CI stay as they are. REC-2 stays `not_yet # slice 16b` in the registry, since the off-site copies are 16b; REC-5 becomes `required`.
(b) As (a), and a CI job installs PostgreSQL 18 and pgBackRest from the PostgreSQL apt repository and runs `composer test:ops` too.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 16a.

## Q-210 REC-1, REC-5: how the app server learns the database server's disk and backup results
Question (Claude, slice 16a, 2026-12-21): REC-1 puts the database on its own server. `monitor:check` (Q-206) runs on the app server, which cannot see the database server's disk, `pgbackrest info` or the nightly dump's result. WAL archive age it can read through SQL (`pg_stat_archiver`).
Options (Claude). Recommended first.
(a) A new global table `host_status` (not tenant-owned; one row per host: `host`, `reported_at`, `disk_used_percent`, `last_backup_ok_at`, `last_backup_failed_at`, `last_dump_ok_at`, `last_dump_failed_at`). The backup scripts update it through `psql` as the owner role after each run, and `ops/report-host.sh`, from cron every 5 minutes on each server, updates disk use and the backup times from `pgbackrest info`. The app role may only read it. `monitor:check` alerts on its values, and when a host's `reported_at` is more than 15 minutes old (its cron stopped). One alert path, by email.
(b) No table: the database server runs its own cron script that emails alerts directly through a mail relay installed on it (msmtp), with its own repeat and clear logic.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 16a.

## Q-211 CAT-3, CAT-2: what "linked" means before slice 19, and how Netrex links
Question (Claude, slice 18, 2026-12-21): a product is linked when `products.concept_id` is set. Concepts and their classifications are verified by the contracted pharmacist in slice 19, which has not started, and no concept exists yet. Linking also has no command: the only catalog command is `catalog:import`.
Options (Claude). Recommended first.
(a) Slice 18 gives Netrex staff operator commands, each with `--staff` (Q-193): `concepts:create` (ingredients, strength, form; prints the new ID; refuses an exact duplicate), `catalog:link {product} {concept}` (sets `concept_id`; refused for the suspense product; relinking to another concept is allowed and audited with before and after) and `catalog:queue` (lists the linking queue, oldest first, with due times). A linked product stops getting `UNLINKED_PRODUCT` at once. Until slice 19 classifies its concept, it still sells as `acknowledgement` and not controlled (Q-055), so linking changes no counter behaviour today. Concepts are created by Netrex staff from the pack label, not verified; slice 19's pharmacist verifies them.
(b) As (a), plus a CSV `catalog:link-import` (gtin, ingredients, strength, form) for loading a pilot store's catalog in bulk.
(c) Do not link anything until slice 19's verified concepts exist; slice 18 builds only the queue and provisional items.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 18.

## Q-212 CAT-3, STK-6: a new product at purchase entry
Question (Claude, slice 18, 2026-12-21): today a supplier invoice or quick-receive can only pick a product already in the global catalog, and the app role cannot write `products` or `packs`. CAT-3 says new products from purchase entry go to a linking queue and sell, unlinked, in the meantime.
Options (Claude). Recommended first.
(a) The supplier invoice and quick-receive forms get "New product (not in the catalog)": brand name, manufacturer, pack units, pack name, GTIN (optional), reference MRP. A `SECURITY DEFINER` function owned by the owner role adds it to the global catalog as an unlinked product with one pack, and adds it to the linking queue, naming the store, branch and user. A GTIN already in the catalog is refused with "this GTIN is already <brand>", so the user picks it instead. The product is then received on that line like any other and syncs to every counter. Owners and managers only (the users who receive stock).
(b) As (a), but the new product is visible only to the requesting store until Netrex approves it into the global catalog (needs a store-owned catalog table and changes to `/sync/state`).
(c) The store only requests a product; it cannot be received until Netrex adds it with `catalog:import`.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 18.

## Q-213 CAT-3: the linking queue and its same-day target
Question (Claude, slice 18, 2026-12-21): the queue needs storage and a due time.
Options (Claude). Recommended first.
(a) A new global table `catalog_link_queue` (one row per product: `product_id`, `source` `purchase_entry` or `import`, `tenant_id` and `branch_id` and `user_id` that asked (null for an import), `requested_at`, `due_at`, `linked_at`, `linked_by_staff_user_id`). Rows come from Q-212 and from `catalog:import`'s new unlinked products. `due_at` is 23:59 Asia/Karachi on the day requested, or noon the next day for a request after 18:00. `catalog:link` closes the row. A new `monitor:check` check alerts when any row is past `due_at` (REC-5 email, Q-206). The store sees no queue screen; its product list shows "Not yet linked".
(b) As (a), without the monitor alert; Netrex reads `catalog:queue`.
(c) No table: the queue is `select … from products where concept_id is null`, with no due time.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 18.

## Q-214 CAT-3: selling a provisional item at the counter
Question (Claude, slice 18, 2026-12-21): the sale contract has had `provisional_item` (scan or name, client_uuid) since slice 3, and the server posts it against the suspense product, but the counter cannot make one, and no `PROVISIONAL_*` flag is raised. The cap has no number.
Options (Claude). Recommended first.
(a) When a scan finds no pack, the counter offers "Sell as a new item": name (optional), MRP per piece and quantity, sold with `pack_units` 1 at the MRP entered (no price below or above it, no discount), capture level `acknowledgement` as for an unlinked product (Q-055). A button "Item not in the catalog" does the same with a name and no scan: name-only, capped at 5 lines per shift per counter; the sixth is refused with the reason, offline too. A scan that matches a pack the counter knows always adds that product (built since slice 9). Posting raises `PROVISIONAL_ITEM` on every provisional line and also `PROVISIONAL_NAME_ONLY` on a name-only line. A provisional line whose scan code matches a catalog pack when it posts (the counter had not synced it) still posts against the suspense product, as sent, flagged `PROVISIONAL_ITEM` with the matching product in the flag's details: posted documents are never changed. Returns of a provisional line are refused at the counter (no stock to return to).
(b) As (a), with a cap of 3 name-only lines per shift.
(c) As (a), with the cap per business day per branch instead of per shift (needs the counter to know other counters' lines).
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 18.
Note (Claude, slice 18): the counter sends a provisional line with rx `capture_level` `none`, as it sends every line until slice 22b builds rx capture, not `acknowledgement`. The cap is per shift, and a shift is one counter's.

## Q-215 CAT-3: "listed for the owner daily", and linking a provisional item later
Question (Claude, slice 18, 2026-12-21): CAT-3 lists name-only items for the owner daily and links provisional items later. Q-040 already traces each provisional line through `source_line_id` and the inbox's raw bytes.
Options (Claude). Recommended first.
(a) A back-office page "New items sold" for owners and managers (managers see their own branch): one row per provisional line by business day, today first, with bill number, counter, cashier, scan code or name, MRP, quantity, and a "name only" badge, read from the flags and the inbox bytes. The owner's daily audit digest email (slice 15) gains one line: "N name-only items sold yesterday", with the page's link. Provisional items also go to the linking queue as a second kind of row (`source` `provisional`, with the scan code or name and the first sale's store), so Netrex adds the product with `catalog:import` or the store adds it at purchase entry, then closes the row with `catalog:link-provisional {row} {product}`. Linking records the product against the item; it never changes posted sales or moves suspense stock.
(b) As (a), with no digest line: the page only.
(c) The page only, and provisional items are never queued for Netrex.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 18.
Note (Claude, slice 18): the audit digest is weekly by default (slice 15), so its line counts the name-only items sold over the digest's days: "Items sold by name only, not in the catalog: N". The page lists the latest 200 provisional lines, newest first, with no date filter.

## Q-216 CAT-3: "linked before go-live" for each pilot store
Question (Claude, slice 18, 2026-12-21): there is no go-live flag or date in the system; STK-7 uses "go-live" for the first sale or receipt.
Options (Claude). Recommended first.
(a) No go-live switch. A command `catalog:unlinked --tenant=<slug>` lists the store's activated products with no concept (with `--staff`), and the pilot gate in `slices.md` says it must print nothing before the store's first sale. The owner's Products page shows a count "N active products not yet linked".
(b) A `tenants.went_live_at` set by an operator command that refuses while any activated product is unlinked.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner. Built in slice 18.

## Q-217 CAT-3: who staffs the queue
Question (slices.md, slice 18): "The owner names who staffs the queue." The commands need an enabled `staff_users` row (`staff:create`), and the overdue alert goes to `MONITOR_ALERT_EMAIL`.
Options (Claude).
(a) The owner (as Netrex staff) for the pilot, with the overdue alert to `MONITOR_ALERT_EMAIL`.
(b) A named Netrex staff member (give the name and email; they get their own server login, Q-193).
Answer (owner, 2026-12-21): (a), the owner staffs the queue for the pilot.
Status: answered 2026-12-21 by the owner.

## Q-218 PRM-6: what makes a store "unpaid"
Question (Claude, slice 20, 2026-12-21): slices.md says "Netrex sets billing status by an operator command with a staff identity". `tenants:paid-through <slug> <date> --staff` already exists (Q-110, Q-193) and ends the leases at the paid-through date plus `LICENCE_GRACE_DAYS` (7). No billing status column exists.
Options (Claude). Recommended first.
(a) No new column: a store is unpaid once now is past the end of `paid_through_date` plus `LICENCE_GRACE_DAYS` (Asia/Karachi), the same instant its leases end, so the web and the counters agree. A null `paid_through_date` is never unpaid (Q-083). `tenants:paid-through` is the billing command; to make a store unpaid at once, Netrex sets a date more than the grace in the past.
(b) A new `tenants.billing_status` (`active`, `unpaid`) set by a new command `tenants:billing-status --staff`, independent of the date.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner.

## Q-219 PRM-6: what "read-only for new documents online" refuses
Question (Claude, slice 20, 2026-12-21): back-office documents are all made through `BackOfficeDocument::create` (supplier invoices, quick-receive, counts and opening stock, supplier returns, supplier payments, quarantine). The counter's documents reach `/sync/documents`, which cannot tell when a bill was made (device time is not trusted). Online approvals (`/approvals`) authorise new counter returns and voids.
Options (Claude). Recommended first.
(a) Web: new back-office documents are refused with "This store is unpaid: new entries are blocked. Viewing and export still work."; master data and settings (users, PINs, products, customers, promo codes, devices, support access) stay editable. Sync: `/sync/documents` accepts every document, so pending bills always sync. Approvals: refused while unpaid. Counter online: StateResponse and every DocumentBatchResult gain `store_unpaid` (boolean); while the last response said true, new sales and pay-outs are refused at once (like a lapsed lease), and closing, syncing and khata viewing still work. Offline, only the lease applies (SYN-4).
(b) As (a), but the counter has no new field and follows only its lease: it goes read-only at its next shift close.
(c) As (a), but master data is read-only too.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner.

## Q-220 PRM-6: "can always export its data"
Question (Claude, slice 20, 2026-12-21): nothing exports a store's data yet (the reports are on screen only).
Options (Claude). Recommended first.
(a) An "Export data" page for the owner only, always available paid or unpaid, with one CSV download each: products with stock on hand, customers with khata balances, suppliers with dues, sales lines for a date range, purchases for a date range. Each download is an audit event.
(b) As (a), as a single ZIP of the same CSVs (PHP `zip` extension, already installed here).
(c) An operator command `tenants:export <slug> --staff` that Netrex runs on request and sends to the owner.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner.

## Q-221 PRM-6: warning before the store becomes unpaid
Question (Claude, slice 20, 2026-12-21): PRM-6 says nothing about warning the owner. The counter already warns 3 days before its lease ends (Q-191).
Options (Claude). Recommended first.
(a) Back-office banner for owners and managers from the day after `paid_through_date`: "Payment due: this store becomes read-only for new entries on <date>." Once unpaid: "This store is unpaid: new entries are blocked. You can still view, export and sync." The counter shows "Store unpaid: new sales are blocked" while `store_unpaid` is true.
(b) Only the banner once unpaid, no warning before.
Answer (owner, 2026-12-21): (a).
Status: answered 2026-12-21 by the owner.

## Q-222 RX-5: who enters a recall
Question (Claude, slice 25, 2026-12-22): RX-5 says a recall record lists affected batches, not who creates it. Batches belong to a store's branch; there is no shared list of batches.
Options (Claude). Recommended first.
(a) The store's owner or manager, on a web "Recalls" page: product, one or more batch numbers, reason, who issued it (DRAP, manufacturer, distributor, other), reference and date. It applies to that branch and matches the batch number whatever its expiry, ignoring capitals and spaces at the ends.
(b) Netrex staff enter recalls once for every store, by an operator command; stores only see them. Netrex then has to watch for DRAP notices.
(c) Both.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-223 RX-5, SAF-1: a recalled batch the store has no record of
Question (Claude, slice 25, 2026-12-22): a store may hold a recalled batch as opening stock, or received while "Batches at receiving" was off, so no batch row exists for `/sync/state` to mark `recalled`.
Options (Claude). Recommended first.
(a) The recall can be saved anyway, with a warning that the store has no record of that batch. The counter gets the recalled numbers themselves (a new `recalls` list in `/sync/state`), so scanning such a pack is still blocked. The page says plainly that unscanned packs must be checked by hand. A batch received later under a recalled number is recalled from the start, and receiving shows a warning.
(b) Only batches the store has on record can be recalled.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-224 SAF-1, STK-2: when the counter stops and asks for a recall
Question (Claude, slice 25, 2026-12-22): SAF-1 blocks a batch "confirmed as recalled" and warns for others on the list. Its text makes the unskippable batch question depend on expiry only; for recalls STK-2 says to work from batches "not yet presumed or confirmed gone", which relies on the estimate that Q-190 refused for expiry.
Options (Claude). Recommended first.
(a) Treat recalls like expiry: while a recalled batch on record is not confirmed gone, adding that product opens the batch pick, with the recalled batch shown in red and not choosable, and a warning to check the pack. "Not in this list" sells the line without a batch and flags it. The estimate is ignored. SAF-1 and STK-2 are reworded to say so. For a recall with no batch on record (Q-223) the counter shows the warning with the recalled numbers, but does not force a pick.
(b) As STK-2 says now: ask only while the recalled batch is neither presumed nor confirmed gone. Fewer questions, but a wrong estimate lets a recalled pack through unasked.
In both, a scanned or picked recalled batch cannot be sold, offline too once the counter has synced. A sale made after the recall by a counter that did not know yet still posts, flagged `RECALLED_BATCH_SOLD_OFFLINE`.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-225 RX-5, STK-4: pulling recalled stock from the shelf
Question (Claude, slice 25, 2026-12-22): RX-5 says the recall drives the pull list. Quarantine lots exist only for customer returns, and nothing moves saleable stock to quarantine.
Options (Claude). Recommended first.
(a) The Recalls page is the pull list: each batch is "To pull" until someone enters the units found, zero included. That posts a new `recall_pull` document moving the units from saleable to quarantine at average cost, and marks the batch confirmed gone, so the counter stops asking. From quarantine the lot goes back to the distributor (reason "recalled", as now) or is written off. It cannot be released to saleable while the recall stands. More units than saleable stock on record is refused, with advice to count the product first.
(b) No new document: the page links to "Return to a distributor" and "Batch gone". Simpler, but pulled packs count as saleable until the distributor takes them.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-226 RX-5: bills that sold a recalled batch
Question (Claude, slice 25, 2026-12-22): the approved Recalls design shows "Sold before the recall" and "Bills with this batch". Most lines carry no batch, because the counter asks only when it must.
Options (Claude). Recommended first.
(a) Show both, read-only: bills whose line names the batch (bill number, date, units, and customer name and phone when the bill has one); and, separately, a count of units of that product sold without a batch since the batch first arrived, labelled "may include this batch". No messages are sent to customers (deferred).
(b) Leave it out of this slice.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-227 RX-5, AUD-1: correcting, closing and keeping recall records
Question (Claude, slice 25, 2026-12-22): RX-5 keeps records for the legal period, with legal holds blocking deletion. Nothing says how a recall entered by mistake is undone.
Options (Claude). Recommended first.
(a) A recall is never edited or deleted. A mistake is withdrawn with a reason, which unblocks the batch at the next sync and lets its quarantined units be released; the record stays, marked withdrawn. Entering, pulling and withdrawing are audit events. As nothing can be deleted, no legal-hold feature is built here. Allowed to the owner and manager through a new "recalls" permission the owner can edit (Q-186).
(b) As (a), but only the owner can withdraw.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-228 CAT-2: how the pharmacist's verification gets into the system
Question (Claude, slice 19, 2026-12-22): the contracted pharmacist verifies classifications, but has no login, and there is no Netrex panel until slice 23. The tables exist (Q-027, Q-055) with nothing that writes them.
Options (Claude). Recommended first.
(a) A worksheet. `concepts:worksheet` writes a CSV of the concepts with no classification under a rule version, each with its linked brands and blank answer columns. The pharmacist fills it in and returns it signed; Netrex keeps the signed copy. `concepts:classify` imports it with `--verified-by` (the pharmacist's name and registration number), `--verified-on` and `--staff` (Q-193). One wrong row refuses the whole file, naming each bad row. A blank row is skipped, so the pharmacist can leave a doubtful concept open.
(b) A command that classifies one concept at a time.
(c) A login and web page for the pharmacist now, ahead of slice 23.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-229 CAT-2, RX-1: the missing classification fields, and combinations refused
Question (Claude, slice 19, 2026-12-22): CAT-2 lists five things to verify; the table holds only the capture level and controlled. Medicinal or not, licence restriction and QP supervision are missing.
Options (Claude). Recommended first.
(a) Add `medicinal` (yes/no), `licence_restriction` (`none` or `form_9_only`) and `qp_supervision` (yes/no). Refuse contradictions: controlled needs `full_record` and `full_record` needs controlled (RX-1); a non-medicine is capture `none`, not controlled, with no restriction and no QP supervision.
(b) The same fields, with no combination refused.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-230 CAT-2, RX-2: what happens to the old answer when a classification changes
Question (Claude, slice 19, 2026-12-22): there is one row per concept and rule version, so a correction overwrites who verified the earlier answer and when. The classification decides what a counter must capture, so someone may later ask what applied on a given day.
Options (Claude). Recommended first.
(a) A new insert-only table `concept_classification_history`: every classification as verified, with the pharmacist, the date, the staff member who entered it and the time. The current row stays where it is.
(b) No new table: before and after go to the application log only, as relinking does (Q-211). Logs are not kept for years.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-231 RX-2: the two rule versions, and whether the draft can be put in force
Question (Claude, slice 19, 2026-12-22): RX-2 holds the 2026 draft as an "unverified, configurable version until gazetted". No rule version row exists yet.
Options (Claude). Recommended first.
(a) The migration adds `PB_DR_2007` (verified, in force) and `PB_DRAFT_2026` (unverified, not in force). The pharmacist can classify under either. The database refuses to put an unverified version in force. The command that switches versions is built when the draft is gazetted; it must then refuse while any concept classified under the old version is unclassified under the new one, or controlled medicines would silently drop to `acknowledgement` (Q-055).
(b) As (a), with the switch command built now, for a super admin only.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-232 CAT-2, CAT-3: what makes a link "verified"
Question (Claude, slice 19, 2026-12-22): CAT-2 says products inherit classification "through a verified link". Netrex staff link products to concepts from the pack label (Q-211); the pharmacist does not see each link.
Options (Claude). Recommended first.
(a) A link made by a named Netrex staff member is the verified link, and the product takes its concept's classification at once. The worksheet shows each concept's brands, so the pharmacist can spot a wrong one.
(b) Each link also needs the pharmacist's confirmation (new columns on `products`). Until then the product sells as `acknowledgement` and not controlled, so a new brand of a controlled medicine would be treated too lightly while it waits.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-233 STK-6, Q-096: the licence-restriction warning to the owner
Question (Claude, slice 19, 2026-12-22): Q-096 holds the `LICENCE_RESTRICTION` flag back until the catalog has restriction data, which this slice adds. Raising it also needs each branch's licence type (Form 9 or 10), which is stored nowhere. `plan.md` asks for legal advice before any pilot on who can demand such warnings from Netrex.
Options (Claude). Recommended first.
(a) This slice records the restriction only. The warning becomes its own on-hold slice (22d) in `slices.md`, to be built after the legal advice and the confirmed mapping.
(b) Build it now: a licence type on each branch, and the flag on purchases and sales, shown to the owner only.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-234 RX-1, Q-055: the acknowledgement tap
Question (Claude, slice 22b, 2026-12-22): RX-1's acknowledgement is "one tap", but not per what. A product that is unlinked or not yet classified also needs it (Q-055), so until the pharmacist's worksheet comes back almost every line of every bill asks.
Options (Claude). Recommended first.
(a) One tap per bill: a single "Medicines checked" box above Complete sale covers every line that needs an acknowledgement, items not in the catalog included. The sale cannot complete without it.
(b) One tap per line.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-235 RX-1, RX-4: entering a prescription, and a prescription with no number
Question (Claude, slice 22b, 2026-12-22): the sale carries the prescription on each line, and requires a prescriber name and a prescription number. One prescription usually covers several lines, and many paper prescriptions carry no number. The rules give no way to skip.
Options (Claude). Recommended first.
(a) Entered once for the bill and applied to every line that needs it; a line can be given a different prescription. The number field asks for the prescription's number or, if it has none, its date. No skip: a line that needs a prescription is captured or removed from the bill. The contract does not change.
(b) As (a), with a "No prescription shown" button that sells the line and flags it `CAPTURE_INCOMPLETE` for the owner. Quicker, and no made-up entries, but the store builds its own record of sales without a prescription.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-236 RX-1, RX-4, SAF-5, Q-022: photographed prescriptions
Question (Claude, slice 22b, 2026-12-22): Q-022 said photos come with this slice as a new sale version plus an upload endpoint. Since then Q-157 made the counter minimal, and a counter PC usually has no camera.
Options (Claude). Recommended first.
(a) Changes Q-022: the counter types the reference only. A QP, manager or owner adds photos to the prescription record on the web, from a phone's camera or a file. No new sale version and no endpoint. Stored on the server's private disk, never at a public address; the off-site copy (REC-2) and object storage come with 16b.
(b) As Q-022: the counter attaches an image file, holds it encrypted while offline and uploads it later (sale version 3 and an endpoint). A photo may then replace the typed reference.
(c) No photos in this slice.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-237 RX-4, SAF-5, PRM-5: prescribers and patients at the counter
Question (Claude, slice 22b, 2026-12-22): the sale can name an existing prescriber or patient, but nothing says what the counter may hold. SAF-5 limits it to what offline capture needs, and PRM-5 lets cashiers create patients but not browse them.
Options (Claude). Recommended first.
(a) Prescribers (name and registration number) sync to the counter and can be searched. Patients never do: name and address are typed for each controlled sale, and never appear on the receipt, the bill screens or a reprint. The server reuses a patient or prescriber only on an exact match, ignoring capitals and extra spaces (patient: name and address; prescriber: registration number and name); anything else is a new one.
(b) Patients sync too, so a repeat patient is picked, not typed. Every counter then holds the store's patient list, open to cashiers.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-238 PRM-3: who dispensed
Question (Claude, slice 22b, 2026-12-22): a controlled line must record the user who dispensed. The person at the till may not be that person.
Options (Claude). Recommended first.
(a) The signed-in user by default. Another user can be named only by entering their own PIN, which works offline.
(b) Always the signed-in user.
(c) Any user picked from a list, with no PIN. Quick, but a name can be recorded without that person knowing.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-239 STK-2, SAF-4: a controlled line whose batch is not on the counter's list
Question (Claude, slice 22b, 2026-12-22): a controlled product needs a scanned or picked batch, so "Not in this list" (Q-190) cannot apply. Opening stock without batches, or a batch received since the last sync, would then be unsellable.
Options (Claude). Recommended first.
(a) The pick always opens for a controlled product. In place of "Not in this list" the cashier types the batch number and expiry printed on the pack, sent as `picked` with the number and expiry. An expired or recalled number is refused as usual. The schema's wording "read from a scan" gains "or typed from the pack".
(b) Only a listed or scanned batch: receive the stock with its batch first.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-240 PRM-5, SAF-5, PRM-4, AUD-1: reading prescriptions on the web
Question (Claude, slice 22b, 2026-12-22): PRM-5 lets the store's QP, manager and owner read them, and SAF-5 logs every access. Open points: what counts as an access, whether Netrex support can read them (support otherwise holds every permission, PRM-4), and the signed bills, whose stored bytes contain the same patient details.
Options (Claude). Recommended first.
(a) The list shows date, receipt, medicine, prescriber and level, with no patient details. Patient details and photos show only when a record is opened, and each opening is an audit event; a search by patient name is logged without the text typed. Support cannot read them, even under a grant, and the owner cannot change who can: no entry on the Permissions page. The database refuses cashier and support sessions the stored bytes of signed bills as well; the few screens that read a receipt number or batch from those bytes get only that value.
(b) As (a), but support can read them under a grant, logged. This needs PRM-5 changed.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-241 CAT-3, RET-1, RET-3: items not in the catalog on synced bills
Question (Claude, 2026-12-22): Q-214 (a) has the counter refuse returns of a provisional line. After a sync, `/sync/state` `bills` sends such a line with the suspense product's `product_id` and nothing to tell it apart, so every counter offers it for return as "Suspense product".
Options (Claude). Recommended first.
(a) Each bill line in `/sync/state` gains `provisional` (boolean), read from the `PROVISIONAL_ITEM` flag. Counters hide and refuse these lines for returns, and a void still refunds the whole bill. No new table or column.
(b) No contract change: a counter remembers which lines of its own bills are provisional. Other counters' bills, and its own after a reinstall, still offer them.
(c) Leave it open.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-242 SAF-4, STK-4: what the register's balance counts
Question (Claude, slice 22c, 2026-12-22): SAF-4 says the balance "always equals stock", but stock has four states: on the shelf, in quarantine, with the distributor and written off. A move from the shelf to quarantine leaves the total in the store unchanged.
Options (Claude). Recommended first.
(a) The balance is what the store physically holds: shelf plus quarantine. Receipts, sales, customer returns, voids, returns to a distributor, write-offs and count corrections are entries. A move between shelf and quarantine is not: nothing entered or left the store.
(b) As (a), but moves between shelf and quarantine also get a numbered entry, which leaves the balance unchanged.
(c) Shelf stock only. A customer's return then enters the register only when it is released from quarantine.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-243 SAF-4: register numbers, and what counts as late
Question (Claude, slice 22c, 2026-12-22): numbers are "assigned at posting in posting order", but nothing says whether one series covers the branch or each medicine has its own. "Late" needs the same answer.
Options (Claude). Recommended first.
(a) One series per branch, over all controlled medicines, with a running balance per medicine. The screen and printout can show one medicine, like a page of the paper register. An entry is late when a later movement of the same medicine already has a number.
(b) A separate series and balance for each medicine. Late means the same.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-244 SAF-4, STK-5: the discrepancy entry
Question (Claude, slice 22c, 2026-12-22): a sale with missing stock "posts with a discrepancy entry", and the balance must still equal stock, which goes negative (STK-5).
Options (Claude). Recommended first.
(a) The sale gets its normal entry, and the balance may go below zero, as stock does. A second numbered entry follows, "Discrepancy: N units sold that the stock did not show". It moves nothing, so the balance still equals stock. The next count or receipt corrects the balance with an entry of its own. The bill is flagged `REGISTER_DISCREPANCY`.
(b) The discrepancy entry adds the missing units, so the balance stops at zero. It then no longer equals stock until the next count.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-245 SAF-4, STK-7, CAT-2: where a medicine's register starts, and "counted before go-live"
Question (Claude, slice 22c, 2026-12-22): a medicine may already have stock when the pharmacist classifies it as controlled. STK-7 says "controlled products are counted before go-live", which Q-107 left to this slice, but a real sale is never refused.
Options (Claude). Recommended first.
(a) The register starts by itself. The first movement after the medicine becomes controlled is preceded by a numbered "Opening balance" entry with the stock at that moment. The register screen lists controlled medicines never counted, with a warning, and their entries say "not counted" until the first count. Nothing is blocked. A pilot gate says the list is empty before the store's first sale.
(b) As (a), but receiving a controlled medicine is refused until it has been counted.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-246 SAF-4, SAF-5, PRM-5: the register screen and its printout
Question (Claude, slice 22c, 2026-12-22): the plan asks for a "daily printout". A late entry must not change a page already printed, and the register holds patient names and addresses.
Options (Claude). Recommended first.
(a) A web page "Controlled register" for the QP, managers and the owner only (as Q-240; never support). The list shows no patient details. Printing opens a print page for a range of days, for one medicine or all, with every detail a paper register has: number, date, medicine, manufacturer, batch, quantity in and out, balance, supplier and invoice or prescriber, patient, dispensed by and paper register serial. Entries go by the day they were numbered, so a printed day never changes and a late entry prints on the day it arrived, marked "late" with its real date. Every printout is an audit event. The browser prints it or saves it as a PDF, with no new dependency.
(b) As (a), but by the day each movement happened. A late entry then changes a day already printed.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-247 SAF-4, SYN-5: marking "reissued" after a restore
Question (Claude, slice 22c, 2026-12-22): after a restore, counters re-send their bills and those entries get new numbers. The restored database cannot know which of them had been printed, because that record was lost too.
Options (Claude). Recommended first.
(a) The restore sets the time the new `server_epoch` started, a server setting next to the epoch itself. Every movement that happened before that time but is numbered after it is marked "reissued", on its entry and on any printout that includes it, and its sale is flagged `REGISTER_REISSUED`. Some were never printed before; marking them too is safe. Slice 17's drill checks it.
(b) Leave the marking to slice 17.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-248 RX-5: keeping records, and legal holds
Question (Claude, slice 22c, 2026-12-22): RX-5 keeps records for the legal period (assumed at least 3 years), "with legal holds blocking deletion". Nothing in the product deletes any posted record today.
Options (Claude). Recommended first.
(a) Nothing is deleted at all: the database refuses to change or delete register entries, prescriptions and recalls, and a test proves it. Legal holds are built with the first feature that deletes old records, if there ever is one. RX-5's registry note says so.
(b) Build a clean-up of records older than the legal period now, with legal holds that stop it.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-249 SAF-3, CAT-2: which medicines are suggested as a substitute
Question (Claude, slice 24, 2026-12-22): SAF-3 says "salt search only suggests", but not how close a match must be. Concepts are typed by Netrex staff (Q-211), so a wrong link would suggest the wrong medicine.
Options (Claude). Recommended first.
(a) Only brands of the same concept: same ingredients, strength and form. Only concepts the pharmacist has classified under the rule version in force; an unlinked or unclassified product has no suggestions. Other strengths and forms are found by salt search, never offered as a substitute.
(b) As (a), but concepts not yet classified are suggested too.
(c) Also other strengths and forms of the same ingredients, marked as different.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-250 SAF-3: when a QP must confirm
Question (Claude, slice 24, 2026-12-22): the rule can be read two ways: a confirmation when one brand replaces another, or for anything found by its salt.
Options (Claude). Recommended first.
(a) Only when a brand is replaced: the cashier opens "Substitutes" on a medicine and chooses another brand in its place. Searching by salt is a plain search, and what it finds is added as usual, because no brand was asked for. Known gap: a cashier who types the other brand's name directly is not asked.
(b) As (a), and also for any medicine added from a search that matched only its salt. Asking for "paracetamol" then needs a QP every time.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-251 SAF-3, PRM-1, PRM-3: who can confirm, and how
Question (Claude, slice 24, 2026-12-22): SAF-3 says "a QP confirms". A user has one role, so an owner who is also the pharmacist has the owner role. R1 has no QP duty state (PRM-3, D5).
Options (Claude). Recommended first.
(a) Only a user with the QP role, with their own PIN, offline too; when the QP is the one signed in, one tap. An owner who is the pharmacist adds a QP user for themself. With no QP at the counter there is no substitution.
(b) A QP, manager or owner, with their PIN. Needs SAF-3 changed.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-252 PRM-3, TXN-3, TXN-4: recording a substitution
Question (Claude, slice 24, 2026-12-22): PRM-3 says substitute confirmations record the user who dispensed. Neither the sale nor the return contract has a field for it.
Options (Claude). Recommended first.
(a) Sale schema version 3: a line may carry the brand asked for and the QP who confirmed, and then also who dispensed. Versions 1 and 2 still decode (TXN-4). Posting stores it in a new insert-only table and never refuses it; a confirmer who is not a QP of the store is a new flag, `SUBSTITUTE_NOT_CONFIRMED`. A read-only "Substitutions" page on the web for QP, manager and owner. Exchanges offer no substitutes, so the return contract does not change.
(b) As (a), without the web page.
(c) As (a), for exchanges too: a new return version as well.
Answer (owner, 2026-12-22): (a).
Status: answered 2026-12-22 by the owner.

## Q-253 PRM-4, TEN-1: how the Netrex panel writes (slice 23)
Question (Claude, slice 23, 2026-12-23): creating a store, setting its paid-through date, staff accounts and catalog linking all need the owner role; the application role cannot do them. So far only operator commands use that role, never a web request. Neither role bypasses row-level security.
Options (Claude). Recommended first.
(a) The panel calls the same services as the commands, on the owner connection, only after a staff member has signed in and only on the panel's own host. No new database role. Known cost: the web server process then uses a role that can also change the schema, so a serious hole in the panel would reach further. Its password is already in the server's `.env`.
(b) A third database role, `pharmica_netrex`, with only the grants the panel needs. A hole reaches less; adds a role, a password and a grant list to keep up to date, and changes the server bootstrap.
Answer (owner, 2026-12-23): (a).
Status: answered 2026-12-23 by the owner.

## Q-254 PRM-4: where Netrex staff sign in to the panel, and how (slice 23)
Question (Claude, slice 23, 2026-12-23): `staff_users` has an email and a password only. The panel controls every store, and will be reachable from the internet.
Options (Claude). Recommended first.
(a) Its own address, `netrex.<product domain>`, with its own sign-in, separate from the stores'; the slug `netrex` can no longer be given to a store. After the password, a code from an authenticator app, set up at the first sign-in and required for everyone. Filament has this built in and its packages are already installed; it needs one new encrypted column for the secret on `staff_users`. A lost phone is reset by a super admin, or by an operator command.
(b) As (a), with the password only.
Answer (owner, 2026-12-23): (a).
Status: answered 2026-12-23 by the owner.

## Q-255 PRM-4, CAT-2, CAT-3, AUD-1: what the panel has in this slice (slice 23)
Question (Claude, slice 23, 2026-12-23): slices.md says "Filament screens for Netrex staff, including a tenant's audit trail", without a list.
Options (Claude). Recommended first.
(a) Everything Netrex does by command today: stores (list, create, paid-through date, activity summary, whether support access is open), staff accounts, the audit trail under a grant, catalog import, concepts, the linking queue, and the classification worksheet out and in. Not included: PINs and enrolment codes, which are set inside the store. The commands stay.
(b) Stores, staff accounts and the audit trail only; catalog work stays on commands.
Answer (owner, 2026-12-23): (a).
Status: answered 2026-12-23 by the owner.

## Q-256 PRM-1, PRM-4: what a support account may do in the panel (slice 23)
Question (Claude, slice 23, 2026-12-23): by command, any enabled staff member can create a store or change its paid-through date; only the staff commands need a super admin.
Options (Claude). Recommended first.
(a) Support sees the store list, does the catalog linking work, and reads an audit trail under a grant. Only a super admin creates stores, changes billing or the activity summary, manages staff, and imports the catalog or classifications. The commands keep their present checks.
(b) As the commands: support does everything except staff accounts.
Answer (owner, 2026-12-23): (a).
Status: answered 2026-12-23 by the owner.

## Q-257 PRM-4, REC-5: a dashboard for the super admin (slice 23)
Question (owner, 2026-12-23, after the dev test): the panel needs a dashboard for the super admin with figures such as how many stores there are. The owner left the choice of figures to Claude, and asked for it before the PR.
Choice (Claude): stores by billing state and the payments due next; counters enrolled and those not synced for 24 hours; open support access; the catalog work waiting; and what needs attention, from the monitoring checks. No sales, stock or khata figures: PRM-4 keeps business data behind a support grant. No growth over time: a store's creation date is not stored.
Status: asked for by the owner 2026-12-23; figures accepted at their dev test the same day.

## Q-258 PRM-1, ACC-1, ACC-5: money figures on the store dashboard
Question (Claude, 2026-12-23): the store back office opens on an empty page; the owner asked for a useful one at the slice 23 dev test. Which money figures should people with the `reports` permission see? They can already open all of these on the report pages.
Options (Claude). Recommended first.
(a) Today so far and yesterday: number of bills and net takings (after returns and voids); total khata owed to the store and total owed to distributors; each links to its report. Profit stays on the Daily report, since a first page is often open where others can see it.
(b) As (a), with today's and yesterday's margin.
(c) Today's and yesterday's bills and net takings only.
Answer (owner, 2026-12-23): (a).
Status: answered 2026-12-23 by the owner.

## Q-259 PRM-1: work waiting on the store dashboard
Question (Claude, 2026-12-23): which counts of waiting work should it show, each only to a role with the permission for that screen, and linking to it?
Options (Claude). Recommended first.
(a) Stock out, negative, expiring within the store's margin and never counted; deliveries with no invoice after 48 hours; items in quarantine; recalled batches to pull; counters not synced for 24 hours; differences found by the last reconciliation.
(b) The stock figures, quarantine and recalls only.
Answer (owner, 2026-12-23): (a).
Status: answered 2026-12-23 by the owner.

## Q-260 PRM-1, PRM-5, STK-7: the store dashboard for QPs and cashiers
Question (Claude, 2026-12-23): by default neither role has any of the permissions of Q-258 and Q-259. What should their first page show?
Options (Claude). Recommended first.
(a) QP: controlled medicines never counted, and links to Prescriptions, Controlled register and Substitutions, with no patient details; the owner and managers see this section too. Cashier: a short note that their work is at the counter. A permission the owner gives either role adds its figures.
(b) The short note for both, unless their role is given a permission.
Answer (owner, 2026-12-23): (a).
Status: answered 2026-12-23 by the owner.

## Q-261 TEN-4: the shortest store password
Question (Claude, 2026-12-28, after testing the whole product): the back office accepts a one-character password for a new user, and it will be on the internet.
Options (Claude). Recommended first.
(a) At least 8 characters, as the Netrex "New store" form already asks.
(b) At least 12, as for Netrex staff.
Answer (owner, 2026-12-28): (a).
Details (Claude): `users` passwords have at least 8 characters wherever one is set: creating a user, creating a store (panel and `tenants:create`), and every change.
Status: answered 2026-12-28 by the owner.

## Q-262 PRM-1, TEN-4: changing and resetting a password
Question (Claude, 2026-12-28, after testing the whole product): nothing changes a store user's password after it is set; a forgotten or leaked one means a new account.
Options (Claude). Recommended first.
(a) Everyone changes their own (with the current one); the owner resets anyone else's in the store; an owner who forgets theirs gets a link by email. Needs working email on the live server.
(b) The same, but Netrex sets a temporary password for a locked-out owner, who could then be signed in as without support access.
Answer (owner, 2026-12-28): (a).
Details (Claude): The link goes only to an enabled owner of the store whose address was opened, and the page never says whether the email exists. The link's token is kept in the cache, so no table is added; it works once and for 60 minutes. A changed password ends the user's other sessions. Each change is an audit event (`user.password`) without the password.
Status: answered 2026-12-28 by the owner.

## Q-263 PRM-4: Netrex staff signing in to a store
Question (Claude, 2026-12-28, after testing the whole product): a staff member with the owner's grant signs in on the store's page with a password alone, while the Netrex panel also asks for the authenticator code (Q-254).
Options (Claude). Recommended first.
(a) Ask for the code there too. Staff with no code set one up on the Netrex panel first.
(b) Password only.
Answer (owner, 2026-12-28): (a).
Details (Claude): A wrong code, there or on the panel, is logged like a wrong password.
Status: answered 2026-12-28 by the owner.

## Q-264 STK-3, STK-7: amounts typed in paisa in the back office
Question (Claude, 2026-12-28, after testing the whole product): invoice rates, discounts and taxes, trade prices and a new product's MRP are typed in paisa, so Rs 129 is easily saved as Rs 1.29, and a posted invoice cannot be edited.
Options (Claude). Recommended first.
(a) Rupees on every store screen and in the store's price CSV, whose header becomes `gtin,trade_price_rs`; a file with the old header is refused with a clear message. A rate above the pack's MRP shows a warning.
(b) The screens only; the CSV stays in paisa.
Answer (owner, 2026-12-28): (a).
Details (Claude): Amounts are still stored as integer paisa; services still take paisa, except the CSV. The Netrex catalog file stays in paisa.
Status: answered 2026-12-28 by the owner.

## Q-265 ACC-2, STK-7: a first count of 0 shows as a reconciliation difference
Question (Claude, 2026-12-28, after testing the whole product): a first count takes its cost from the trade price of that day, which is not kept. For a count of 0 the nightly replay cannot work the rate out, and reports a difference that is not one.
Options (Claude). Recommended first.
(a) Keep the rate each first count used on its line: two nullable columns, `stock_count_lines.rate_amount_paisa` and `rate_units`.
(b) Leave these products out of the stock value check, which could hide a real difference.
Answer (owner, 2026-12-28): (a).
Details (Claude): A line from before the change has no rate; the replay then uses the product's trade price today.
Status: answered 2026-12-28 by the owner.

## Q-266 PRM-2, Q-127, Q-157: the message for a discount above the limit
Question (Claude, 2026-12-28, after testing the whole product): the counter says "A manager must approve more", but nobody can (Q-157 point 3).
Options (Claude). Recommended first.
(a) Say what can be done: use a promo code, or ask the owner to change the limit. Approval at the counter still waits for a pilot to ask.
(b) Build approval with a PIN.
Answer (owner, 2026-12-28): (a).
Status: answered 2026-12-28 by the owner.

## Q-267 ACC-4, SYN-6: a pay-out larger than the cash in the drawer
Question (Claude, 2026-12-28, after testing the whole product): the counter saves a pay-out of more cash than the shift can hold.
Options (Claude). Recommended first.
(a) Warn with the expected cash, and let the cashier confirm.
(b) Refuse it.
Answer (owner, 2026-12-28): (a).
Details (Claude): The counter only warns; nothing is added to the document or the server.
Status: answered 2026-12-28 by the owner.

## Q-268 ACC-4, SAF-2, RET-1, RET-3: cash bills with paisa
Question (Claude, 2026-12-28, after testing the whole product): a cash bill of Rs 17.70 asks for Rs 17.70, and paisa coins are not used. The contract already has `cash_rounding_paisa`; the counter always sends 0.
Options (Claude). Recommended first.
(a) The cash part rounds down to the whole rupee, so a bill never goes above its MRP total. Cash refunds round down too. A void or cancellation gives back exactly what was paid.
(b) Round to the nearest rupee; bills rounded up go above MRP and are flagged (SAF-2).
(c) Leave it.
Answer (owner, 2026-12-28): (a).
Details (Claude): Only a bill with a cash payment is rounded, and only by its cash part's paisa; card, wallet and udhaar amounts are exact. An exchange rounds what it collects down, and what it pays back down. **Contract amendment**: `sale_void` and `sale_cancel` gain an optional `cash_rounding_paisa` (0 when absent), so `total_paisa` is minus the lines refunded plus the rounding; schema_version stays 1, since no store is live. `/sync/state` is unchanged: a bill's rounding is its `total_paisa` less its lines' `paid_paisa`.
Status: answered 2026-12-28 by the owner.

## Q-269 ACC-1, Q-128, Q-150: phone numbers typed with +92
Question (Claude, 2026-12-28, after testing the whole product): the counter refuses +923001234567. Q-150 kept phones as their digits, with no +92 rewriting.
Options (Claude). Recommended first.
(a) Accept +92, 0092 and 92 before a mobile number and keep it as 03..., so one person cannot get two accounts. Replaces that part of Q-150.
(b) Keep refusing it, with a clearer message.
Answer (owner, 2026-12-28): (a).
Details (Claude): The counter rewrites it before searching or saving; the back office's customer form does the same. The server still stores what a document carries.
Status: answered 2026-12-28 by the owner.

## Q-270 PRM-1: the bill panel on small screens
Question (Claude, 2026-12-28, after testing the whole product): at 1280 x 800 only about 2 medicines of the current bill show, because the payment part takes the space.
Options (Claude). Recommended first.
(a) On a short window the promo code hides behind a small link beside "Split payment", and the spacing is tighter. A small change to the approved design.
(b) Leave it until it is seen on the Windows PC.
Answer (owner, 2026-12-28): (a).
Status: answered 2026-12-28 by the owner.

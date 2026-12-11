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
Status: answered 2026-12-10. Typed references only for now. Photographed prescriptions come with the prescriptions slice as `schema_version` 2 of the sale, plus an upload endpoint. sale.schema.json keeps a note.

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

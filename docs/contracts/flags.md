# Flag codes, review reasons and posting-fact categories (contract)

Status: frozen 2026-12-11 (slice 1); amended 2026-12-11 by Q-042, Q-055, Q-068, Q-080 and Q-081, 2026-12-12 by Q-094, Q-095, Q-097 and Q-101, and 2026-12-15 by Q-181. Changes need a questions.md entry. These lists are fixed: code that raises or stores a value not listed here is a contract violation. Adding a value needs a change to this file.

Flags are stored in `document_flags` and posting facts in `posting_facts`, both referencing `documents`. Review reasons are stored in `document_postings.review_reason` (core-tables.md).

A sale that decodes, matches its clear-text envelope and passes schema validation always posts (unless it is held behind a document under review). Anything else wrong with its content is a flag, never a rejection (TXN-1, D2).

## 1. Flag codes

A flag never blocks posting. A flagged document posts and its `document_postings.status` is `posted_flagged`.

| Code | Raised when | Applies to | Level | Rule |
|---|---|---|---|---|
| `SEQUENCE_GAP` | A device's sequence (within one install epoch) has a gap that has not filled after the timeout; posting continues past it | any device document | document | TXN-1 |
| `UNKNOWN_PRODUCT` | A line references a product the server does not know; the line posts against a suspense product | sale | line | TXN-1 |
| `UNKNOWN_CUSTOMER` | The document references a customer the server does not know; it posts against a suspense customer | sale, khata_payment (Q-158), return, sale_void, sale_cancel (Q-162) | document | TXN-1 |
| `DUPLICATE_RECEIPT_NUMBER` | A receipt number already posted for the tenant arrives on a different document; it still posts | sale | document | SYN-3 |
| `SEQUENCE_FORK` | Two different documents arrive for the same (device, install epoch, sequence). Stage 2 posts them in inbox order (`inbox.id`); the first posts normally and every later one posts with this flag, `details` `{"other_doc_id": …, "other_inbox_id": …}` naming the first. The first document is never changed (Q-080) | any device document | document | SYN-7 (Q-080) |
| `NEGATIVE_STOCK` | A sale line posts below zero saleable stock without an override or sell-through, whether captured offline or from two online counters racing; it still posts. Not raised for an uncounted product, whose quantity is unknown (STK-7, Q-097) | sale | line | STK-5, STK-7, TXN-1 (Q-097) |
| `STOCK_OVERRIDE` | An online sale line sold beyond stock under a manager override (`approval_ref`) | sale | line | STK-5 |
| `SELL_THROUGH` | An online sale line sold beyond stock because the store has sell-through switched on | sale | line | STK-5 |
| `EXPIRED_BATCH_SOLD_OFFLINE` | A sale line names a batch whose expiry is before the sale's date (Asia/Karachi date of `occurred_at`): the counter let it through before it knew, or with its trusted clock behind. A scanned batch not on the server uses its scanned expiry. It still posts (Q-202) | sale | line | SAF-1 |
| `RECALLED_BATCH_SOLD_OFFLINE` | A sale line names a batch, by id or by scanned number, that a recall of its product covers: recorded at or before `occurred_at` and not withdrawn by then. The counter did not know yet. It still posts; `details` `{"recall_id": …, "number": …}` (Q-224) | sale | line | SAF-1 |
| `BATCH_NOT_CONFIRMED` | A sale line without a batch, for a product that had a batch recalled at `occurred_at` (Q-224), or expired or within the store's expiry margin on the sale's date (Asia/Karachi date of `occurred_at`): first received or sighted at or before `occurred_at` and not confirmed gone at posting (sync-api.yaml BatchItem `confirmed_gone`). Raised whether the cashier chose "not in this list" or the counter did not know; `details` `{"batch_ids": [...]}` (Q-202) | sale | line | SAF-1 (Q-190, Q-202) |
| `MRP_TOLERANCE_EXCEEDED` | The bill total exceeds the exact total from pack MRPs by more than zero and at most Rs 1 | sale | document | SAF-2 |
| `MRP_EXCEEDED` | The bill total exceeds the exact total from pack MRPs by more than Rs 1; it still posts and is shown to the owner | sale | document | SAF-2, TXN-1 |
| `CAPTURE_INCOMPLETE` | A line's `capture_level` is lower than the product's classification requires at posting, under the rule version in force (for example, the device catalog was stale). `details` records that rule version's `code`. A product with no concept, or whose concept has no classification under the rule version in force, requires `acknowledgement` (Q-055). Also raised when a full record names a `prescriber_id` or `patient_id` the server does not know. `details` `{"rule_version": …, "required": …, "captured": …}`, with `"unknown": ["prescriber", "patient"]` as they apply; never a patient detail (slice 22b) | sale, return (new line) | line | RX-1, RX-2, TXN-1 (Q-027, Q-055) |
| `TENDER_MISMATCH` | The tenders do not add up to `total_paisa` (raised at posting from slice 6, Q-068) | sale | document | ACC-4, TXN-1 |
| `CREDIT_LIMIT_EXCEEDED` | An udhaar tender takes the customer's khata balance over the credit limit; it still posts (raised at posting from slice 6, Q-068) | sale | document | SYN-1, ACC-1 (Q-021) |
| `NO_COST` | A sale line's product has no cost rate and no trade price in the branch (for example the suspense product, a provisional item, or a product not yet activated); it posts with no COGS and is listed for the owner (Q-101) | sale | line | STK-3 (Q-101) |
| `UNLINKED_PRODUCT` | A line sells a product not yet linked to a medicine concept (`products.concept_id` null at posting); it sells as medicinal. `details` `{"product_id": …}` (Q-211) | sale | line | CAT-3 |
| `PROVISIONAL_ITEM` | A line sells a provisional item (product not in the catalog). Stock moves against the suspense product (Q-038). `details` `{"client_uuid", "scan_code", "name", "quantity_base_units", "pack_mrp_paisa", "matches_product_id"}`: `scan_code` and `name` null when not sent; `matches_product_id` the catalog product whose pack has that GTIN at posting, else null; the line still posts as sent (Q-214) | sale | line | CAT-3 |
| `PROVISIONAL_NAME_ONLY` | A provisional item was entered by name only, without a scan; raised with `PROVISIONAL_ITEM` on the same line; listed for the owner daily on "New items sold" and counted in the daily digest (Q-214, Q-215). `details` `{"name": …}` | sale | line | CAT-3 |
| `QUICK_RECEIVE_UNMATCHED` | A quick-receive has no matching invoice 48 hours after receipt; raised once by an hourly scheduled job (Q-095) | quick-receive | document | STK-6 (Q-095) |
| `LICENCE_RESTRICTION` | A product's licence restriction does not fit the store's licence; shown to the owner only, never blocks | purchase, sale | line | STK-6 |
| `DOUBLE_REFUND` | Returns, voids and cancellations of a sale line together exceed what was sold, as when the same receipt is refunded at two counters; the return still posts (Q-162) | return, sale_void, sale_cancel | line | RET-1 |
| `APPROVAL_MISSING` | The document's `approval_id` names no approval of this tenant, or one for another action or device, or one already used by another document; it still posts (Q-162) | return, sale_void | document | PRM-2, RET-2, RET-3 |
| `WEAK_APPROVAL` | A no-invoice return was approved offline with a manager's PIN; listed for the owner | return | document | RET-2 |
| `SELF_APPROVAL` | The approver is the user who started the action (allowed when their role has the permission, Q-162); appears on the exception report | any approved action | document | PRM-2 (Q-162) |
| `LATE_SHIFT_CLOSE` | A `shift_close` whose `closed_at` local date (Asia/Karachi) is later than the shift's business date; it still posts (Q-071, Q-081) | shift_close | document | SYN-8 (Q-071, Q-081) |
| `LATE_DOCUMENT` | The document's business date is a day that has already closed: the nightly job closed it once its shifts had closed, or two days after it (core-tables.md §19e, Q-181); it still posts and is listed below the closed day | any document | document | ACC-5 (Q-181) |
| `LATE_REGISTER_ENTRY` | A controlled register entry arrived after later entries were numbered: a movement of the same medicine that happened later already has a number (Q-243). `details` `{"number": …}` | sale, return (new line) (controlled line) | line | SAF-4 |
| `REGISTER_DISCREPANCY` | A controlled sale posted with missing stock and a discrepancy entry was written (Q-244). `details` `{"number": …, "missing_base_units": …}`, the discrepancy entry's number | sale, return (new line) (controlled line) | line | SAF-4 |
| `REGISTER_REISSUED` | After a server restore, register numbers were reassigned and the affected printout is marked "reissued": the sale happened before the current `server_epoch` started and was numbered after it (Q-247). `details` `{"number": …}` | sale, return (new line) (controlled line) | line | SAF-4 |
| `SUBSTITUTE_NOT_CONFIRMED` | A line sold in place of another brand names a confirming user who is not a qualified person of the store: unknown, another role at posting, or disabled before the sale (Q-252). It still posts. `details` `{"requested_product_id": …, "confirmed_by_user_id": …}` | sale | line | SAF-3, PRM-3 |

There are no QP duty or QP presence flags (PRM-3, D5).

## 2. Review reasons

Review reasons are not flags. A document under review is not posted. The reason is stored in `document_postings.review_reason` and the status is `review` (or `held` for dependents).

| Reason | Meaning | Rule |
|---|---|---|
| `UNDECODABLE` | The document bytes cannot be decoded with any known decoder for their `doc_type` and `schema_version`. This includes bytes that are valid JSON but fail validation against the schema for that `doc_type` and `schema_version` (for a sale, `sale.schema.json`) | TXN-1, TXN-4 |
| `ENVELOPE_MISMATCH` | The clear-text transport fields differ from the decoded envelope | TXN-1 (Q-003) |
| `HELD_DEPENDENT` | The document depends on a document under review; it is held, not failed, and posts when that one is resolved (status `held`) | TXN-1 |
| `POSTING_FAILED` | Posting failed 5 times with errors that are not temporary (SQLSTATE 40001, 40P01 and connection errors retry without counting). The error is logged and the device's later documents keep posting; once resolved, the document posts out of order | TXN-1 (Q-042) |

A hash conflict (same `doc_id`, different hash) is not a review reason. It is recorded in `sync_conflicts` and the original document is unaffected (TXN-2, Q-012).

## 3. Posting-fact categories

A posting fact is an immutable amount derived at posting: (document_id, line, product, category, amount_paisa). Reports read these facts; R3 maps them to accounts (STK-3, ACC-6). Amounts are integers in paisa.

| Category | Meaning | Rule |
|---|---|---|
| `COGS` | Cost of goods sold for a sale line, at the weighted average when the sale posts. This is the line's stored cost | STK-3, TXN-3 (Q-006) |
| `COGS_REVERSAL` | Cost reversed for a returned line, at the original line's cost | RET-1 (Q-014) |
| `COST_VARIANCE` | Cost difference on negative units when a receipt arrives into counted zero or negative stock, and the remainder of a quick-receive true-up | STK-3, STK-6 |
| `QUICK_RECEIVE_TRUE_UP` | The part of a quick-receive cost difference that adjusts the average (lesser of quick-received quantity and on-hand stock) | STK-6 |
| `PURCHASE_RETURN_VARIANCE` | On a credited line of a return to a distributor: the cost held less the credit (net of its sales tax for a registered store); positive is a loss. The line keeps its reason (Q-171, Q-175, Q-178) | RET-4 |
| `COUNT_VARIANCE` | Value of a count difference, including adjustment by bills that happened before the count but posted after it, except for a product's first count (Q-104) | STK-10 (Q-014) |
| `OPENING_BALANCE` | Value of opening stock set at first count or through the opening stock document, including adjustment by bills that happened before a first count but posted after it (Q-104) | STK-7 (Q-014) |
| `INPUT_TAX` | Purchase tax on an invoice line under the `registered` tax profile; recoverable, so left out of cost (D10, Q-094). Negative for the sales tax in a distributor's credit (Q-178) | D10, STK-3 (Q-094), RET-4 |
| `WRITE_OFF` | Value of returned stock written off from quarantine, at the quarantine lot's cost (Q-162) | RET-1, STK-4 |
| `CASH_ROUNDING` | Cash rounding recorded on a bill; written at posting when `cash_rounding_paisa` is not zero (from slice 6, Q-068) | ACC-4 (Q-014) |

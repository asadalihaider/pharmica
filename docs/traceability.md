# Requirement-to-test traceability

Every rule ID needs at least one test named after it (e.g. `test_STK_3_receipt_into_negative_stock`). CI fails if a rule ID has none (ENG-1).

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
| RET-1–RET-4 | Offline return links any counter's receipt within 90 days; stock re-enters at original line cost; offline refund cap; double refund flagged; no-invoice return and void approved online by a user with the permission (Q-162); purchase-return variance; expiry credit posts as purchase return | I |
| ACC-1–ACC-5 | Sub-ledgers update with the document; reconciliation finds injected mismatch; unregistered profile prints no tax; split tenders, pay-outs and rounding recorded; late documents marked | I |
| PRM-1–PRM-6 | Role matrix; approvals by permission, online, self-approval flagged for the exception report (Q-162); controlled entries record dispensed by with no QP flag; cashier creates but cannot browse patient data; support access logged; lease never runs past paid-through plus grace | I |
| LOC-1 | Counter language English or Urdu from settings; right to left in Urdu; medicine names, amounts and receipts stay English | U |
| LOC-2 | A refusal marks the field at fault red with a message under it and focuses it; error toasts hide after 6 seconds or when that field is edited | U |
| SAF-1 / SAF-2 | Confirmed expired or recalled batch blocked; expiry uses the later of PC clock and last server time; line price computed from pack MRP and rounded once; Rs 1 tolerance flagged | U, I |
| SAF-3 | Salt search only adds; a substitute has the same verified concept and needs a QP's own confirmation, offline too; the brand asked for, the QP and who dispensed are recorded; a confirmer who is not a QP is flagged | U, I |
| SAF-4 | Offline controlled entry gets its number at posting; late entries marked; printed balances unchanged; after a restore numbers are reassigned and marked reissued; missing stock posts a discrepancy entry; balance equals stock | I |
| SAF-5 | Patient data only visible to the QP, manager and owner; access logged; none in logs | I |
| CAT-1–CAT-3 | Batch MRP authoritative; classification only through a verified link; store edits cannot change regulatory fields; a known scan cannot be sold as provisional; name-only provisional items capped and listed | I |
| RX-1 | Each capture level enforced at the counter, online and offline | I |
| RX-4 / RX-5 | Offline prescriber and patient travel inside their first document; recall drives the pull list | I |
| AUD-1 | App role cannot change audit rows; refusals logged despite rollback; windowed chain detects an altered row; fingerprints reach every owner by email; trail read by Netrex only under a grant | I |
| TEN-1–TEN-4 | Raw SQL as the app role sees one tenant; job context never leaks; request IDs ignored; wrong subdomain refused | I |
| TXN-1–TXN-5 | Signed document acknowledged at the inbox; fuzz test: every decodable signed sale posts; bad signature rejected; dependents of a reviewed document held; device documents post in sequence; sweeper re-queues unposted rows; duplicates return original; old schemas decode | I, C |
| SYN-1–SYN-9 | Offline scope enforced; power cut or disk loss loses nothing; journal unreadable on the device and its failure never blocks; restored disk gets a new epoch; lease measured from server time lapses only at shift close; state response re-applies documents above the posted-through mark; clock confirmation at shift open; update rollback works | I, H |
| REC-1–REC-5 | Timed restore within 4 hours; forced WAL segment every 60 seconds; restore report states the lost window; alerts fire | R, I |
| ENG-2 / ENG-3 / ENG-4 | Accountant sign-off recorded; 200-run speed test; capacity test passes | G, H |

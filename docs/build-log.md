# Build log

State file for the orchestrated build (see "Orchestrated build" in `CLAUDE.md`). Re-read it after any context reset.

Branches: one per slice off `main`, small commits, a PR per slice; the next slice starts only after the PR is merged (CLAUDE.md, owner rule).

## Status

| # | Slice | State | Commit |
|---|---|---|---|
| 1 | Contracts | done (before orchestrated mode) | cd029bc |
| 2 | Foundation | done (before orchestrated mode) | 641df5a |
| 3 | Walking skeleton | merged 2026-12-11 (asadalihaider/pharmica#1) | b4addc8 |
| 4 | Shell skeleton | merged 2026-12-11 (asadalihaider/pharmica#2); manual acceptance pending on Windows | 892d9d4 |
| 6 | Khata, tenders and cash closing | merged 2026-12-11 (asadalihaider/pharmica#4); manual acceptance pending on Windows | cfe5189 |
| 6b | Customer selection | merged 2026-12-11 (asadalihaider/pharmica#5); manual acceptance pending on Windows | 6586884 |
| 7 | Offline hardening | merged 2026-12-12 (asadalihaider/pharmica#6); manual acceptance pending on Windows | a18d917 |
| 5a | Costing and purchases | merged (7c6c3bf) | |
| 5b | Opening stock and counts | merged (85e369c) | |
| 8 | Store setup | merged | |
| 9 | POS screens | merged (asadalihaider/pharmica#14); manual acceptance pending | b6504e9 |
| 10 | Customers by phone, promo codes, Urdu, own profile, pack names | merged (asadalihaider/pharmica#15); manual acceptance pending on Windows | 0c0680c |
| 11 | Counter error handling, customers and khata payments | merged (asadalihaider/pharmica#16); manual acceptance pending on Windows | 1de9436 |
| 12 | Returns, exchanges, voids and cancellations | merged (asadalihaider/pharmica#17) | |
| 13a | Batches at receiving and the counter's shelf MRP | merged (asadalihaider/pharmica#18) | |
| 13b | Stock screen, batch search, shelf checks and returns to a distributor | merged (asadalihaider/pharmica#19) | 2a254bc |
| 14 | Reports and reconciliation | merged (asadalihaider/pharmica#20) | 16fae9c |
| 15 | Users, permissions and audit | merged (asadalihaider/pharmica#21) | df91716 |
| 21 | Rule coverage | merged (asadalihaider/pharmica#24) | ed9bbf0 |
| 22a | Batch pick and expiry block | merged (asadalihaider/pharmica#25) | 50d2efd |
| 16a | Monitoring, backup scripts and runbook | merged (asadalihaider/pharmica#26) | |
| 18 | Catalog linking and provisional items | merged (asadalihaider/pharmica#27) | 5c2f90f |
| 20 | Unpaid stores | merged (asadalihaider/pharmica#28) | |
| 25 | Recalls | merged (asadalihaider/pharmica#29) | |
| 19 | Medicine classification | merged (asadalihaider/pharmica#30) | 8715b85 |
| 22b | Prescription capture and records | merged (asadalihaider/pharmica#33) | |
| 22c | Controlled register | merged (asadalihaider/pharmica#34) | |
| 24 | Substitute suggestions by salt | PR open, waiting for the owner's merge | |

Order: 4, 6, 6b, 7, 5a, 5b, 8 (Q-099).

Current slice: 24 (branch `slice-24-substitutes`, base 0222209, main after PR #34), brought forward from "after pilots" by the owner asking to start it on 2026-12-22; 22d stays on hold. Q-249 to Q-252 answered (a) by the owner, 2026-12-22. 16b and 17 follow once the VPS is bought (Q-205). From slice 11 Claude builds directly in the main session (Q-157).

## Arbiter answers pending owner review

- Q-103 (earlier tests that sell unpriced products are wrong after Q-101; fixed in "Slice 5a tests (fix 3)").

## Slices

### Slice 4: Shell skeleton (SYN-2, SYN-3, SYN-5)

Base commit: 22aac7c. State: stopped before the plan and test list.

Hard stops hit on 2026-12-11:

- Arbiter ESCALATE on Q-047 (journal tenant key and which slice builds the journal), Q-048 (database key recovery wrap), Q-049 (branch code for the receipt number), Q-050 (whether slice 4 builds `/devices/register` and `/sync/state`).
- Dependencies outside the named stack, awaiting the owner's approval (none added yet):
  - Rust: `rusqlite` with `bundled-sqlcipher` (encrypted SQLite), `ed25519-dalek` (Q-001 signing), `keyring` (Windows secure storage), `reqwest` (HTTPS to the sync API), `sha2`, `uuid`, `base64`, `rand`; for raw ESC/POS to a Windows printer, the `windows` crate (winspool).
  - Journal encryption crate depends on Q-047 (for example `crypto_box` for X25519 sealed boxes).
  - Front end and tests: `vite`, `vitest`, `@testing-library/react`, `jsdom` alongside React, TypeScript and `@tauri-apps/api`.

Manual acceptance pending (Windows 10 or 11): silent receipt printing, cash drawer kick, install of the shell.

Resumed 2026-12-11 after the owner answered Q-047–Q-050 (c7b128e: `branch_code` on RegisterResponse; journal and key backup moved to slice 7) and approved the dependencies listed above, with `rusqlite` using `bundled-sqlcipher-vendored-openssl`, `reqwest` with `rustls-tls` and default features off, and printing on the Mac through a test double. `crypto_box` is approved for slice 7 only.

Stopped again at planning on 2026-12-11: arbiter ESCALATE on Q-051 (new device code), Q-052 (`created_by_user_id` for command-line codes), Q-053 (rate-limit numbers), Q-054 (state change and deletion tracking; product and branch scope).

Resumed 2026-12-11 after the owner answered Q-051–Q-054 (8499615).

#### Plan

Base commit: 8499615. Rules in scope: SYN-2 (SQLite full-sync save before printing, database key in secure storage; Q-047), SYN-3, SYN-5. SYN-7 tests only for the registration parts built here; SYN-7 stays `not_yet` (Q-050).

Server (`server/`):

- Migrations: `enrolment_codes` and `find_enrolment(code_hash)` as in core-tables.md; `change_xid xid8` with trigger and index on `products`, `packs`, `batches`, `stock_balances` (Q-054). Grants as contracted.
- `App\Modules\Devices`: enrolment code creation (8 characters, peppered SHA-256, retry on unique violation up to 5 times, 15-minute expiry, optional bound device in the same branch), registration (find_enrolment, set tenant, atomic claim, unbound: new device `W{n}` under `SELECT … FOR UPDATE` on the branch row; bound: next epoch on the same device and revoke the previous epoch's token; `device_epochs` row and new device token in one transaction). Response per RegisterResponse including `branch_code`.
- `POST /devices/register` (no token) with Laravel rate limiter on Redis: 10 per IP per minute, 5 per code per 15 minutes, both 429 (Q-053). Errors carry ServerMeta.
- Artisan `devices:enrolment-code {tenant} {branch} {--device=} {--user=}`; `--user` required, manager or owner of that tenant (Q-052).
- `App\Modules\Sync\StateFeed` and `GET /sync/state` (device token): full state without cursor; with cursor, rows with `change_xid >= cursor`; cursor from `pg_snapshot_xmin(pg_current_snapshot())` in the same read transaction (opaque string to the device). Products and packs: whole global catalog; batches and stock_snapshot: the device's branch; `pack_prices`, `credit_limits`, `deletions`: empty arrays; `posted_through` per (device, install epoch) in the branch. ProductItem `capture_level` and `controlled` from the concept's classification under the rule version in force; `presumed_gone` and `recalled` are false until their sources exist (STK-2, RX-5 slices).

Shell (`pos/`, new): Tauri 2 + React + TypeScript (Vite), Rust crate in `pos/src-tauri`.

- Encrypted SQLite through `rusqlite` with SQLCipher, `PRAGMA synchronous = FULL`; the 32-byte database key is created once and kept in secure storage (`keyring`; a `KeyStore` trait with an in-memory double for tests).
- Registration: enrolment code entry, Ed25519 key pair (`ed25519-dalek`), private key in secure storage, identity (device id, branch code, device code, install epoch, token) stored.
- Sale: one sale screen (scan or pick a pack from synced state, quantity, cash tender), builds the envelope and sale body per envelope.md and sale.schema.json (integer paisa and base units), UUIDv7 `doc_id`, next `device_sequence` (restarts at 1 per epoch, no gaps), receipt number `B2-W3-E2-000453` (sequence zero-padded to 6), signs the exact bytes, saves bytes and signature in one committed transaction before printing. A minimal device shift (`shift_id`, business date = local date) only to fill the envelope; shift open and close and clock checks are SYN-6 and SYN-8.
- Printing: a `Printer` trait; ESC/POS receipt bytes; Windows raw printing through `windows` (winspool); tests use a recording double.
- Sync: `POST /sync/documents` in batches of at most 100 via `reqwest` (rustls); acknowledgements stored; unacknowledged documents kept and re-sent with the exact same bytes; acknowledged documents purged after 14 days; on a server epoch change, re-send everything held and pull full state; `/sync/state` cursor stored and applied; own documents above `posted_through` re-applied to local stock. HTTP behind a `Transport` trait with a double in tests.
- Commands: POS tests `cd pos && npm test && (cd src-tauri && cargo test)`; lint gains `cd pos && npx tsc --noEmit && (cd src-tauri && cargo fmt --check && cargo clippy -- -D warnings)`. CI gets a POS job.

#### Approved test list

Server, `tests/Feature/Devices/RegistrationTest.php`:

- `test_SYN_3_unbound_code_creates_device_with_epoch_1_and_code_w1`
- `test_SYN_3_new_device_code_is_one_above_highest_ever_issued_in_branch`
- `test_SYN_3_concurrent_unbound_registrations_get_distinct_codes`
- `test_SYN_3_bound_code_gives_same_device_next_epoch_and_revokes_old_token`
- `test_SYN_3_register_response_carries_branch_code_device_code_and_epoch`
- `test_SYN_3_tenant_and_branch_come_from_code_not_request`
- `test_SYN_3_documents_signed_under_earlier_epoch_still_verify_after_reenrolment`
- `test_SYN_3_lock_function_refuses_other_tenants_branch` (Q-056, fix 2)
- `test_SYN_7_enrolment_code_is_single_use`
- `test_SYN_7_expired_or_unknown_code_returns_422`
- `test_SYN_7_concurrent_claims_of_one_code_register_once`
- `test_SYN_7_registration_rate_limited_per_ip`
- `test_SYN_7_registration_rate_limited_per_code`
- `test_SYN_7_enrolment_code_stored_only_as_peppered_hash`
- `test_SYN_7_find_enrolment_returns_only_tenant_and_code_id`
- `test_SYN_7_malformed_register_request_returns_400`

Server, `tests/Feature/Devices/EnrolmentCodeCommandTest.php`:

- `test_SYN_7_enrolment_code_command_prints_code_for_manager_or_owner`
- `test_SYN_7_enrolment_code_command_refuses_other_users`
- `test_SYN_7_enrolment_code_command_refuses_device_from_another_branch`

Server, `tests/Feature/Sync/StateTest.php`:

- `test_SYN_5_full_state_without_cursor`
- `test_SYN_5_incremental_pull_returns_rows_changed_since_cursor`
- `test_SYN_5_state_cursor_never_misses_a_late_committing_transaction`
- `test_SYN_5_change_xid_set_by_trigger_on_insert_and_update`
- `test_SYN_5_products_and_packs_are_whole_global_catalog`
- `test_SYN_5_stock_snapshot_covers_device_branch_only`
- `test_SYN_5_empty_lists_for_pack_prices_credit_limits_and_deletions`
- `test_SYN_5_posted_through_per_device_and_epoch_in_branch`
- `test_SYN_5_state_requires_device_token`
- `test_SYN_5_malformed_cursor_returns_400`
- `test_SYN_5_unclassified_product_sent_as_acknowledgement` (Q-055, fix 1)
- `test_SYN_5_classification_change_resends_product` (Q-055, fix 1)

Shell, Rust (`pos/src-tauri`):

- `test_SYN_2_sale_saved_and_synced_to_disk_before_print`
- `test_SYN_2_save_failure_prints_nothing`
- `test_SYN_2_print_failure_keeps_saved_sale`
- `test_SYN_2_database_encrypted_at_rest`
- `test_SYN_2_database_key_created_once_in_secure_storage`
- `test_SYN_2_wrong_key_cannot_open_database`
- `test_SYN_3_registration_stores_identity_and_device_key`
- `test_SYN_3_receipt_number_is_branch_device_epoch_sequence`
- `test_SYN_3_sequence_starts_at_1_and_has_no_gaps`
- `test_SYN_3_sequence_restarts_at_1_for_new_epoch`
- `test_SYN_3_envelope_fields_and_signature_match_contract`
- `test_SYN_5_unacknowledged_documents_are_kept`
- `test_SYN_5_retry_resends_exact_same_bytes`
- `test_SYN_5_batches_hold_at_most_100_documents`
- `test_SYN_5_acknowledged_documents_purged_after_14_days`
- `test_SYN_5_server_epoch_change_resends_all_held_and_pulls_full_state`
- `test_SYN_5_state_cursor_stored_and_sent_on_next_pull`
- `test_SYN_5_own_documents_above_posted_through_reapplied_to_stock`

Shell, front end (Vitest):

- `test_SYN_2_sale_screen_shows_receipt_only_after_save_confirmed`
- `test_SYN_2_sale_screen_totals_are_integer_paisa`

Added by fix 3 (Q-059, Q-060):

- `test_SAF_2_line_amount_rounds_down`
- `test_STK_2_unconfirmed_batch_priced_at_lowest_mrp_on_hand`
- `test_STK_2_falls_back_to_reference_mrp`

Added by fix 4 (review round 2, ENG-1 checker counts Rust tests under `pos/`):

- `test_ENG_1_checker_counts_rust_tests`
- `test_ENG_1_checker_ignores_rust_names_in_line_comments_and_helpers`
- `test_ENG_1_checker_ignores_rust_tests_in_block_comments`
- `test_ENG_1_checker_ignores_ignored_rust_tests`

Added by fix 5 (Q-061):

- `test_STK_2_batch_mrp_prorated_from_largest_pack`

Manual acceptance pending (Windows 10 or 11): silent receipt printing on an 80 mm ESC/POS printer, cash drawer kick, install of the shell, database key in Windows Credential Manager.

#### Progress

- Tests committed: c6e02c3 "Slice 4 tests" (48 approved tests; 28 server tests fail on missing command, routes and `change_xid`; Rust tests fail to compile on missing API items; Vitest fails on missing `SaleScreen`; the 78 earlier tests pass). SYN-2, SYN-3, SYN-5 marked `required`; SYN-7 stays `not_yet`.
- Interfaces the tests fix are written in `pos/src-tauri/tests/support/mod.rs` and `pos/src/SaleScreen.test.tsx`. The Artisan command takes IDs: `devices:enrolment-code {tenant} {branch} --user= --device=`.
- Tooling treated as standard for the fixed stack (logged for owner review): `tauri-build` (build dependency of Tauri 2), `@types/react` and `@types/react-dom` (TypeScript types for React), `@testing-library/dom` (peer of `@testing-library/react`). The POS front end needs Node 22.12 or later (`pos/.nvmrc` = 24) for Vitest 5 and jsdom 31.
- Rate limiter: Laravel's `cache.limiter` store is Redis outside tests and the array store in tests (no Redis on this Mac).
- Stopped 2026-12-11 before the implementer: arbiter ESCALATE on Q-055 (classification tables, defaults for unlinked or unclassified products, change tracking for classifications).
- Owner answered Q-055 on 2026-12-11 (contract amendment). Plan addition: slice 4 creates `rule_versions` and `concept_classifications` as contracted, with `change_xid`; two tests added through "Slice 4 tests (fix 1)".
- Tests fix 1 committed: 82860f9 (Q-055 tests).
- First implementer run was stopped by the owner before any change. Second run stopped before writing code and reported two slice-2 tests that the contracted slice-4 tables break, plus the `FOR UPDATE` grant question. Arbiter: both tests wrong (Q-057, Q-058, pending owner review; to be fixed as "Slice 4 tests (fix 2)"); grant question ESCALATE (Q-056). Stopped 2026-12-11.
- Owner answered Q-056 (lock function, contract amendment) and confirmed Q-057, Q-058 on 2026-12-11. Next: "Slice 4 tests (fix 2)" for the two slice-2 tests and `test_SYN_3_lock_function_refuses_other_tenants_branch`, then the implementer.
- Tests fix 2: 8ecb491 (Q-057, Q-058 slice-2 tests; Q-056 lock test).
- Implementer done (uncommitted in the working tree): server 109/109, Rust 18/18, Vitest 2/2; pint, rules:check, checksums, tsc, cargo fmt and clippy clean. Posting does not read classifications yet, so the Q-055 posting default is not applied there.
- Review round 1 (2026-12-11), three blocking:
  1. `pos/src/SaleScreen.tsx`: displayed line amounts and total use JS `number` arithmetic (fractional, can pass 2^53). Code fix for the implementer.
  2. Line amount rounded half up (`pos.rs`, `SaleScreen.tsx`): SAF-2 leaves the direction open. Arbiter ESCALATE, Q-059.
  3. `pack_mrp_paisa` is the reference MRP, not the lowest batch MRP on hand (sale.schema.json, STK-2). Arbiter ESCALATE, Q-060.
  Minor: lines sent with rx `capture_level` `none` (will flag `CAPTURE_INCOMPLETE` once posting checks it); controlled products sellable without a batch; `captured_offline` means "last sync attempt failed"; enrolment code upper-cased before hashing.
- Implementer notes for the owner: a partial unique index `rule_versions_one_in_force` enforces "one in force" (Q-027); "in force" read as `in_force_from <= current_date`, so a future-dated version taking force by date alone re-sends nothing; Windows printing and keyring untested on Windows; server URL and printer name from `PHARMICA_API_URL` and `PHARMICA_PRINTER`; cashier ID typed by hand until SYN-7; `server_epoch` still the config value (Q-039).
- Stopped 2026-12-11 on Q-059 and Q-060.
- Owner answered Q-059 (round down; SAF-2 and sale.schema.json amended) and Q-060 on 2026-12-11. STK-2 partial, pricing only; batch tracking comes in its own slice. Rules in scope now add SAF-2 (line rounding) and STK-2 (pricing only). Next: "Slice 4 tests (fix 3)", then the implementer fixes review round 1, then review round 2.
- Tests fix 3: fe83fa4 (Q-059 rounding, Q-060 pricing). Implementer fixed round 1 (BigInt screen arithmetic, round-down lines, Q-060 pricing, server copy of the amended sale schema) and extended the ENG-1 checker to count Rust `#[test]` functions (STK-2 has only Rust tests). Server 109/109, Rust 21/21, Vitest 3/3, lint clean.
- Review round 2 (2026-12-11), two blocking:
  1. Batch MRP used unchanged as every pack's `pack_mrp_paisa` whatever its `pack_units`; no proration is defined. Arbiter ESCALATE, Q-061.
  2. ENG-1 checker extension not in the plan and untested. Orchestrator added it to the plan (needed for STK-2's Rust-only tests; ENG-1 "CI fails if a rule has no test"). Tests fix 4: 6b4e0c3, four ENG-1 Rust-path tests; the block-comment and `#[ignore]` cases fail against the current checker and go to the implementer.
  Minor: SAF-2 marked `required` with only the shell's line rounding built (no "partial" note); controlled products sell with no batch and rx `none`; `captured_offline` reading; `rule_versions_one_in_force` forbids storing a future-dated version.
- Stopped 2026-12-11 on Q-061. After the answer: implementer fixes the checker (block comments, `#[ignore]`) and the pack MRP, then review round 3.
- Owner answered Q-061 on 2026-12-11: option 1, batch MRP is for the largest current pack, prorated down to smaller packs (sale.schema.json amended). Next: "Slice 4 tests (fix 5)" with `test_STK_2_batch_mrp_prorated_from_largest_pack`, then the implementer (proration, server schema copy, ENG-1 checker block comments and `#[ignore]`), then review round 3.
- Tests fix 5: df78ac0 (Q-061 proration). Implementer fixed round 2: batch MRP prorated from the largest pack in i128; server schema copy; ENG-1 checker ignores Rust block comments and `#[ignore]` tests; SAF-2 registry note "line rounding only so far".
- Review round 3 (2026-12-11): no blocking. Minor: "largest current pack" read as all synced pack rows (Q-062, open, not blocking); the Rust checker skips but does not blank string literals, and misses a one-line `#[test] fn` (safe side); round-2 minors unchanged (controlled products sell without a batch; rx `none`; `captured_offline` reading; `rule_versions_one_in_force`).
- Result: server 113/113, Rust 22/22, Vitest 3/3; pint, rules:check (15 required rules), migration checksums, tsc, cargo fmt, clippy clean.
- STK-2 partial, pricing only; batch tracking comes in its own slice. SAF-2 partial, line rounding only.
- Manual acceptance pending (Windows 10 or 11): silent receipt printing on an 80 mm ESC/POS printer (WindowsPrinter, never compiled for Windows here), cash drawer kick, install of the shell, database key and device key in Windows Credential Manager.

### Branch and PR correction (2026-12-11)

Slices 3 and 4 had each been committed with their implementation in one large commit (slice 4 on a shared `build/r1` branch), against the owner's rule of one branch, small commits and a PR per slice. Redone on 2026-12-11 without changing any code:

- `slice-3-walking-skeleton` off `origin/main`: 22 small commits; final tree identical to the old slice 3 commits; 78/78 server tests, lint clean.
- `slice-4-shell-skeleton` off `slice-3-walking-skeleton`: the workflow, questions, plan and test commits replayed as they were, then the implementation split into 22 small commits; final code identical to the old slice 4 commit. CLAUDE.md's workflow now ends each slice at an open PR.
- The old local `build/r1` branch is kept only as a reference and is not pushed.

### Slice 6: Khata, tenders and cash closing (ACC-1, ACC-4, SYN-6)

Branch: `slice-6-khata-tenders-closing`, base commit ddde394 (main after the CI hotfix, asadalihaider/pharmica#3). State: stopped before the plan and test list.

Stopped 2026-12-11: arbiter ESCALATE on Q-063 (pay-out document), Q-064 (shift open and closing document), Q-065 (khata, cash and tender sub-ledger tables), Q-066 (`credit_limits` in `/sync/state`), Q-067 (refunds in a slice-6 closing), Q-068 (which slice raises `TENDER_MISMATCH`, `CREDIT_LIMIT_EXCEEDED`, `CASH_ROUNDING`), Q-069 (posting a customer created offline). Each entry in `docs/questions.md` has suggested options.

Resumed 2026-12-11 after the owner accepted the suggested options for Q-063–Q-069 (41581b5: `payout.schema.json`, `shift_close.schema.json`, core-tables.md sections 12–15, envelope.md, sync-api.yaml, flags.md).

#### Plan

Base commit: 41581b5. Rules in scope: ACC-1 (stock, khata, cash and tender sub-ledgers; distributor ledgers are slice 5), ACC-4, SYN-6. Registry: ACC-4 and SYN-6 become required; ACC-1 required with a note that distributor ledgers come in slice 5.

Server (`server/`):

- Migration: `inbox.doc_type` and `documents.doc_type` CHECKs gain `payout` and `shift_close`; `khata_entries`, `khata_balances`, `tender_entries`, `shift_closings` with tenancy columns, forced row-level security, grants (insert-only; `khata_balances` also UPDATE for the projection, like `stock_balances`), FKs and indexes as contracted; `change_xid` with the Q-054 trigger and index on `customers` and `khata_balances`. Checksums manifest updated. Also `posting_facts` (core-tables.md section 11, insert-only), which the slice-3 migration left for slice 5: slice 6 writes the `CASH_ROUNDING` fact (Q-068); found by the test writer.
- Server copies of the schemas: `resources/contracts/payout.v1.schema.json`, `shift_close.v1.schema.json` (byte-identical to docs/contracts).
- `DocumentDecoder`: validates the body against the schema for its `doc_type` and `schema_version`; anything else is `UNDECODABLE`. Stage 1 accepts the three doc types.
- `DeviceStreamPoster` dispatches by `doc_type`: `SalePoster`, new `PayoutPoster`, new `ShiftClosePoster`. Each creates its `documents` row in the posting transaction.
- `SalePoster` (ACC-1, ACC-4, Q-068, Q-069): one positive `tender_entries` row per non-udhaar tender (device, shift, method, reference); udhaar writes a positive `khata_entries` row for the resolved customer (existing, created offline, or suspense) and updates `khata_balances` in the same transaction; `CREDIT_LIMIT_EXCEEDED` when the balance after it exceeds the customer's limit; `TENDER_MISMATCH` when all tenders (udhaar included) do not add up to `total_paisa`; a `CASH_ROUNDING` posting fact when `cash_rounding_paisa` is not zero; a customer created offline is got or created by `(tenant_id, client_uuid)` with `INSERT … ON CONFLICT DO NOTHING` then select.
- `PayoutPoster`: one negative `cash` entry in `tender_entries`. `ShiftClosePoster`: one `shift_closings` row as sent; no recomputation.
- New ledger code in `App\Modules\Ledger` (`KhataLedger`, `TenderLedger`), plain PHP services like `StockLedger`.
- `StateFeed`: `credit_limits` lists every customer of the tenant except the suspense customer (`limit_paisa`, `balance_paisa` from `khata_balances` or 0), re-sent when the customer's or its balance row's `change_xid` is at or above the cursor (Q-066).

Shell (`pos/`):

- Shift (SYN-6, Q-064): at most one open shift kept in the device database with its opening float and opened time; `open_shift(float)`; a document made with no open shift opens one with a float of 0; `close_shift(counted_cash)` computes the closing from the device's own documents in the shift (sale count, tender totals per method, pay-out total, refund total 0, expected cash = float + cash tenders − pay-outs, variance = counted − expected), builds, signs and saves the `shift_close` document like a sale, and closes the shift; the next document opens a new shift. Works offline; the closing is final before its documents sync.
- Pay-out (ACC-4, Q-063): `record_payout(amount, reason, note)` builds, signs and saves a `payout` document; `approval_id` null.
- Sale tenders (ACC-4, ACC-1): sale input takes tenders (split, a reference required for card and wallets), an optional customer (existing or new created offline with a client UUID) and `cash_rounding_paisa` as entered; udhaar needs a customer and is refused when the cached balance plus the udhaar amount exceeds the cached credit limit (a new customer's limit is 0); `credit_limits` from `/sync/state` are stored and applied.
- UI: the sale screen gains tender entry (method, amount, reference) and a shift panel (open with float, record a pay-out, close with counted cash showing expected and variance). No other screens.

Existing tests: `test_SYN_5_empty_lists_for_pack_prices_credit_limits_and_deletions` no longer holds after Q-066; the test writer narrows it to pack prices and deletions. Earlier posting tests whose sales now raise `TENDER_MISMATCH` are adjusted only where the fixture's tenders do not match its total (Q-068).

#### Approved test list

Server, `tests/Feature/Ledger/TenderPostingTest.php`:

- `test_ACC_4_non_udhaar_tenders_write_tender_entries_with_reference`
- `test_ACC_4_split_tender_writes_one_entry_per_tender`
- `test_ACC_4_tender_entries_carry_device_and_shift`
- `test_ACC_4_tender_mismatch_flagged_and_still_posts`
- `test_ACC_4_matching_tenders_raise_no_tender_mismatch`
- `test_ACC_4_cash_rounding_writes_posting_fact`
- `test_ACC_4_zero_cash_rounding_writes_no_fact`

Server, `tests/Feature/Ledger/KhataPostingTest.php`:

- `test_ACC_1_udhaar_tender_writes_khata_entry_and_balance`
- `test_ACC_1_khata_balance_accumulates_across_sales`
- `test_ACC_1_khata_balance_matches_sum_of_entries`
- `test_ACC_1_udhaar_over_credit_limit_flagged_and_still_posts`
- `test_ACC_1_udhaar_within_credit_limit_not_flagged`
- `test_ACC_1_udhaar_for_unknown_customer_goes_to_suspense_khata`
- `test_ACC_1_offline_customer_created_at_posting`
- `test_ACC_1_offline_customer_reused_without_update`
- `test_ACC_1_concurrent_postings_create_offline_customer_once`
- `test_ACC_1_sub_ledgers_roll_back_with_failed_posting`
- `test_ACC_1_ledger_rows_carry_tenant_legal_entity_and_branch`
- `test_ACC_1_ledger_tables_insert_only_for_app_role`
- `test_ACC_1_ledger_tables_isolated_by_tenant`

Server, `tests/Feature/Ledger/PayoutPostingTest.php`:

- `test_ACC_4_payout_accepted_at_stage_1`
- `test_ACC_4_payout_posts_negative_cash_entry`
- `test_ACC_4_payout_creates_payout_document_row`
- `test_ACC_4_payout_failing_schema_goes_to_review`

Server, `tests/Feature/Ledger/ShiftClosePostingTest.php`:

- `test_SYN_6_shift_close_stored_as_sent`
- `test_SYN_6_shift_close_not_recomputed_by_server`
- `test_SYN_6_shift_close_with_refund_total_goes_to_review`
- `test_SYN_6_shift_close_posts_in_device_sequence_after_its_sales`

Server, `tests/Feature/Sync/StateTest.php` (additions and one change):

- `test_SYN_5_credit_limits_list_every_customer_but_suspense`
- `test_SYN_5_credit_limit_resent_when_khata_balance_changes`
- `test_SYN_5_credit_limit_resent_when_customer_changes`
- `test_SYN_5_empty_lists_for_pack_prices_and_deletions` (replaces the slice-4 test that also expected empty `credit_limits`)

Shell, Rust (`pos/src-tauri`):

- `test_SYN_6_open_shift_sets_float`
- `test_SYN_6_document_without_open_shift_opens_one_with_zero_float`
- `test_SYN_6_closing_totals_computed_from_own_documents`
- `test_SYN_6_closing_variance_is_counted_minus_expected`
- `test_SYN_6_closing_final_before_documents_sync`
- `test_SYN_6_shift_close_document_signed_and_saved`
- `test_SYN_6_next_document_after_close_opens_new_shift`
- `test_ACC_4_payout_document_signed_and_saved_offline`
- `test_ACC_4_sale_records_split_tenders_with_references`
- `test_ACC_4_non_cash_tender_without_reference_refused`
- `test_ACC_4_cash_rounding_recorded_on_bill`
- `test_ACC_1_udhaar_requires_customer`
- `test_ACC_1_udhaar_refused_beyond_cached_credit_limit`
- `test_ACC_1_new_offline_customer_has_zero_limit`
- `test_SYN_5_credit_limits_applied_from_state_pull`

Shell, Vitest (`pos/src`):

- `ACC_4 sale screen records split tenders`
- `SYN_6 shift panel closes with counted cash and shows variance`

#### Progress and result

- Tests: "Slice 6 tests" (6ade398); fix 1 (1abbc32) after the implementer reported the row-level security fixture and the arbiter confirmed it (Q-070).
- Implementation in 11 small commits: migration; stage-1 and decoding for the new document types; ledger services; sale posting; pay-out and shift-close posting; state feed credit limits; shell local tables; shell tenders, pay-outs and shifts; Tauri commands; sale screen tender entry; shift panel.
- Result: server 144/144, Rust 37/37, Vitest 5/5; pint, rules:check (18 required rules), migration checksums, tsc, cargo fmt, clippy clean. Server schema copies byte-identical to docs/contracts.
- Review round 1: no blocking findings. Minor: shifts spanning business days (Q-071); closing with no open shift refused (Q-072); udhaar not reachable from the UI without a customer field (Q-073); the server stores a `reference` on a cash tender if a device sends one, while core-tables.md section 14 describes it as set for non-cash tenders (the shell never sends one).
- Implementation choices the reviewer found fine: tenders that do not add up post with `TENDER_MISMATCH` (the shell does not refuse them); one khata entry per udhaar tender; udhaar for an unknown customer goes to the suspense customer's khata and is also flagged `CREDIT_LIMIT_EXCEEDED` (limit 0); shell documents take their shift's business date.
- Manual acceptance pending (Windows 10 or 11): shift panel and tender entry in the installed shell, receipt printing with split tenders, the cash drawer at pay-out and closing.

#### Owner answers after the PR (2026-12-11)

- Q-070: the arbiter's answer is confirmed.
- Q-071: deferred to slice 7 under SYN-8. A sale is never blocked; an old shift stays closable and a late closing is flagged, not refused; a bill keeps its shift's business date across midnight.
- Q-072: keep the refusal. A closing needs an open shift; Q-064's auto-open covers sales and pay-outs, not `shift_close`.
- Q-073: after PR #4 merges, slice 6b "Customer selection" on its own branch and PR: search the synced customers, create a new customer offline, show the credit remaining; through the test writer, implementer and reviewer. Slice 7 starts after it merges.

### Slice 6b: Customer selection (Q-073)

Branch: `slice-6b-customer-selection`, base commit cfe5189 (main after PR #4). Scope from Q-073: search the synced customers, create a new customer offline, show the credit remaining. State: stopped before the plan and test list.

Stopped 2026-12-11: arbiter ESCALATE on Q-074 (customer names and phones in `/sync/state`) and Q-075 (how the device learns the server ID of a customer it created offline). Both have suggested options in `docs/questions.md`.

Resumed 2026-12-11 after the owner accepted the options for Q-074 and Q-075 (9882fe4: `name`, `phone`, `client_uuid` on `CreditLimitItem`).

#### Plan

Base commit: 9882fe4. Scope (Q-073): search the synced customers, create a new customer offline, show the credit remaining. Rules touched: SYN-1 (udhaar within the cached credit limit; stays `not_yet` in the registry, as most of SYN-1 is other slices), ACC-1, SYN-5 (state contents). No new server tables, endpoints or dependencies.

Server (`server/`):

- `StateFeed`: each `credit_limits` item gains `name`, `phone` (null when not recorded) and `client_uuid` (null unless created offline), from `customers` (Q-074, Q-075). Change tracking is unchanged (a name or phone edit already re-sends the customer, Q-066).

Shell (`pos/`):

- Local customers: `credit_limits` rows keep `name`, `phone` and `client_uuid` from `/sync/state`; customers created on this device are kept locally (`client_uuid`, name, phone, server ID null) until a `credit_limits` item with the same `client_uuid` arrives, which links them to the server ID (Q-075).
- `search_customers(query)`: case-insensitive match on name or phone over synced customers and this device's unlinked offline customers; the suspense customer never appears (it is not sent). Each result gives the customer reference (existing server ID, or new with its `client_uuid`), name, phone, limit, balance and credit remaining.
- `create_customer(name, phone)`: makes a `client_uuid` and stores the customer locally with limit 0; it travels inline (kind `new`) with the next sale, as slice 6 does. Name required; phone required by `sale.schema.json`.
- Credit remaining = cached limit − cached balance − this device's own udhaar not yet reflected in the cached balance (the same figure slice 6 uses to refuse udhaar); 0 for an unlinked offline customer.
- Sales for a customer created offline keep kind `new` with the same `client_uuid` until linked, then use kind `existing` with the server ID, even if the caller still passes the `client_uuid`.
- UI: the sale screen gains a customer picker (search box, results with credit remaining, "New customer" with name and phone); the chosen customer goes into the sale draft. No other screens.

#### Approved test list

Server, `tests/Feature/Sync/StateTest.php` (additions):

- `test_SYN_5_credit_limits_carry_name_phone_and_client_uuid`
- `test_SYN_5_credit_limit_client_uuid_null_for_server_created_customer`

Shell, Rust (`pos/src-tauri`):

- `test_SYN_1_search_customers_by_name_or_phone`
- `test_SYN_1_search_shows_credit_remaining`
- `test_SYN_1_credit_remaining_counts_own_unsynced_udhaar`
- `test_SYN_1_create_customer_offline_has_zero_credit`
- `test_SYN_1_offline_customer_found_by_search_before_sync`
- `test_ACC_1_offline_customer_sent_inline_until_linked`
- `test_ACC_1_offline_customer_linked_by_client_uuid_from_state`
- `test_ACC_1_linked_customer_sent_as_existing`
- `test_SYN_1_create_customer_requires_name_and_phone`

Shell, Vitest (`pos/src`):

- `SYN_1 sale screen searches customers and shows credit remaining`
- `SYN_1 sale screen creates a new customer and adds it to the sale`

#### Progress and result

- Tests: "Slice 6b tests" (6d1ad2a); no fixes needed.
- Implementation in 5 small commits: state feed customer details; shell local customers table; shell search, creation, linking and credit remaining; Tauri commands; sale screen customer picker.
- Review round 1: no blocking findings. Three minor code findings fixed before committing: a device upgraded from slice 6 now drops its state cursor so the next pull is full and fills customer names; `phone` and `client_uuid` must be present (null allowed) in a credit limit item; credit remaining uses the same wide arithmetic as the udhaar check. One minor finding left for the owner: SYN-1 stays `not_yet` in the registry (Q-076).
- Implementation choices the reviewer found fine: a negative credit remaining is shown as is; a "Remove customer" button on the sale screen; an empty search returns everyone (the UI never sends one); a credit limit item without `name` fails the pull.
- Result: server 146/146, Rust 46/46, Vitest 7/7; pint, rules:check (18 required rules), migration checksums, tsc, cargo fmt, clippy clean.
- Manual acceptance pending (Windows 10 or 11): customer search and creation on the installed shell, an udhaar sale for a synced customer, and the customer linking after sync.

### Slice 7: Offline hardening (SYN-2 journal and key backup, SYN-4, SYN-7, SYN-8, SYN-9)

Branch: `slice-7-offline-hardening`, base commit 6586884 (main after PR #5). State: stopped before the plan and test list.

Stopped 2026-12-11: arbiter ESCALATE on Q-077 (journal location, format and owner alert), Q-078 (licence lease), Q-079 (cashier PINs and the lock), Q-080 (posting a sequence fork), Q-081 (clock threshold, confirmation record, late-closing flag), Q-082 (what slice 7 builds of safe updates). Each has suggested options in `docs/questions.md`. Q-076 (SYN-1 in the registry) is also still open.

Owner answers 2026-12-11: Q-077 to Q-082 accepted as suggested. Contracts amended (9c7157c): `sync-api.yaml` (`/devices/key-backup`, `recovery_public_key` and `lease_public_key` in RegisterResponse, `recovery_public_key` and `lease` in StateResponse, `lease` in DocumentBatchResult, `journal_status` in DocumentBatch, `cashiers` in state), `core-tables.md` (`tenants.paid_through_date`, `tenant_keys`, `device_key_backups`, `devices.journal_status*`, `users.pin_hash` and `change_xid`), `flags.md` (`SEQUENCE_FORK` details, `LATE_SHIFT_CLOSE`), new `shift_close.v2.schema.json`. Q-083 (lease for a tenant with no paid-through date) is open pending owner review; the contract uses "14-day cap only".

#### Plan

Rules: SYN-2 (journal and key backup), SYN-4, SYN-7, SYN-8, SYN-9 (local part). Registry: SYN-4, SYN-7, SYN-8 and SYN-9 become `required`. Approved new dependencies: Rust `crypto_box` (sealed box, Q-047) and `argon2` (Q-079); PHP's bundled sodium extension.

Server:
- One migration: `tenants.paid_through_date`, `tenant_keys`, `device_key_backups`, `devices.journal_status`, `journal_status_since`, `journal_status_reported_at`, `users.pin_hash`, `users.change_xid` with its trigger and index. RLS and grants as for the other tables; `tenant_keys` and `device_key_backups` insert-only for the app role.
- `Modules/Devices`: tenant recovery key (created on first registration, secret sealed with `RECOVERY_KEK`); key backup service and `POST /devices/key-backup`; RegisterResponse gains `recovery_public_key` and `lease_public_key`.
- `Modules/Sync`: `LeaseIssuer` (Ed25519 with `LEASE_SIGNING_KEY`, exact JSON bytes, `expires_at` rule incl. Q-083); lease in `/sync/documents` and `/sync/state` responses; `journal_status` stored per device; `cashiers` in state.
- `users:set-pin {tenant} {email}` Artisan command (PIN read from the option `--pin` or stdin; 4 to 6 digits; Argon2id).
- Posting: `SEQUENCE_FORK` per Q-080; `shift_close` schema_version 2 decoder (v1 still decodes); `LATE_SHIFT_CLOSE` per Q-081.

Shell (Rust):
- Local schema version 4: journal settings, recovery and lease public keys, lease bytes and signature, last server time, time-used checkpoint, cashiers, key-backup state, clock confirmation on shifts.
- Journal: folder chosen by a manager, refused on the database's volume; one file per business date; each line base64url of a sealed box of `{doc_id, receipt_number, sha256, bytes, signature}`; written after the SQLite commit and before printing; failures never block and set `missing` or `failing`, sent with each batch.
- Key backup: after registration, seal the database key to `recovery_public_key` and upload, retrying until 200.
- Lease: verify and store from every sync; time from last server time plus a monotonic clock, checkpoint every minute, restart counts from the later of checkpoint and last server time (clocks injectable for tests); checked at shift close; after lapse new sales and pay-outs are refused until a sync renews it; closing, syncing and export still work.
- PIN lock: cashiers from state; lock after 5 minutes idle keeping the sale; unlock with Argon2id check; after 5 wrong PINs wait 1 minute, doubling.
- Clock check at shift open per Q-081; the confirmed date is the business date; shift closings are sent as `shift_close` schema_version 2 with `closed_at` and `clock_confirmation`.
- Safe updates (local part, Q-082): before a local migration copy the SQLite file and keep the previous copy; rollback restores it; an update is refused while a shift is open; nothing unsynced is deleted. The updater and rings are a later slice.

UI: lock screen with PIN entry; date confirmation at shift open; journal banner; lease-lapsed banner; journal folder setting for a manager.

Manual acceptance pending (Windows 10 or 11): journal on a real USB stick (insert, remove, full), the database key in Windows secure storage, lock and unlock on the installed shell, clock set wrong at shift open, migration copy and rollback on an installed update.

#### Approved test list

Server (PHPUnit):
- `test_SYN_2_register_returns_recovery_and_lease_public_keys`
- `test_SYN_2_tenant_recovery_key_created_once_with_secret_sealed`
- `test_SYN_2_key_backup_stored_per_install_epoch`
- `test_SYN_2_key_backup_repeat_keeps_first_row`
- `test_SYN_2_key_backup_rejects_malformed_body`
- `test_SYN_2_key_backup_requires_device_token`
- `test_SYN_2_key_backups_insert_only_for_app_role`
- `test_SYN_2_journal_status_recorded_per_device`
- `test_SYN_2_state_carries_recovery_public_key`
- `test_SYN_4_documents_response_carries_signed_lease`
- `test_SYN_4_state_response_carries_signed_lease`
- `test_SYN_4_lease_expires_14_days_after_issue`
- `test_SYN_4_lease_capped_by_paid_through_plus_grace`
- `test_SYN_4_lease_without_paid_through_uses_14_day_cap`
- `test_SYN_7_set_pin_stores_argon2id_hash`
- `test_SYN_7_set_pin_rejects_bad_pin`
- `test_SYN_7_state_lists_branch_cashiers_with_pin`
- `test_SYN_7_cashier_resent_after_pin_change`
- `test_SYN_7_sequence_fork_first_posts_later_flagged`
- `test_SYN_7_sequence_fork_never_changes_first_document`
- `test_SYN_8_shift_close_v2_posts_with_clock_confirmation`
- `test_SYN_8_shift_close_v1_still_posts`
- `test_SYN_8_late_shift_close_flagged_and_posts`
- `test_SYN_8_same_day_shift_close_not_flagged`
- `test_SYN_4_state_carries_lease_public_key` (Q-086)
- `test_SYN_2_state_pull_creates_missing_recovery_key_once` (Q-087)
- `test_SYN_7_cashiers_carry_role` (Q-088)

Shell (cargo test):
- `test_SYN_2_sale_journalled_before_print`
- `test_SYN_2_journal_entry_opens_with_recovery_secret`
- `test_SYN_2_journal_on_database_volume_refused`
- `test_SYN_2_missing_journal_never_blocks_sale`
- `test_SYN_2_failing_journal_never_blocks_sale`
- `test_SYN_2_journal_status_sent_with_batch`
- `test_SYN_2_database_key_backup_uploaded_after_register`
- `test_SYN_2_key_backup_retried_until_stored`
- `test_SYN_4_lease_from_sync_verified_and_stored`
- `test_SYN_4_lease_with_bad_signature_ignored`
- `test_SYN_4_lapsed_lease_refuses_sales_after_shift_close`
- `test_SYN_4_lapse_never_interrupts_open_shift`
- `test_SYN_4_clock_set_back_does_not_extend_lease`
- `test_SYN_4_sync_renews_lapsed_lease`
- `test_SYN_4_closing_and_sync_work_after_lapse`
- `test_SYN_7_cashiers_stored_from_state`
- `test_SYN_7_unlock_with_correct_pin`
- `test_SYN_7_wrong_pins_back_off`
- `test_SYN_7_locks_after_inactivity_keeping_sale`
- `test_SYN_8_clock_before_last_server_time_needs_confirmation`
- `test_SYN_8_clock_far_off_needs_confirmation`
- `test_SYN_8_confirmed_date_is_business_date`
- `test_SYN_8_wrong_clock_never_blocks_sale`
- `test_SYN_8_shift_close_sent_as_v2`
- `test_SYN_9_migration_copies_database_first`
- `test_SYN_9_rollback_restores_previous_copy`
- `test_SYN_9_update_refused_while_shift_open`
- `test_SYN_9_upgrade_keeps_unsynced_documents`
- `test_SYN_7_shell_opens_locked` (Q-085)
- `test_SYN_7_pin_back_off_survives_restart` (Q-085)
- `test_SYN_4_lease_key_from_state_for_device_registered_earlier` (Q-086)
- `test_SYN_2_only_owner_or_manager_sets_journal_folder` (Q-088)
- `test_SYN_9_rollback_refused_after_new_documents` (review round 1)

POS (Vitest):
- "SYN_7 lock screen unlocks with the cashier's PIN"
- "SYN_8 shift open asks to confirm the date when the clock looks wrong"
- "SYN_2 journal banner shows when the journal is missing or failing"
- "SYN_4 lapsed lease banner blocks new sales"

#### Progress

- Tests: "Slice 7 tests" (a96e833); "Slice 7 tests (fix 1)" (7f36eec) after the arbiter confirmed three tests wrong (Q-084).
- Implementation (uncommitted): server 170/170, Rust 75/75, Vitest 11/11, lint clean.
- Review round 1: two blocking findings. (1) Rollback could discard documents saved after the update (SYN-9, SYN-3): sent to the implementer. (2) Restarting the shell clears the PIN lock and back-off: arbiter ESCALATE, Q-085. Minor findings: a sale just after 5 idle minutes could slip through before the lock engaged (sent to the implementer); Q-086 (lease key for older devices), Q-087 (recovery key for existing tenants), Q-088 (who sets the journal folder) escalated; Q-089 answered by the arbiter.
- Stopped 2026-12-12: arbiter ESCALATE on Q-085 to Q-088. Owner answered the same day: option (1) for each. Contracts amended: `lease_public_key` in StateResponse (Q-086), recovery key created on first need (Q-087), `role` in CashierItem (Q-088). Q-085 is shell behaviour: open locked; wrong-PIN count and wait stored in the encrypted database, measured with the device-time checkpoint.

#### Result

- Tests: "Slice 7 tests" (a96e833), "(fix 1)" (7f36eec, Q-084), "(fix 2)" (2790e22: Q-090 and tests for Q-085 to Q-088 and the rollback refusal).
- Implementation in 18 small commits: migration; key config; recovery key and key backup endpoint; lease issuer; cashier PINs and `users:set-pin`; registration, documents and state; shift_close v2; fork and late-closing flags; shell dependencies; clock and volumes; local schema v4 and safe rollback; journal; lease; PIN lock; Pos wiring; Tauri commands; lock screen and banners; screen wiring.
- Review round 1: two blocking (rollback could lose bills; a restart cleared the lock), both fixed. Review round 2: no blocking findings. Minor, left as is: before the first server time the PIN wait uses the PC clock (cannot happen in practice, since cashiers only arrive with a state pull); a branch with no PINs set cannot unlock a counter, so `users:set-pin` is a setup step.
- Result: server 173/173, Rust 81/81, Vitest 11/11; pint, rules:check (22 required rules), migration checksums, tsc, cargo fmt, clippy clean.
- Open for the owner: Q-076, Q-083 (answered 2026-12-12: SYN-1 `required` with a coverage note; 14-day cap only while no paid-through date); arbiter answers Q-084, Q-089, Q-090 (confirmed by the owner 2026-12-12).
- Manual acceptance pending (Windows 10 or 11): journal on a real USB stick (insert, remove, full); the database key in Windows secure storage; lock and unlock on the installed shell, including after a restart; clock set wrong at shift open; migration copy and rollback on an installed update; set PINs with `users:set-pin` before a pilot counter is used.

### Slice 5a: Costing and purchases (STK-3, STK-6, STK-7 uncounted costing)

Branch: `slice-5a-costing-purchases`, base commit 7f44e3f (main after PR #8). Owner decisions: Q-091 (Claude prepares the provisional ENG-2 examples, `docs/worked-examples/costing.md`), Q-092 to Q-099 (option 1 each). Contracts amended in b63c5da.

#### Plan

- Migration: `tenants.tax_profile`; `tenant_products.trade_price_units`; `product_costs`; `suppliers`; `supplier_invoices` and lines; `quick_receives` and lines; `documents.doc_type` gains `purchase` and `quick_receive`; `posting_facts` category check gains `INPUT_TAX`. RLS, FORCE and grants as for other tables; insert-only where the contract says.
- `Modules/Stock`: `CostLedger` (the method in the worked examples: receipts, COGS, rounding, uncounted rate); `PurchasePoster` (invoice lines with bonus, discount and tax by profile, trade price update, duplicate check with re-issue, quick-receive settlement and true-up split); `QuickReceivePoster`; the hourly `QUICK_RECEIVE_UNMATCHED` job (scheduled command).
- `SalePoster`: a `COGS` fact per line at posting; no `NEGATIVE_STOCK` for an uncounted product.
- Filament (owner and manager only, logic in services): suppliers; purchase invoice entry; quick-receive entry; invoice settling a quick-receive; re-issue confirmation.
- Registry: STK-3 and STK-6 become `required`; STK-7 stays `not_yet` until 5b (5a covers only uncounted costing).

#### Approved test list

Server (PHPUnit), worked examples by number:
- `test_STK_3_receipt_with_bonus_discount_and_tax_updates_average` (E1)
- `test_STK_3_registered_profile_records_input_tax_outside_cost` (E2)
- `test_STK_3_receipt_into_zero_stock_resets_average` (E3)
- `test_STK_3_receipt_into_negative_stock_posts_cost_variance` (E4)
- `test_STK_3_receipt_smaller_than_negative_stock` (E5)
- `test_STK_3_sale_beyond_stock_then_from_negative_stock` (E6)
- `test_STK_3_rounding_leaves_no_remainder` (E7)
- `test_STK_3_cogs_uses_average_when_sale_posts`
- `test_STK_3_posting_facts_immutable_for_app_role`
- `test_STK_3_zero_amount_fact_not_written`
- `test_STK_3_cost_state_isolated_per_branch_and_tenant`
- `test_STK_3_sale_without_any_cost_flagged_no_cost` (Q-101)
- `test_STK_6_quick_receive_at_last_trade_price`
- `test_STK_6_quick_receive_new_product_uses_catalog_trade_price`
- `test_STK_6_true_up_all_to_average_when_on_hand_covers` (E8)
- `test_STK_6_true_up_split_when_on_hand_below_quick_received` (E9)
- `test_STK_6_true_up_all_variance_when_nothing_on_hand` (E10)
- `test_STK_6_invoice_extra_units_received_normally`
- `test_STK_6_invoice_short_of_quick_receive_refused`
- `test_STK_6_quick_receive_line_settled_once`
- `test_STK_6_unmatched_quick_receive_flagged_after_48_hours_once`
- `test_STK_6_duplicate_invoice_refused`
- `test_STK_6_reissue_confirmed_by_manager_accepted`
- `test_STK_6_invoice_updates_trade_price`
- `test_STK_6_receiving_requires_owner_or_manager`
- `test_STK_7_uncounted_sale_costs_at_last_receipt_cost` (E11, first part)
- `test_STK_7_uncounted_sale_before_any_receipt_uses_activation_trade_price`
- `test_STK_7_uncounted_receipt_posts_no_variance`
- `test_STK_7_uncounted_product_not_flagged_negative_stock`
- `test_STK_7_uncounted_invoice_settling_quick_receive_posts_variance` (E13, Q-102)

Filament (PHPUnit with Livewire):
- `test_STK_6_purchase_invoice_screen_posts_invoice`
- `test_STK_6_quick_receive_screen_posts_quick_receive`
- `test_STK_6_cashier_cannot_open_receiving_screens`

#### Result

- Tests: "Slice 5a tests" (7c7d177); fix 1 (1d915ff, Q-100), fix 2 (666fc44, Q-101 and Q-102), fix 3 (061c9e7, Q-103).
- Implementation in 8 small commits: migration; cost ledger; COGS and NO_COST on sales; receiving inputs and checks; purchase poster; quick-receive poster; hourly unmatched flag; back-office screens.
- Review round 1: two blocking (STK-7 registry status, fixed as Q-076; a sale line with no cost, answered by the owner as Q-101). Round 2: no blocking findings. Minor, left as is: the uncounted no-NEGATIVE_STOCK test only bites once STK-5 raises the flag; the discount and tax step is outside the overflow guard and a discount above billed value is accepted; a re-issue may be confirmed with no original invoice.
- Result: server 206/206, Rust 81/81, Vitest 11/11; pint, rules:check (26 required rules), migration checksums clean.
- Owner answers this slice: Q-091 to Q-102. Arbiter answer pending owner review: Q-103.

### Slice 5b: Opening stock, progressive onboarding and counts (STK-7, STK-10)

Branch: `slice-5b-opening-stock-counts`, base commit 7c6c3bf (main after PR #9). Method: `docs/worked-examples/costing.md` rule 11, E11, E12, E14 to E17 (faab765). Owner answers Q-104 to Q-107.

#### Plan

- Migration: `stock_counts`, `stock_count_lines`, `stock_count_marks`, `stock_count_adjustments` (core-tables §18); `documents.doc_type` gains `opening_stock` and `stock_count`; `devices.last_synced_at`. RLS, FORCE and grants as for other tables; insert-only.
- `Modules/Stock`: `CountPoster` posting `opening_stock` and `stock_count` documents (first count of an uncounted product: opening units and `OPENING_BALANCE`, product becomes counted; counted product: difference at the average, `COUNT_VARIANCE`; opening stock line for a counted product refused; every device's posted-through mark recorded).
- `SalePoster`: a sale line that happened before a count (device sequence above the count's mark for that device and epoch, `occurred_at` before `counted_at`) adjusts the latest such count of its product: movement back against the count, `COUNT_VARIANCE` or, for a first count, `OPENING_BALANCE`; one `stock_count_adjustments` row.
- Sync: `devices.last_synced_at` set on every push and `/sync/state` call.
- Filament (owner and manager only): opening stock and stock count screens, showing the number of uncounted products and warning about devices not synced since the count started.
- Registry: STK-7 required with the SAF-4 note (Q-107); STK-10 required.

#### Approved test list

Server (PHPUnit):
- `test_STK_7_opening_stock_document_sets_counted_value` (E14)
- `test_STK_7_first_count_sets_opening_balance` (E11 first count)
- `test_STK_7_opening_stock_refused_for_counted_product` (Q-104)
- `test_STK_7_late_bill_after_first_count_adjusts_opening_balance` (E17)
- `test_STK_10_count_gain_posts_count_variance` (E15)
- `test_STK_10_count_of_negative_ledger_values_at_rate` (E16)
- `test_STK_10_count_records_every_device_posted_through_mark`
- `test_STK_10_late_bill_adjusts_count_not_balance` (E12)
- `test_STK_10_bill_after_count_does_not_adjust` (sequence at or below the mark, or `occurred_at` after `counted_at`)
- `test_STK_10_late_bill_adjusts_only_latest_count` (Q-105)
- `test_STK_10_last_synced_at_set_on_push_and_state` (Q-106)
- `test_STK_10_count_requires_owner_or_manager`
- `test_STK_10_count_documents_immutable_for_app_role`
- `test_STK_10_count_tables_isolated_per_tenant`

Filament:
- `test_STK_7_opening_stock_screen_posts_document_and_shows_uncounted` (Q-107)
- `test_STK_10_count_screen_posts_count`
- `test_STK_10_count_screen_warns_device_not_synced_since_start` (Q-106)
- `test_STK_10_cashier_cannot_open_count_screens`

#### Result

- Tests: "Slice 5b tests" (e18563b); fix 1 (c4fae7a, Q-108).
- Implementation in 8 small commits: migration; shared posted-through marks; device last sync; cost ledger first count and recount with a shared receipt cost; count inputs; count poster; late-bill adjustments; back-office screens.
- Review round 1: no blocking code findings (two blocking process findings: an uncommitted test fix and a clashing test run, both resolved). Three minors fixed: stale-device warning on both screens, shared receipt-cost formula, sync comments. Round 2: no blocking findings. Minor, left as is: the first count's settled quick-receive share and registered-tax paths have no dedicated test.
- Result: server 224/224; pint, rules:check (27 required rules), migration checksums clean; POS unchanged and passing.
- Owner answers this slice: Q-104 to Q-107. Arbiter answer pending owner review: Q-108.
- Note: only one suite run may use `pharmica_test` at a time.

### Slice 8: Store setup for the online MVP (TEN, SYN-7, STK-7 activation; Q-099)

Branch: `slice-8-store-setup`, base commit 85e369c (main after PR #10). Owner answers Q-109 to Q-114 (option 1 each).

#### Plan

- Migration: `users.disabled_at`; grants: `INSERT` and column `UPDATE (role, password_hash, pin_hash, disabled_at)` on `users`, column `UPDATE (tax_profile)` on `tenants`.
- Operator commands (owner role): `tenants:create {slug} {branch-code} {owner-email}` (tenant, legal entity, branch, first owner; password asked); `tenants:paid-through {slug} {date}`; `catalog:import {file}` (products and packs by GTIN into the global catalog, unlinked; idempotent; bad rows reported, not imported).
- Plain services in `Modules/Tenancy`, `Modules/Users`, `Modules/Devices`, `Modules/Stock`; Filament only maps input.
- Filament: store screen (owner: tax profile); users (owner: create, role, disable; owner and manager: PINs for cashiers and QPs); devices and enrolment codes (code shown once; managers only for their own branch; device list with last sync and journal status); products (search the catalog, activate with a trade price for a chosen pack; store CSV of GTIN and trade price).
- Login refuses a disabled user; `/sync/state` `cashiers` leaves disabled users out.
- Runbook: `docs/runbook-mac-herd.md` (Herd site, PostgreSQL, Redis, `.env`, product domain on `.test`, migrations, `tenants:create`, `catalog:import`, first login, enrolling the POS).

#### Approved test list

Server (PHPUnit):
- `test_TEN_3_tenants_create_command_sets_up_store`
- `test_TEN_3_tenants_create_refuses_bad_or_taken_slug`
- `test_TEN_4_new_store_owner_logs_in_on_own_subdomain_only`
- `test_SYN_4_paid_through_command_sets_lease_end`
- `test_STK_7_catalog_import_adds_unlinked_products_and_packs_by_gtin`
- `test_STK_7_catalog_import_is_idempotent_and_reports_bad_rows`
- `test_STK_7_activation_requires_trade_price_for_chosen_pack`
- `test_STK_7_activation_csv_activates_by_gtin_and_reports_unknown`
- `test_SYN_7_disabled_user_cannot_log_in_and_leaves_cashier_list`
- `test_TEN_1_user_and_tenant_updates_isolated_per_tenant`
- `test_SYN_7_disabled_user_or_cleared_pin_sent_as_cashier_deletion` (Q-116, fix 1)
- `test_STK_7_catalog_import_groups_packs_of_one_product` (Q-118, fix 1)
- `test_TEN_2_disabled_user_session_ends` (Q-119, fix 1)
- `test_STK_7_later_import_joins_existing_product` (Q-120, fix 3)
- `test_STK_7_product_received_on_invoice_can_be_activated` (Q-121, fix 3)
- `test_TEN_2_owner_account_protected` (Q-122, fix 3)

Filament:
- `test_STK_3_owner_changes_tax_profile_on_store_screen`
- `test_TEN_2_only_owner_opens_store_screen`
- `test_TEN_2_owner_creates_user_and_changes_role`
- `test_TEN_2_manager_cannot_create_users_or_change_roles`
- `test_SYN_7_owner_and_manager_set_pins_for_cashiers_and_qps`
- `test_SYN_7_manager_cannot_set_owner_or_manager_pin`
- `test_SYN_7_owner_creates_enrolment_code_shown_once`
- `test_SYN_7_manager_enrols_only_into_own_branch`
- `test_SYN_7_device_list_shows_last_sync_and_journal_status`
- `test_STK_7_product_screen_activates_with_trade_price`
- `test_STK_7_cashier_cannot_open_setup_screens`

POS (Rust, `pos/src-tauri/tests/lock.rs`):
- `test_SYN_7_cashier_deletion_removes_local_cashier` (Q-116, fix 1)

#### Result

- Tests: "Slice 8 tests" (b55a1ed); fix 1 (a211f40, Q-115 to Q-119), fix 2 (a25ce03, Q-123), fix 3 (6668f64, Q-120 to Q-122).
- Implementation in 12 small commits: migration; store commands; tax profile; users; disabled sessions; cashier deletions (server and POS); catalog import; activation; devices; back-office screens; providers; runbook.
- Review round 1: no blocking findings; five minors fixed (no PIN for a disabled user, repeated GTIN reported, clean refusals on races, disabled check before binding, runbook). Round 2: no blocking findings; one minor fixed (PIN update guarded against a concurrent disable).
- Result: server 251/251, Rust 82, Vitest 11; pint, rules:check (27 required rules), migration checksums, tsc, fmt, clippy clean.
- Owner answers this slice: Q-109 to Q-114, Q-116 to Q-122. Arbiter answers pending owner review: Q-115, Q-123. Open, not blocking: Q-124 (re-activation updates the trade price; built), Q-125 (a promoted cashier keeps their PIN; built).
- Manual check pending: the runbook steps marked unverified (Herd subdomains and HTTPS, Redis, the POS dev build on macOS).


### Slice 9: POS screens (Q-126, Q-127)

Branch: `slice-9-pos-screens`, base commit e2c13d1 (main after PR #13). Design: the design canvas "Locked: POS design v2" (claude.ai artifact, owner approved 2026-12-13).

#### Plan (Q-127 to Q-131 details approved by the owner 2026-12-13)

- POS only, on what the shell already supports: the sale screen (one card per product with its form, packs as a unit switch on each line, typed quantity, customer picker, tenders Cash / Card / Transfer (JazzCash, Easypaisa, Raast) / Credit with references, change, Pay), the bill discount (Q-127), lock, shift and pay-outs, the left menu with hide, sync status, POS settings that exist today, today's sales, and a bills list with reprint from the local documents (SYN-5).
- Server: the store setting `max_discount_percent` on the store screen and in `/sync/state` (Q-127).
- Hidden until their slices: Customers and khata payments, Returns, Prescriptions, Stock, Recalls (Q-126).

#### Slices after this one (owner wants them for the pilot, 2026-12-13)

- 10: one customer per phone and the name on the bill (Q-128; sale contract change).
- 11: promo codes (Q-129; new table, `/sync/state` section, sale contract field).
- 12: Urdu at the counter (Q-130).
- 13: users edit their own name and photo (Q-131; new POS endpoint and column).

#### Approved test list

Server (PHPUnit):
- `test_PRM_2_max_discount_percent_defaults_to_zero`
- `test_PRM_2_owner_sets_max_discount_percent_on_store_screen` (whole percent, 0 to 100)
- `test_PRM_2_manager_cannot_change_max_discount_percent`
- `test_PRM_2_sync_state_sends_max_discount_percent`

POS (Rust):
- `test_PRM_2_bill_discount_spread_in_proportion_leftover_to_largest_lines`
- `test_PRM_2_bill_discount_in_percent_spread_the_same_way`
- `test_PRM_2_bill_discount_above_store_limit_refused`
- `test_PRM_2_any_bill_discount_refused_when_limit_is_zero`
- `test_SAF_2_line_discount_never_exceeds_line_amount`
- `test_SAF_2_whole_packs_sold_as_base_units_priced_from_chosen_pack`
- `test_SYN_5_bills_listed_from_local_documents_newest_first`
- `test_SYN_5_reprint_prints_stored_bill_without_new_document`
- `test_ACC_4_today_sales_total_by_tender`

POS (Vitest):
- `test_SAF_2_unit_switch_changes_pack_and_price`
- `test_SAF_2_typed_quantity_updates_line_amount`
- `test_ACC_4_transfer_needs_provider_and_reference`
- `test_ACC_1_credit_needs_a_customer`
- `test_PRM_2_bill_discount_above_limit_shows_refusal`
- `test_ACC_1_customer_resets_to_walk_in_after_sale`
- `test_SYN_7_log_out_locks_the_counter`
- `test_SYN_5_sync_status_shows_bills_waiting`
- `test_ACC_4_split_payment_adds_second_method_with_amount` (Q-134)

Rewritten for the new controls, same names and rules (Q-133): `test_SYN_2_sale_screen_shows_receipt_only_after_save_confirmed`, `test_SYN_2_sale_screen_totals_are_integer_paisa`, `test_SAF_2_line_amount_rounds_down`, the ACC-4 split tenders test, both SYN-1 sale screen tests, the SYN-4 lapsed lease banner test.

Added after the owner tried the app on the Mac (2026-12-14; Q-135 to Q-139), committed as "Slice 9 tests (fix 1)" (cd88624) and "(fix 2)" (2131336, a clippy doc lint only):

- `test_CAT_1_sync_state_sends_product_form`
- `test_CAT_1_manager_pins_product_for_counter_and_sync_sends_pinned_at`
- `test_CAT_1_cashier_cannot_pin_product`
- `test_CAT_1_pinned_at_is_per_branch`
- `test_CAT_1_catalog_lists_pinned_first_oldest_first_then_by_name`
- `test_CAT_1_catalog_carries_form`
- `test_CAT_1_counter_shows_pinned_first_up_to_medicines_on_screen`
- `test_ACC_4_split_payment_change_from_cash_part_only` (Q-138)
- `test_SYN_2_journal_folder_chosen_with_folder_picker` (Q-135)

Added after the owner's second try on the Mac (2026-12-14; Q-140 to Q-142), "Slice 9 tests (fix 3)" (806aa38) and "(fix 4)" (cadb9b5):

- `test_SYN_2_journal_on_database_volume_accepted_with_warning`, replacing `test_SYN_2_journal_on_database_volume_refused` (owner rule change, Q-140, SYN-2 amended)
- `test_ACC_4_split_payment_can_be_removed` (Q-141)
- `test_ACC_4_split_payment_method_used_once` (Q-141)
- `test_ACC_4_split_payments_reaching_bill_total_refused` (Q-141)
- fix 4: the second half of `test_ACC_4_split_payment_change_from_cash_part_only` corrected after the arbiter confirmed it contradicted Q-141

Added after the owner's third try on the Mac (2026-12-14; Q-143), "Slice 9 tests (fix 5)" (e0be711):

- `test_SYN_7_signing_key_read_from_key_store_once` (Q-143, no Keychain prompt on every sale)
- `test_SYN_5_sync_runs_after_sale_and_on_interval` (Q-143)
- `test_SYN_5_bills_screen_refreshes_after_sync` (Q-143)
- `test_SYN_2_same_disk_journal_warning_in_sync_popover_not_on_main_screen` (Q-143)
- `test_SYN_2_settings_show_chosen_journal_folder_with_change_button` (Q-143)
- `test_SYN_2_sale_saved_shows_toast_and_starts_new_bill` (Q-143)
- `test_ACC_4_split_payment_remove_icon_beside_amount` (Q-143)
- rewritten for Q-143 (no Next customer button): `test_SYN_2_sale_screen_shows_receipt_only_after_save_confirmed`, `test_ACC_1_customer_resets_to_walk_in_after_sale`

"Slice 9 tests (fix 6)" (ffba340), after the screens were rebuilt to the design (Q-144, Q-145):

- `test_SYN_5_bills_screen_refreshes_after_sync`: one business date for the shift, the bills and today's sales (Bills Today follows the business date, Q-145)
- `SYN_6 shift panel closes with counted cash and shows variance`: "Cash counted" typed in rupees (arbiter under Q-144)
- `SYN_8 shift open asks to confirm the date when the clock looks wrong`: opening float typed in rupees (Q-145)

"Slice 9 tests (fix 7)" (52bd743), after review round 6 (Q-146: store name, shift summary print):

- `test_TEN_3_tenants_create_sets_store_name`
- `test_TEN_2_owner_changes_store_name_on_store_screen`
- `test_SYN_5_sync_state_sends_store_name`
- `test_SYN_5_store_name_kept_from_state`
- `test_SYN_5_store_name_on_top_bar_and_lock_screen`
- `test_SYN_6_shift_close_prints_summary`
- `test_SYN_6_shift_summary_print_failure_shows_toast`

Owner answers this slice: Q-126 to Q-146.

#### Result

- Tests: "Slice 9 tests" (de4234c), "Slice 9 tests (fix 1)" (cd88624, the owner's tweaks) and "(fix 2)" (2131336, clippy doc lint). Earlier sale screen tests rewritten in the first commit (Q-133).
- Implementer on Sonnet 5.5 (owner choice, 2026-12-13). Implementation in 12 small commits: migration; discount limit service and store screen; `/sync/state` field; printer; lock; Rust discount, bills, reprint, today's sales; shell commands; stylesheet; sale screen; bills and today's sales; menu, top bar and sync status; lock, shift and banners restyled. Contract docs: `sync-api.yaml` (Q-132) and `core-tables.md`.
- Review round 1: no blocking findings. Minors fixed: avatar initials (missing `current_user_id` command), "bills waiting" counts sales only, a reprint no longer opens the cash drawer, a discount above the bill says so. Not changed: the server value of `max_discount_percent` is clamped to 0 to 100 on the device; no test covers the loose "Unit" option for a product without a single-unit pack.
- Result: server 255/255; Rust 91; Vitest 20; pint, rules:check (28 required rules), migration checksums, tsc, fmt, clippy clean.
- Decisions by the implementer, for owner review: the cashier ID field is gone (sales, pay-outs and closings use the unlocked cashier); a product with only multi-unit packs gets a loose "Unit" option priced through its smallest pack (SAF-2); the customer button sits in the sale screen's toolbar; system font fallback, nothing fetched at run time.
- Owner tweaks after trying the app (2026-12-14): lock screen staff cards, PIN boxes and number pad; Log out in the top bar; popovers anchored and closing on outside click or Esc (Q-139); Bills and Shift right panels (Q-137); split-payment change from the cash part (Q-138); journal folder picker with `tauri-plugin-dialog` (Q-135); pinned medicines, "Medicines on screen" and the form on product cards (Q-136; closes the earlier form gap).
- Review round 2: one blocking finding, in this log (the fix-1 tests were missing from the list); fixed. Minors fixed: expected cash uses checked maths; the bill detail shows cash rounding. Not changed: the trigger also re-sends a product when its trade price or activation changes (harmless); no tests for `set_medicines_on_screen` gating, `bill_detail`, `shift_summary` or the SQLite v5 re-pull.
- Owner's third try and design rebuild (2026-12-14; Q-143 to Q-146): subagents moved to Opus; `docs/design/pos/checklist.md` lists every design element; the screens were rebuilt element by element from `docs/design/pos/*.dc.html`. Tests fix 5 (e0be711), fix 6 (ffba340) and fix 7 (52bd743). New: auto-sync, cached signing key, toasts, Bills by business date, rupee inputs on the Shift screen, store name (`tenants.name`, migration 000018), shift summary print.
- Review rounds 6 and 7: round 6 raised two blocking items for the owner (store name and other design gaps; the open-shift view against Q-137), answered in Q-146, and four minors, fixed. Round 7: no blocking or minor findings; the migration that lifts FORCE row-level security on `tenants` for the slug backfill inside one transaction was judged acceptable.
- Result: server 262/262; Vitest 34/34; Rust 96; pint, rules:check (29 required rules), migration checksums, tsc, fmt, clippy clean. Implementation in 18 small commits (090dc77 to e9b315c).
- Deferred by the owner: pack and unit names ("Strip of 10", "Tablet") to a later catalogue slice (Q-146). Demo products have no concept, so their cards show the default form icon.
- Manual acceptance pending: the new screens in a live Tauri window on Windows 10 or 11; receipt, reprint and shift summary printing; the cash drawer on a sale and not on a reprint or shift summary.

### Slice 10: Customers by phone, promo codes, Urdu, own profile, pack names (Q-128 to Q-131, Q-147, Q-148)

Branch: `slice-10-customers-promo-urdu-profile-packs`, base commit b6504e9 (main after PR #14). One slice and one PR by owner choice (Q-147).

#### Plan

- **Customers by phone (Q-128, ACC-1):** phone digits only, unique per tenant when present (the migration lists duplicates and stops); the counter looks the phone up before creating; an offline customer whose phone exists on the server posts against the existing customer; optional `bill_name` (at most 80 characters) on the sale, stored and printed. Picker as designed (Main.dc.html): phone or name search, "Name on this bill", "Save and use" for a new customer. The Customers screen and khata payments are not in this slice (Q-148).
- **Promo codes (Q-129, PRM-2):** back-office table and screen for the owner or a manager (code, percent off, cap in rupees, valid from and to, active); `/sync/state` section; applied offline, added to the bill discount and spread as Q-127; optional `promo_code` on the sale; not counted against the store discount limit; no per-customer limits. Promo box with Apply and the "Promo CODE − Rs X" summary row as designed.
- **Urdu (Q-130, LOC-1):** the language button in the top bar (English / اردو) per counter, kept in local settings; Urdu text drafted by Claude for the owner to check; right to left in Urdu; medicine names, amounts and receipts stay English.
- **Own name and photo (Q-131, PRM-1):** My profile dialog as designed; a POS endpoint, online only, checked with the user's PIN; photo square, at most 200 KB, stored on the server; name and photo reach counters in `/sync/state` `cashiers`; role and PIN stay back-office only.
- **Pack and unit names (Q-147, CAT-1):** nullable `pack_name` on catalogue packs from the CSV import, sent in `/sync/state`; "Strip of 10" on cards and the Sell by switch; the unit word from the concept's form; unlinked products keep "Unit", blank pack names keep "Pack of N".
- **Contracts:** `sale.schema.json` (`bill_name`, `promo_code`), `sync-api.yaml` (promo codes, pack names, cashier name and photo, profile endpoint), `core-tables.md` (customer phone unique, sale `bill_name` and `promo_code`, `promo_codes`, user photo, pack `pack_name`).
- **Registry:** PRM-1 (own name and photo only) and LOC-1 become `required`.

Contracts: e95cb8d (Q-128, Q-129, Q-131, Q-147), plus the Q-149 linking note. Questions: Q-149 (owner), Q-150 (arbiter, pending owner review).

#### Approved test list

Server (PHPUnit):
- `test_ACC_1_customer_phone_stored_as_digits_only`
- `test_ACC_1_customer_phone_unique_per_tenant` (same phone allowed in another tenant; null phones not unique)
- `test_ACC_1_phone_migration_lists_duplicates_and_stops`
- `test_ACC_1_offline_customer_with_existing_phone_posts_against_existing_customer` (no new customer; khata entry on the existing one)
- `test_ACC_1_sale_bill_name_accepted_and_kept_in_signed_bytes` (over 80 characters refused by the schema)
- `test_TXN_1_server_sale_schema_is_the_frozen_contract` (existing; copy updated)
- `test_PRM_2_promo_code_table_owner_and_manager_only` (cashier refused; RLS by tenant)
- `test_PRM_2_promo_code_text_never_changes_and_is_never_deleted`
- `test_PRM_2_promo_code_format_and_positive_cap_enforced`
- `test_PRM_2_back_office_promo_screen_creates_and_edits_codes` (owner and manager; percent, cap in rupees, valid from and to, active)
- `test_PRM_2_sync_state_sends_promo_codes_active_or_not`
- `test_PRM_2_sale_with_promo_code_posts_as_sent` (unknown, inactive or out-of-date code posts with no flag)
- `test_PRM_1_profile_endpoint_changes_own_name_and_photo_with_pin`
- `test_PRM_1_profile_endpoint_wrong_pin_refused_and_nothing_changes` (403 `wrong_pin`; other branch's or disabled user the same)
- `test_PRM_1_profile_endpoint_rate_limited_after_wrong_pins` (429)
- `test_PRM_1_profile_photo_too_large_not_square_or_not_image_refused` (422 codes)
- `test_PRM_1_profile_name_invalid_refused` (empty or over 80)
- `test_PRM_1_profile_endpoint_cannot_change_role_or_pin`
- `test_PRM_1_profile_null_photo_removes_photo`
- `test_PRM_1_sync_state_cashiers_send_name_and_photo` (email while no name; base64url photo or null; re-sent after a profile change)
- `test_CAT_1_catalog_import_fills_pack_name` (blank stays null)
- `test_CAT_1_sync_state_sends_pack_name`

POS (Vitest, React Testing Library):
- `test_ACC_1_picker_searches_by_phone_from_four_digits` (digits contained; result shows initial, name, "phone · khata Rs X")
- `test_ACC_1_picker_searches_by_name_from_two_letters`
- `test_ACC_1_picker_offers_new_customer_only_from_ten_digits` ("No customer with this phone. Add them as new:", name field, "A new customer starts with no udhaar limit until a manager sets one.", button "Save and use")
- `test_ACC_1_picked_customer_shows_name_on_this_bill_prefilled` ("Name on this bill", hint text, button "Use customer")
- `test_ACC_1_bill_name_sent_on_sale_and_printed_on_receipt` (blank falls back to the customer's name; chip shows the bill name and "CUSTOMER · phone")
- `test_ACC_1_new_customer_with_known_phone_uses_existing_customer` (looked up locally before creating)
- `test_ACC_1_local_customer_linked_by_phone_from_credit_limits` (Q-149)
- `test_PRM_2_promo_applied_after_bill_discount_capped` (`min(cap, floor((subtotal − discount) × percent / 100))`, added to the bill discount and spread as Q-127; summary row "Promo CODE" "− Rs X")
- `test_PRM_2_promo_code_typed_lower_case_is_upper_cased_and_trimmed`
- `test_PRM_2_invalid_inactive_or_out_of_date_promo_shows_error` ("That code is not valid."; red border; inclusive dates against the business date)
- `test_PRM_2_promo_not_counted_against_store_discount_limit`
- `test_PRM_2_promo_code_sent_on_sale_and_cleared_after_sale`
- `test_LOC_1_language_button_switches_to_urdu_and_back` ("EN" / "اردو" in the top bar; menu "English" / "اردو (Urdu)" with a check mark)
- `test_LOC_1_language_kept_in_local_settings_per_counter` (survives a restart)
- `test_LOC_1_urdu_layout_runs_right_to_left` (`dir="rtl"` and `lang="ur"`)
- `test_LOC_1_medicine_names_amounts_and_receipts_stay_english` (Western digits, "Rs")
- `test_LOC_1_every_screen_string_has_an_urdu_text` (no missing keys)
- `test_PRM_1_my_profile_opens_from_avatar_menu` (name, "Cashier · Counter W1", My profile, Log out)
- `test_PRM_1_my_profile_save_asks_for_pin_and_sends_name_and_photo` (six-dot PIN pad; wrong PIN shows an error; offline shows that it needs a connection)
- `test_PRM_1_my_profile_photo_cropped_square_and_at_most_200kb` (Q-149)
- `test_PRM_1_my_profile_remove_photo_sends_null`
- `test_CAT_1_card_shows_pack_name_of_n` ("Strip of 10"; blank pack name "Pack of 10"; single unit "Each")
- `test_CAT_1_sell_by_switch_uses_unit_word_and_pack_names` ("Tablet / Strip / Box"; unlinked "Unit")
- `test_CAT_1_line_detail_shows_base_units_in_unit_word` ("= 20 tablets", "= 60 ml", "= 20 units"; single unit "Rs X each")
- `test_CAT_1_unit_word_map_from_concept_form` (Q-149 map)

#### Design elements to build (Main.dc.html, checked by the orchestrator)

- Customer picker: title "Customer", "Search by phone number. One phone is one khata account.", search placeholder "Phone number, e.g. 0300 1234567"; result rows (initial, name, "phone · khata Rs X"); "Name on this bill" field with "Change it when a family member buys on this account. The bill still goes on <name>'s khata."; new-customer block; buttons "Walk-in customer", "Cancel", "Use customer" / "Save and use".
- Promo box under Discount: "Promo code" input (upper case) and "Apply"; error "That code is not valid." with a red border; summary row "Promo <CODE>" with "− Rs X" in green between Discount and the change row; cleared on New sale.
- Top bar language button (now enabled, no "coming soon"): "EN" / "اردو"; menu "English" / "اردو (Urdu)" with ✓ on the chosen one.
- Avatar menu: avatar (photo or initials), name, "Cashier · Counter W1", "My profile" (now enabled), "Log out".
- My profile dialog: title and ×, avatar with photo or initials, "Upload photo" / "Remove photo", "JPG or PNG, shown on every counter" (Q-149), "Display name" field, "Your role and PIN are set by the owner or manager in the back office.", Cancel and Save; Save opens the six-dot PIN pad (Q-149).
- Pack labels: card "<pack name> of N" or "Each"; Sell by buttons; line detail "= N <unit words>" or "Rs X each".
- Back office: Promo codes screen (owner and manager): code, percent off, cap in rupees, valid from, valid to, active.

Manual acceptance pending (Windows): Urdu right-to-left layout and font on a Windows 10/11 counter; receipt with a bill name on the thermal printer.

#### Progress

- Tests: 09eba63 "Slice 10 tests"; e8feedc "(fix 1)" (cashier key set gains `photo`); 075d3a9 "(fix 2)" (five tests confirmed wrong by the arbiter: missing `withoutToken()`, RLS fixture without promo_codes, repeated fixture phone under Q-128, phone search matching two fixtures, fake server re-sending the old cashier name).
- Implementation: uncommitted in the working tree, to be committed as small commits after the owner's OK. Full suite and lint green (283 server tests, 58 Vitest, Rust tests, pint, rules:check, checksums, tsc, fmt, clippy).
- Review round 1: no blocking findings. Minor, held for the owner-feedback round: promo cap shown and edited as a float in the Filament edit page and `rupees()` (integers rule); profile name not trimmed on the server; Urdu wording (new customer limit reads as unlimited, pay-out toast, "Qualified person", "کل" for both TOTAL and Yesterday).
- Urdu draft for the owner: `pos/src/i18n.ur.ts`.
- Next: owner tries the app once and gives one list of feedback.
- Owner test (2026-12-14): everything works; one fix, change on split payments (Q-151): Received hidden with split payments, change from payments above the bill out of the cash payment. The three earlier ACC-4 split tests were updated to Q-151 by the orchestrator at the owner's request (no new tests). Review minors left open for later: promo cap float on the Filament edit page, profile name not trimmed on the server, Urdu wording points.
- Owner request (2026-12-14): amount, quantity, PIN and settings number fields on the counter accept digits only (letters and symbols are dropped as typed); promo code, payment references, names and search stay free text.
- Owner request (2026-12-14): a new customer's phone must be a mobile number, 11 digits starting 03 (Q-152), checked on the counter.
- Owner request (2026-12-14): with split payments Received shows 0 and is disabled; cash can be added as a split payment even when the first payment is cash, merged into one cash tender (Q-153).
- Owner request (2026-12-14): the summary always shows Subtotal, Still to pay and Change; Received greyed out with split payments (Q-154).
- Owner request (2026-12-14): quieter shift screen, grey-bordered inputs, smaller buttons, Reason as a drop-down (Q-155).
- Owner request (2026-12-14): styled reason drop-down; Close shift and Open shift buttons beside their inputs (Q-156).
- Result: PR open, waiting for the owner's review and merge. Manual acceptance pending on Windows (Urdu right-to-left and font; receipt with a bill name).

### Slice 11: Counter error handling, customers and khata payments (Q-148, Q-157)

Branch: `slice-11-errors-customers-khata`, base commit 0c0680c (main after PR #15). Built directly in the main session (Q-157): test-first with rule-ID names, contracts before code, small commits, owner tests on the dev server before the push and PR.

#### Plan

Owner answers Q-158 (195f896); contracts 9d16803: `khata_payment.schema.json` (version 1), `shift_close.v3.schema.json`, envelope and sync `doc_type` `khata_payment`, `documents.customer_id`, `shift_closings.khata_payment_count` and `khata_payment_totals`, column `UPDATE (name, phone, credit_limit_paisa)` on `customers`, flag `UNKNOWN_CUSTOMER` on khata payments. Rules: SYN-1 and SYN-6 amended for khata payments; LOC-2 (counter messages) added.

- **Server:** decode and post `khata_payment` (negative khata entry, positive tender entry, suspense customer for an unknown one); `documents.customer_id` for sales with a customer and khata payments; shift_close version 3; web Customers resource for owners and managers (list with khata, limit and last bill; edit name, phone and limit in whole rupees; statement with running balance).
- **Shell (Rust):** `record_khata_payment` (offline, signed, journal, receipt), balance shown = posted + own unposted udhaar − own unposted payments, refusal above it; shift totals and shift_close version 3; customers list for the Customers screen (last bill, alias from this counter's bills).
- **POS (React):** Customers screen as Customers.dc.html (cards, search, rows, right panel, Take khata payment, Record payment, "See this customer's bills →" filtering Bills); closed shift shows khata payments; LOC-2 field errors across the counter.

#### Approved test list

Server (PHPUnit):
- `test_ACC_1_khata_payment_accepted_at_stage_1`
- `test_ACC_1_khata_payment_posts_negative_khata_entry_and_tender_entry` (cash and card with reference; document row `khata_payment` with `customer_id`; one transaction)
- `test_ACC_1_khata_payment_unknown_customer_posts_against_suspense_flagged`
- `test_ACC_1_khata_payment_above_balance_posts_as_sent`
- `test_ACC_1_khata_payment_failing_schema_goes_to_review` (server copy is the contract byte for byte)
- `test_ACC_1_khata_payment_resends_customer_in_credit_limits`
- `test_ACC_1_sale_with_customer_records_document_customer_id`
- `test_SYN_6_shift_close_v3_stored_with_khata_payments` (versions 1 and 2 keep nulls)
- `test_ACC_1_back_office_customers_owner_and_manager_only`
- `test_ACC_1_back_office_customer_list_shows_khata_limit_and_last_bill` (suspense not listed)
- `test_ACC_1_back_office_customer_edit_changes_name_phone_and_limit` (digits only; rupees to paisa; re-sent in `credit_limits`)
- `test_ACC_1_back_office_customer_phone_stays_unique`
- `test_ACC_1_customer_app_role_updates_only_name_phone_and_limit`
- `test_ACC_1_back_office_customer_statement_with_running_balance`

Shell (cargo test, `tests/khata_payments.rs`; shift and clock tests updated to version 3):
- `test_ACC_1_khata_payment_saved_signed_and_queued` (receipt printed with the balance after)
- `test_ACC_1_khata_payment_refused_above_shown_balance`
- `test_ACC_1_khata_payment_refused_for_unknown_or_unlinked_customer`
- `test_ACC_4_khata_payment_non_cash_needs_reference`
- `test_SYN_6_shift_close_v3_counts_khata_payments`
- `test_ACC_1_customer_rows_for_customers_screen` (last bill and alias from this counter's bills; bills carry `customer_id`)

POS (Vitest):
- `test_ACC_1_customers_screen_cards_rows_and_panel`
- `test_ACC_1_customers_screen_search_by_phone_or_name`
- `test_ACC_1_take_khata_payment_records_and_shows_received`
- `test_ACC_1_khata_payment_above_balance_refused_on_amount_field`
- `test_ACC_4_khata_payment_transfer_needs_reference`
- `test_ACC_1_see_customer_bills_filters_bills`
- `test_SYN_6_closed_shift_shows_khata_payments`
- `test_LOC_2_refusal_marks_field_red_with_message_and_focus` (reference, split amount, received, discount, promo, picker phone and name, PIN, cash counted, opening float, pay-out amount)
- `test_LOC_2_error_toast_hides_after_six_seconds`
- `test_LOC_2_error_clears_when_field_edited`

Manual acceptance pending (Windows): khata payment receipt on the thermal printer.

#### Result (2026-12-14)

Built in the main session (Q-157). Tests fixed during the build: "Slice 11 tests (fix 1)" (server flag codes), "(fix 2)" (shell: sync before checking offline capture, the receipt's amount format, the last bill date from the held document), "(fix 3)" (import order).

- Server: migration `2026_12_14_000023` (doc types, `documents.customer_id`, shift closing khata columns, app role UPDATE on customer name, phone and limit); `khata_payment` v1 and `shift_close` v3 decoding; `KhataPaymentPoster` (negative khata entry and tender entry, unknown customer to suspense with `UNKNOWN_CUSTOMER`); shared `CustomerResolver`; `CustomerAdmin` service; Filament Customers list, view (statement with running balance) and edit for owners and managers.
- Shell: local schema v7; `record_khata_payment` (refused above the balance shown, non-cash needs a reference, signed and queued, receipt with the balance after, drawer kick for cash); `customer_rows`; shift closing v3 with khata payment count and totals, expected cash includes cash khata payments; Tauri commands `customer_rows` and `record_khata_payment`.
- POS: Customers screen (cards, search, rows, panel, take khata payment, see the customer's bills); Bills filtered by customer with "Show all bills"; shift closing shows khata payments; LOC-2 field marks on the sale screen, picker, shift panel and lock screen, error toasts hide after 6 s or when the field is edited; Urdu text for the new strings.

Checks: server 297 tests pass, pint, `rules:check` (32 required rules have tests) and migration checksums pass; shell `cargo fmt --check`, clippy and all cargo tests pass; POS 68 Vitest tests and `tsc --noEmit` pass.

Owner testing on the dev server (2026-12-15):
- The dev server's queue worker and scheduler were not running, so uploaded documents stayed unposted and counter-created customers never came back; started them as the runbook says (no code change).
- Q-159: a shift left open over several days; the counter now warns, with a button to the Shift screen (`test_SYN_8_counter_warns_when_open_shift_is_from_an_earlier_day`).
- Q-160: the Customers screen also lists customers created on this counter, marked "Waiting to sync", with no payment or bills link (`test_ACC_1_customer_rows_include_waiting_to_sync_customers`, `test_ACC_1_customers_screen_shows_waiting_to_sync_customers`).
- Q-161: the 6th PIN digit unlocks; the Unlock button shows a spinner while checking (`test_SYN_7_sixth_pin_digit_unlocks_and_button_shows_working`).
- Tests fixes 4 to 7 carry these tests; fix 6 updates the unlinked-customer test that Q-160 supersedes.

Final checks: server 297 tests, pint, `rules:check` and migration checksums pass; shell 112 cargo tests, `cargo fmt --check` and clippy pass; POS 71 Vitest tests and `tsc --noEmit` pass. PR opened; manual acceptance pending on Windows (khata payment receipt on the thermal printer).

### Slice 12: Returns, exchanges, voids and cancellations (RET-1, RET-2, RET-3, PRM-2; Q-162)

Branch: `slice-12-returns`, base commit 1de9436 (main after PR #16). Built in the main session (Q-157). Owner answers: Q-162 (3522734, 7ed0000); RET-2 and PRM-2 amended: approvals by permission, online, own PIN allowed and flagged `SELF_APPROVAL`. RET-4 (purchase returns, expiry credits) moves to the web stock and purchases slice.

#### Plan

Contracts first (one commit): `return.schema.json` (version 1; returns with a bill, without a bill, and exchanges as one document), `sale_cancel.schema.json`, `sale_void.schema.json`, `shift_close.v4.schema.json` (real refunds); envelope and sync `doc_type`s; `POST /approvals`; `/sync/state` gains `bills` (the store's sale bills and lines of the last 90 days with returned quantities) and `offline_refund_cap_paisa`; core tables `sale_bills`, `sale_lines`, `return_lines` (quarantine lots), `approvals`, `tenants.offline_refund_cap_paisa`; flags `APPROVAL_MISSING`; posting fact `WRITE_OFF`.

- **Server:** permissions in code (owner and manager: `approve_return_without_bill`, `void_bill`, `release_quarantine`); `POST /approvals` (PIN, permission, rate limits, recorded); sale posting records `sale_bills` and `sale_lines`; `ReturnPoster` (returned units into quarantine at the original line's cost, `COGS_REVERSAL`; without a bill at average cost; new exchange lines as a sale; signed tenders, udhaar refunds lower the khata; held while the original sale is not posted; `DOUBLE_REFUND` above the line's quantity; approval checked, `APPROVAL_MISSING`, `SELF_APPROVAL`); `SaleVoidPoster` and `SaleCancelPoster` (remaining units back to saleable at the original cost); shift_close v4; web Quarantine screen (release to saleable at the lot's cost, or write off) and the offline refund cap in store settings.
- **Shell (Rust):** store bills from state kept 90 days; `find_bill` (own and other counters' bills, remaining quantities); `record_return` (refund per line from the paid amount, remainder on the last return, udhaar part to khata, rest cash, offline refund cap per shift, refund slip); exchanges through the sale (`complete_sale` with a return credit becomes one `return` document); `cancel_sale` for an unsynced own bill with a reason; `request_approval` (online only) for returns without a bill and voids; `void_sale` (online, approved); shift closing v4.
- **POS (React):** Returns screen as Returns.dc.html (bill number, lines with − / +, refund panel, Refund button, slip toast, Exchange, "No bill?" with product, quantity, reason and approval); approval dialog (user and PIN); Bills screen gains Return items, Cancel bill (unsynced) and Void bill (synced); credit row on the sale screen for an exchange; closed shift shows refunds; Urdu text.

#### Test list

Server (PHPUnit):
- `test_RET_1_sale_posting_records_bill_and_lines`
- `test_RET_1_return_puts_units_into_quarantine_at_original_line_cost`
- `test_RET_1_return_refund_tenders_and_khata_reduction`
- `test_RET_1_return_held_until_original_sale_posts`
- `test_RET_1_returns_above_sold_quantity_flagged_double_refund`
- `test_RET_1_exchange_is_one_document_with_return_and_new_lines`
- `test_RET_1_state_sends_store_bills_of_last_90_days_with_returned_quantities`
- `test_RET_1_quarantine_release_moves_stock_to_saleable_at_lot_cost`
- `test_RET_1_quarantine_write_off_posts_write_off_fact`
- `test_RET_1_quarantine_screen_needs_permission`
- `test_RET_1_offline_refund_cap_set_in_store_settings_and_sent_to_devices`
- `test_RET_2_return_without_bill_goes_to_quarantine_at_average_cost`
- `test_RET_2_return_without_bill_without_valid_approval_flagged`
- `test_RET_3_void_returns_remaining_units_to_saleable_and_refunds`
- `test_RET_3_cancel_of_unsynced_bill_posts_after_its_sale`
- `test_PRM_2_approval_needs_pin_and_permission`
- `test_PRM_2_approval_by_own_pin_flagged_self_approval`
- `test_PRM_2_approval_rate_limited`
- `test_SYN_6_shift_close_v4_stored_with_refunds`
- schema copies byte for byte for the new contracts (as earlier slices)

Shell (cargo test, `tests/returns.rs`; shift tests move to version 4):
- `test_RET_1_find_bill_from_store_bills_and_own_bills`
- `test_RET_1_return_refund_from_paid_amount_with_remainder_on_last_return`
- `test_RET_1_return_capped_at_remaining_quantity`
- `test_RET_1_return_udhaar_part_lowers_khata_rest_in_cash`
- `test_RET_1_offline_refunds_capped_per_shift`
- `test_RET_1_exchange_saved_as_one_return_document`
- `test_RET_1_store_bills_older_than_90_days_dropped`
- `test_RET_2_return_without_bill_needs_reason_and_approval`
- `test_RET_3_cancel_only_unsynced_own_bill_with_reason`
- `test_RET_3_void_needs_online_approval`
- `test_PRM_2_approval_refused_offline`
- `test_SYN_6_shift_close_v4_counts_refunds`

POS (Vitest):
- `test_RET_1_returns_screen_find_bill_and_pick_quantities`
- `test_RET_1_refund_records_return_and_prints_slip`
- `test_RET_1_return_above_offline_cap_marks_field`
- `test_RET_1_exchange_carries_credit_to_sale_screen`
- `test_RET_2_no_bill_return_with_reason_and_approval`
- `test_RET_3_bills_screen_cancel_and_void`
- `test_PRM_2_approval_dialog_user_and_pin`
- `test_SYN_6_closed_shift_shows_refunds`

Manual acceptance pending (Windows): refund slip and void slip on the thermal printer; cash drawer opens for a cash refund.

#### Result (2026-12-15)

All tests in the list pass. Tests first: "Slice 12 tests" (server), "Slice 12 tests (shell)", "Slice 12 tests (POS)", then fixes: server fix 1 and 2 (RLS fixtures for `return` documents and `approvals`), shell formatting, POS fix 1 (type the PIN again after a refused approval) and POS fix 2 (a type in the sale mock).

- **Keys:** `sale_bills` is unique per (tenant, device, doc_id), and `sale_lines` is keyed by its `sale_bill_id`, because a document id and a line id are only unique per device. A return finds its bill by doc_id and prefers the one with the same receipt number. The unreleased returns migration was changed to match, and its checksum was written again.
- **Server:** `POST /approvals` checks the permission and the PIN. Posting covers `ReturnPoster`, `SaleReversalPoster` (void and cancel) and shift_close v4. The Quarantine screen in the back office (release or write off) needs `release_quarantine`. Store settings gain the offline refund cap in rupees.
- **Shell:** schema v8 adds the bills, bill lines, the counter's unposted returns and reversals, and shift refund counts. It also provides `find_bill`, `record_return`, `record_return_without_bill`, exchanges through `complete_sale`, `reverse_sale` (cancel or void), `request_approval`, the refund slip, and shift_close v4.
- **POS:** the Returns screen; the approval dialog (any user of the counter, the server decides who may approve); on the Bills screen, Return items, Cancel bill (not synced) and Void bill (synced, approval); the exchange credit on the sale screen; refunds and counts on the closed shift; Urdu text.

Checks: server 317 tests, pint, `rules:check` (35 required rules have tests) and migration checksums pass. Shell: 125 cargo tests, `cargo fmt --check` and clippy pass. POS: 79 Vitest tests and `tsc --noEmit` pass.

Owner testing on the dev server (2026-12-15), first round:
- Bill 12 could not be found and the counter's syncs were failing: the dev database had not run the returns migration (the `migrate` was tried as the app role). Fixed by running it as `pharmica_owner`. A new migration, `2026_12_15_000025_backfill_sale_bills`, writes bills and lines for sales posted before the returns tables existed (test `test_RET_1_sales_posted_before_returns_tables_are_backfilled`).
- The 13 December bills did not show under This week. Not a fault: 13 December 2026 is a Sunday, and This week starts on Monday. The Bills screen gains a custom date range with a calendar and a clear button (test `test_SYN_5_bills_custom_date_range`).
- Return window set by the store (Q-163) and receipt number prefix set by the store (Q-164) are open questions for the owner.

Checks after the fixes: server 318 tests, pint, `rules:check` and migration checksums pass; POS 80 Vitest tests and `tsc --noEmit` pass; shell unchanged (125 cargo tests).

Owner answers 2026-12-15: (a) for Q-163 and Q-164, with rule edits to RET-1 and SYN-3.
- **Return window:** `tenants.return_window_days` is 1 to 90 days, default 90. The owner sets it on the store screen, and `/sync/state` sends it to counters. A counter does not find bills older than the window. The Returns screen names the window in its hint and in the "No bill" message.
- **Branch code:** the owner can rename it on the store screen as "Receipt number prefix". It takes 1 to 6 letters or digits and is saved in capitals. A store with more than one branch cannot rename it there. `/sync/state` sends `branch_code`, and the counter uses it for new receipts. Earlier receipts keep their numbers. The app role gets `UPDATE (code)` on `branches`. The Q-056 grant test now expects that column only (tests fix 5).
- Tests: `test_RET_1_return_window_set_in_store_settings_and_sent_to_devices`, `test_SYN_3_branch_code_renamed_in_store_settings_and_sent_to_devices` (server); `test_RET_1_bills_outside_return_window_not_found`, `test_SYN_3_renamed_branch_code_used_for_new_receipts` (shell); `test_RET_1_returns_screen_names_store_return_window` (POS).

Checks: server 320 tests, pint, `rules:check` and migration checksums pass. Shell: 127 cargo tests, `cargo fmt --check` and clippy pass. POS: 81 Vitest tests and `tsc --noEmit` pass. The dev database has migrations 000025 and 000026.

Owner testing on the dev server (2026-12-15), second round:
- The exchange (bill 14) and a return (bill 13) did not post. A queue worker started at 11:57 from an earlier Claude shell was still running code from before slice 12. It had no decoder for `return` documents, so it set both aside as UNDECODABLE. With today's code both decode. The stale worker was stopped, the two postings were put back to pending on the dev database, and a posting run was queued. Both posted (14 with NO_COST, as on dev). After code changes, a running worker must be restarted.
- The Bills screen and the top bar count only `sale` documents, so the exchange did not show there. How returns and exchanges show is asked in Q-165.
- Done: no This week filter (Today, Yesterday, Custom range); the exchange credit row on one line with the bill's short number; units already returned shown on each line of the Returns screen (`test_RET_1_returns_screen_shows_units_already_returned`).
- Open questions: Q-165 (returns on the Bills screen and in today's totals, bill history), Q-166 (figures on the Returns screen), Q-167 (returns report on the web), Q-168 (shorter receipt numbers), Q-169 (link between an exchange and its bill).

Checks: POS 82 Vitest tests and `tsc --noEmit` pass; server and shell unchanged this round.

Owner answers 2026-12-15: (a) for Q-165 to Q-169.
- **Bills screen (Q-165, Q-169):** the list shows every sale, return, exchange, cancellation and void on the counter. Each row shows the short number "#000013" (the full number on hover) and a tag (Return, Exchange, Cancelled, Voided). Amounts are signed. The footer counts sales and exchanges as bills and gives the net total. A bill shows its history under its lines: this counter's returns, exchanges, cancellations and voids against it, each opening that document, and "N units returned at another counter" when the server's count is higher. A return or exchange shows "Against #000011", which opens the original bill, plus the lines that came back. Only sales and exchanges offer Return items, and only sales offer Cancel or Void.
- **Today's sales (Q-165):** the total is net of refunds. Bills counts sales and exchanges, the tender rows are net, and a Refunds row shows what returns, cancellations and voids paid back. The top bar shows the net figure.
- **Returns screen (Q-166):** before a bill is opened, three tiles show returns today, refunded today and exchanges today. Below them is today's list, newest first; a document opens its original bill.
- **Returns report (Q-167):** recorded only. It goes in the reports slice (ACC-2).
- **Short numbers (Q-168):** stored and printed numbers do not change. `find_bill` also takes digits alone ("13", "000013", "#13") for this counter's own bills.
- Tests: `test_RET_1_bills_list_includes_returns_exchanges_and_reversals`, `test_RET_1_bill_detail_shows_history`, `test_RET_1_today_sales_net_of_refunds`, `test_SYN_3_find_own_bill_by_short_number` (shell); `test_RET_1_bills_screen_marks_returns_and_shows_history`, `test_RET_1_today_sales_shows_refunds`, `test_RET_1_returns_screen_today_figures` (POS).

Checks: server 320 tests, pint, `rules:check` (35 required rules have tests) and migration checksums pass. Shell: 131 cargo tests, `cargo fmt --check` and clippy pass. POS: 85 Vitest tests and `tsc --noEmit` pass.

Owner testing on the dev server: third round pending. The PR opens after it.

### Slice 13a: Batches at receiving and the counter's shelf MRP (STK-2, SAF-2; Q-170, Q-174, Q-175)

Branch: `slice-13a-receiving-batches`, base commit c4a3154 (main after PR #17). Built in the main session (Q-157). Slice 13 is split (Q-175): 13a ships receiving with batches together with the counter price fix; 13b (Stock screen, batch search, mark gone and shelf-added batches, returns to a distributor under the amended RET-4) follows.

#### Plan

Contracts first (one commit): core tables `receipt_lots` and `lot_corrections`; app role `UPDATE (printed_mrp_paisa)` on `batches`; `/sync/state` gains `shelf_mrps` and real `presumed_gone`.

Design taken by Claude within Q-174 and Q-175:
- **Receipt lots.** Each receipt into saleable stock records one or more lots: product, batch (or "not printed"), printed MRP for the product's largest pack (Q-061; null only for "not printed"), units, received time, and the receiving line. Lots are the estimate's input. Stock received before lots began (opening stock, earlier receipts) has none.
- **Corrections.** A correction replaces a lot with one or more lots of the same total units and the same received time. The old lot keeps a pointer to the correction (the only update allowed); the posted invoice is never changed (TXN-3). A batch's printed MRP is corrected on the batch itself, with a correction record. An invoice line that settles a quick-receive line gives batches for all its units: the quick-receive lot is replaced from its first batch rows, in the order entered, and the rest are new lots.
- **Batches.** Expiry is entered as month and year and stored as the last day of that month. The same product, number and expiry reuse the batch row. A different MRP for an existing batch is refused unless the user ticks "update this batch's MRP".
- **Warnings.** These need a "checked" tick to post: expiry already past, within 6 months, or more than 5 years away; MRP different from the product's last batch; MRP below the purchase rate per unit. Prefill: the last batch's MRP, else the reference MRP. MRP is entered in rupees and stored in paisa.
- **Estimate (per product, per branch).** Saleable stock on hand H is allocated to lots newest first. A lot is reached when what is left before it, plus its margin, is above 0. The margin is the larger of 10 % of the lot's units (rounded up) and one pack of the pack it was received in. Stock before lots began counts as a last, oldest lot whose margin is the product's largest pack. H at or below 0 reaches nothing. An uncounted product (STK-7) reaches every lot, including the old stock. A batch is presumed gone when none of its lots is reached.
- **Shelf MRP.** `shelf_mrps` per product: `lowest_mrp_paisa` (the lowest MRP among reached lots, on the largest-pack basis; null when none) and `reference_counts` (old stock reached, or a reached lot marked "not printed"). Re-sent when the product's stock balance, lots or batches change. The counter prices an unconfirmed batch at the lowest of the prorated `lowest_mrp_paisa` and, when `reference_counts`, the pack's reference MRP. With no row, or neither, it uses the reference MRP, as before.

- **Server:** migration (tables, grants, RLS, change tracking); `ReceiptLots` (record, replace, correct MRP); `ShelfEstimate` (allocation, presumed gone, shelf MRP); `ReceivingWarnings`; `PurchasePoster` and `QuickReceivePoster` take batch rows; the purchase invoice form gains a batches repeater per line, the quick-receive form gains MRP, batch and expiry; a Receipt lots screen for corrections; `StateFeed` sends `shelf_mrps` and `presumed_gone`.
- **Shell:** schema v9 table `shelf_mrps`; state sync stores it; `MRP_SQL` uses it.
- **POS:** no change.

#### Test list

Server (PHPUnit):
- `test_STK_2_invoice_line_needs_batch_or_not_printed`
- `test_STK_2_invoice_line_splits_units_over_batches`
- `test_STK_2_expiry_month_and_year_stored_as_end_of_month`
- `test_STK_2_same_batch_reused_and_different_mrp_refused_unless_updated`
- `test_STK_2_receiving_warnings_need_checked_tick`
- `test_STK_2_mrp_prefill_from_last_batch_else_reference`
- `test_STK_2_quick_receive_needs_mrp_and_batch_is_optional`
- `test_STK_2_settling_invoice_replaces_quick_receive_lot`
- `test_STK_2_lot_correction_replaces_lot_and_keeps_invoice`
- `test_STK_2_receiving_never_changes_reference_mrp`
- `test_STK_2_on_hand_allocated_to_newest_lots_with_margin`
- `test_STK_2_zero_stock_presumes_every_batch_gone`
- `test_STK_2_uncounted_product_reaches_every_lot`
- `test_SAF_2_reference_mrp_counts_while_old_stock_remains`
- `test_SYN_5_state_sends_shelf_mrps_and_resends_on_stock_change`
- RLS: tenant isolation for `receipt_lots` and `lot_corrections`

Shell (cargo test):
- `test_SAF_2_unconfirmed_batch_priced_at_shelf_mrp`
- `test_SAF_2_reference_mrp_in_price_when_it_counts`
- `test_SAF_2_no_shelf_row_prices_at_reference_mrp`

Added after Q-176 (owner, 2026-12-15): the store switch `batches_at_receiving` (off: receiving as before, no lots); counters report `X-Shell-Version` and `X-Shell-Capabilities: shelf-mrp` on `/sync/state`; `batches` and `shelf_mrps` go only to a device that reported `shelf-mrp`, in full on its first such pull; the Devices screen shows each counter's version and marks those without the fix; a lot correction that names an existing batch merges into it; a batch MRP correction re-sends the batch and `shelf_mrps`.

More tests:
- `test_STK_2_batches_at_receiving_off_records_no_lots` (server)
- `test_STK_2_lot_correction_merges_into_existing_batch` (server)
- `test_STK_2_batch_mrp_correction_resends_batch_and_shelf_mrp` (server)
- `test_SAF_2_batches_sent_only_to_devices_reporting_shelf_mrp` (server)
- `test_SAF_2_device_gaining_shelf_mrp_gets_batches_in_full` (server)
- `test_SAF_2_quick_receive_mrp_keeps_reference_out` (server)
- `test_SYN_9_devices_screen_shows_shell_version_and_outdated` (server)
- `test_SAF_2_state_request_reports_shelf_mrp_capability` (shell)

Manual acceptance pending: none beyond earlier slices.

#### Result (2026-12-15)

All tests in the list pass. Tests first: "Slice 13a tests", "Slice 13a tests (shell)". Then two fixes:
- **Fix 1** corrected three test mistakes:
  - batch order compared by key;
  - the MRP-correction test sells down so the old stock's margin no longer reaches;
  - the warnings test re-posts the same invoice number once ticked.
- **Fix 2:** `Sync/StateTest` sends `X-Shell-Capabilities: shelf-mrp`, because under Q-176 only such a counter gets batches. Two existing shell pricing tests now give a `shelf_mrps` row (forced by Q-176, in "Slice 13a tests (shell)").

- **Migration `000027`** adds:
  - the `receipt_lots` and `lot_corrections` tables, with RLS, `change_xid`, and a trigger so a lot is replaced only once;
  - `tenants.batches_at_receiving`;
  - `devices.shell_version` and `devices.shelf_mrp_since_xid`;
  - for the app role, INSERT and UPDATE (`printed_mrp_paisa`) on `batches`.
- **Server:**
  - `ReceiptLots` handles batch rows, warnings, finding or creating batches, lots, and corrections (lot, batch MRP, quick-receive settled).
  - `PurchasePoster` and `QuickReceivePoster` write lots while the switch is on. An invoice line that settles a quick-receive replaces that receive's lot.
  - `ShelfEstimate` computes allocation, presumed gone and the shelf MRP.
  - `ShellReports` records the version and the price-fix mark.
  - `StateFeed` sends `batches` and `shelf_mrps` only to marked devices, in full on a device's first marked pull.
- **Back office:**
  - The purchase invoice has a Batches repeater per line (not printed, batch, expiry MM/YYYY, MRP in rupees, packs, update batch MRP), MRP prefill, and an "I have checked these" tick.
  - The quick-receive has MRP (required), and batch and expiry (optional).
  - New Received batches screen (`/admin/receipt-lots`, owner and manager) with the actions Correct batches and Correct MRP.
  - The store screen has the Batches at receiving switch.
  - The Devices screen shows Version and "Needs update".
- **Shell:**
  - Schema v9 adds the `shelf_mrps` table, and a full pull refills it.
  - Every request sends `X-Shell-Version` and `X-Shell-Capabilities: shelf-mrp`.
  - An unconfirmed batch is priced at min(prorated shelf MRP, reference MRP while it counts). With no row, the reference MRP is used. Prices never come from `batches` alone.

Checks:
- **Server:** 345 tests, pint, `rules:check` (35 required rules have tests) and migration checksums pass.
- **Shell:** 135 cargo tests, `cargo fmt --check` and clippy pass.
- **POS:** 85 Vitest tests and `tsc --noEmit` pass.
- The dev database has migration 000027.

Owner tested on the dev server (2026-12-15). PR #18 opened for review.

### Slice 13b: Stock screen, batch search, shelf checks and returns to a distributor (STK-2, STK-4, RET-4; Q-173 to Q-176)

Branch: `slice-13b-stock-returns`, base commit df57aa2 (main after PR #18). Built in the main session (Q-157). Questions Q-177 to Q-180 were answered by the owner on 2026-12-15, each with the recommended option (a), so the plan below stands. RET-4 gains the Q-179 note.

#### Plan

Contracts first (one commit), in core-tables.md:
- doc_types `supplier_return`, `supplier_return_credit` and `supplier_return_cancel`;
- new tables `supplier_returns`, `supplier_return_lines`, `supplier_return_settlements` and `stock_marks`;
- `return_lines.state` gains `with_supplier` (Q-179 a);
- a flags.md wording for `PURCHASE_RETURN_VARIANCE` that matches the amended RET-4;
- the estimate's known facts.

Design taken by Claude within RET-4 and Q-171 to Q-176:
- **Return to a distributor (`supplier_return`).** One document per supplier, with one or more lines. Each line has:
  - product, pack and packs (stored as units), and a reason (saleable, expired, damaged, recalled);
  - an optional batch;
  - where the units come from: saleable stock, or a whole quarantine lot.

  Saleable units leave at average cost (at the rate for an uncounted product, as a sale's COGS). A quarantine lot leaves at the lot's cost. The units move to `with_supplier`, and the line keeps that cost as the cost held. No posting fact at sending.
- **Caps.**
  - A saleable line returns no more than saleable on hand (a counted product; an uncounted one has no known quantity).
  - A named batch returns no more than that supplier delivered of it (its live receipt lots), less earlier returns not cancelled.
- **Credit (`supplier_return_credit`).** Per line, entered with the credit note number, date and amount. It closes all of the line's open units.
  - Variance = cost held of those units − (credit − tax), posted as `PURCHASE_RETURN_VARIANCE` on the line (positive is a loss). The line keeps its reason, so reports can split expiry losses from rate differences.
  - A registered store enters the tax part, which posts as a negative `INPUT_TAX` (Q-178 a).
  - A credit of zero closes the line as a full loss.
  - The suggested credit is the net billed cost per unit (billed packs × rate − discount, over billed plus bonus units) of the receipt drawn on, times the units. That receipt is the batch's latest lot from that supplier (its invoice line, or its quick-receive rate if not yet settled), else that supplier's latest invoice line for the product.
- **Cancel (`supplier_return_cancel`).**
  - A saleable line: some or all of its open units go back to saleable, into the cost state at their share of the cost held. Shares are rounded so that the last share takes the remainder.
  - A quarantine line: the whole lot goes back to quarantine.
- **Open claims.** Every line with open units, showing supplier, product, reason, units, cost held and age in days.
- **Shelf checks (`stock_marks`, no stock movement):**
  - *batch gone*: the batch's lots received before the mark are not reached;
  - *old stock gone*: the old-stock virtual lot is not reached, even for an uncounted product;
  - *batch seen*: number, expiry, MRP and quantity seen. The batch is found or created as at receiving. It is live until units sold since the sighting pass the quantity seen plus its margin (10 % or one largest pack), or saleable on hand reaches 0. While live, its MRP takes part in `shelf_mrps` and its batch is not presumed gone. It takes no share of on hand (Q-180 a).

  A later receipt of the same batch makes it live again.
- **Estimate, known facts.** A return from saleable that names a batch takes its units off that batch's lots, oldest lot first, before on hand is allocated. A cancel gives them back.
- **Stock screen (web, owner and manager)**, one row per product. Columns:
  - saleable on hand, in packs, quarantine, with supplier;
  - nearest expiry among batches not presumed gone, marked "estimated";
  - status: Out, Negative, Uncounted, or Expires within 90 days.

  A note gives the date from which expiry is known (the first receipt lot). A row opens the product's movements, and gives shelf-check actions: mark batch gone, mark old stock gone, add a batch seen.
- **Priced below newest batch.** A list of products whose counter price (lowest shelf MRP, or the reference while it counts) is below the MRP of their newest live lot. Each shows a reason: old stock, uncounted, not printed, or an older batch.
- **Batch search.** A batch number shows, per product: who supplied it, when, units, MRP, expiry and what was returned. Above the results: "Batch records begin on <date>". When nothing matches, it falls back to the product's purchases by supplier and date.

Parts:
- **Server:** a migration; `SupplierReturns` (send, credit, cancel, suggested credit, caps); `StockMarks`; `ShelfEstimate` takes marks, sightings and batch returns; `StockOverview` (rows, priced below newest, batch search).
- **Back office:**
  - a Returns to distributor resource (list and create), an Open claims screen with Record credit and Cancel;
  - a Stock page with Priced below newest and the movements view;
  - a Batch search page.
- **Shell and POS:** no change. `shelf_mrps` and `presumed_gone` already carry the new facts.

#### Test list

Server (PHPUnit):
- `test_RET_4_return_moves_units_to_with_supplier_at_average_cost`
- `test_RET_4_uncounted_product_returns_at_rate`
- `test_RET_4_return_capped_at_saleable_on_hand`
- `test_RET_4_quarantine_lot_returned_whole_at_its_cost`
- `test_RET_4_batch_return_capped_at_supplier_deliveries_less_returns`
- `test_RET_4_credit_posts_variance_with_line_reason`
- `test_RET_4_zero_credit_closes_line_as_full_loss`
- `test_RET_4_registered_credit_tax_posts_negative_input_tax`
- `test_RET_4_suggested_credit_from_batch_receipt_else_latest_invoice`
- `test_RET_4_part_cancel_returns_units_at_cost_held`
- `test_RET_4_cancel_quarantine_line_restores_lot`
- `test_RET_4_open_claims_list_age_and_value`
- `test_RET_4_screens_send_credit_and_cancel`
- `test_STK_2_batch_return_counts_against_that_batch`
- `test_STK_2_batch_marked_gone_until_received_again`
- `test_STK_2_old_stock_marked_gone_drops_reference`
- `test_STK_2_batch_seen_live_until_sold_through`
- `test_STK_2_stock_screen_rows_status_and_expiry_known_from`
- `test_STK_2_priced_below_newest_batch_lists_reason`
- `test_STK_2_batch_search_shows_supply_and_returns_else_purchases`
- `test_STK_4_with_supplier_and_quarantine_shown_per_product`
- `test_STK_2_batch_seen_gone_when_stock_reaches_zero`
- `test_STK_2_stock_screens_need_owner_or_manager`
- `test_STK_2_stock_page_shows_rows_estimate_and_priced_below`
- `test_STK_2_shelf_check_actions_record_marks`
- `test_STK_2_batch_search_page_shows_supplier`
- RLS: tenant isolation for `supplier_returns`, `supplier_return_lines`, `supplier_return_settlements` and `stock_marks`

Manual acceptance pending: none beyond earlier slices.

#### Result (2026-12-15)

All tests in the list pass. Tests first: "Slice 13b tests", then one fix. Fix 1 renamed a test helper that clashed with a fixture method. It also took dates from the database clock, which stamps documents, lots and returns, instead of the test's clock (a returned date is set back in the fixture to test the age).

- **Migration `000028`:**
  - new document types `supplier_return`, `supplier_return_credit` and `supplier_return_cancel`;
  - `return_lines` gains the state `with_supplier`. Its trigger now also lets a lot come back from `with_supplier` to quarantine (Q-179).
  - new tables `supplier_returns`, `supplier_return_lines`, `supplier_return_settlements` and `stock_marks`, with RLS. `stock_marks` has change tracking.
- **Server:**
  - `SupplierReturns` (send, credit, cancel, suggested credit, open lines). Settlements are serialised on the product's `with_supplier` balance row, because the lines are insert-only.
  - `StockMarks`.
  - `ShelfEstimate` takes known facts:
    - named returns take units off the batch's lots, oldest first, and a lot left with nothing is not reached;
    - marks change only whether lots are reached;
    - a sighting is live until sold through (sales posted after it) or stock reaches 0.
  - `StateFeed` re-sends a product when its marks change.
  - `StockOverview` (rows, expiry known from, priced below newest, batch search, movements).
- **Back office:**
  - **Stock:** rows, "estimated" nearest expiry, priced below newest batch with the reason, movements per product, and the shelf-check actions Batch gone, Old stock gone and Batch seen.
  - **Batch search.**
  - **Returns to distributor:** the open claims list (with age and value, Record credit with a suggested amount and the tax part for a registered store, and Cancel) and the create form (from the shelf, or a whole quarantine lot).
- **Shell and POS:** no change.

Checks: server 371 tests, pint, `rules:check` (35 required rules have tests) and migration checksums pass. The shell and POS are unchanged since slice 13a (135 cargo tests, 85 Vitest tests). The dev database has migration 000028.

Owner tested on the dev server (2026-12-15). PR opened for review.

### Slice 14: Reports and reconciliation (ACC-2, ACC-5, ACC-1 distributors; Q-167, Q-170, Q-177, Q-181 to Q-183)

Branch: `slice-14-reports-reconciliation`, base commit 2a254bc (main after PR #19). Built in the main session (Q-157). Scope from Q-170 (a): daily sales, returns (Q-167) and khata reports by business date (ACC-5), and nightly reconciliation (ACC-2). Questions Q-181 to Q-183 were answered by the owner on 2026-12-15, each with option (a).

#### Plan

Contracts first (one commit):
- core-tables.md:
  - doc_type `supplier_payment` (back-office document);
  - new tables `business_days`, `supplier_entries`, `supplier_balances`, `supplier_payments`, `reconciliation_runs` and `reconciliation_differences`;
  - §20 no longer lists distributor ledgers.
- flags.md: `LATE_DOCUMENT` names who closes a day (Q-181).
- registry.yml: ACC-2 and ACC-5 become `required`.

Design taken by Claude within ACC-2, ACC-5 and Q-181 to Q-183:
- **Closing a day (Q-181).** The nightly job closes a business date for a branch when every shift that carries it has a posted closing, and at the latest on the second night after it. `business_days` keeps the date, the time it closed and how (`all_shifts_closed` or `timeout`), with the shifts still open at a timeout.
  - Posting flags `LATE_DOCUMENT` on any document (device or back office) whose business date is already closed for its branch.
  - A closed day's figures are its documents posted up to its closing. Later documents with that date are listed below as late, with their own totals.
  - Today and any open day show live figures marked "open".
- **Distributor sub-ledger (Q-182).** `supplier_entries` is insert-only, with signed amounts (positive owed). `supplier_balances` is its projection, locked when posting. Entries are written in the posting transaction:
  - a purchase invoice adds what it bills: Σ(billed packs × rate − discount + tax);
  - a distributor's credit (`supplier_return_credit`) takes off its credit note amount;
  - a `supplier_payment` takes off what was paid. Fields: supplier, amount, date paid, method (cash, bank or cheque) and reference. Owner and manager only.

  Quick-receives owe nothing until their invoice. The migration back-fills entries for existing invoices and credits.
- **Reconciliation (Q-183, ACC-2).** A nightly job at 02:30 (Asia/Karachi) replaces `stock:recompute`. It closes days first, then runs each check per branch. Each run is stored in `reconciliation_runs`, its differences in `reconciliation_differences` (check, subject, expected, found, details). It reports only and never corrects (Q-037). Differences are still logged at error level and the command exits non-zero. The checks are:
  - *stock quantities*: `stock_balances` per product and state against the sum of movements (today's check);
  - *stock value*: per product, the costing method re-run over its documents in posting order, against `product_costs` value and rate;
  - *lots*: each open quarantine and with-supplier lot against the stock it holds;
  - *khata*: `khata_balances` against the sum of `khata_entries`, and each entry against its document;
  - *distributors*: `supplier_balances` against the sum of `supplier_entries`, and the entries against invoices, credits and payments;
  - *cash and tenders*: each posted shift closing against its shift's `tender_entries` (expected cash = float + cash entries; each method's total against `tender_totals`; khata payment totals against `khata_payment_totals`).
- **Reports (web, owner and manager), by business date (ACC-5):**
  - **Daily report** for a date: open or closed (and when). Sales: count, gross, discounts, net, by tender and by counter and cashier. Then returns, voids and cancellations, khata given and received, pay-outs, net takings, cost of sales and margin, shift closings with their variances, and flagged documents. Late documents below.
  - **Returns report (Q-167)**: a date range, then every return, exchange, void and cancellation with counter, cashier, approver, reason, refund (cash and khata) and flags (`DOUBLE_REFUND`, `APPROVAL_MISSING`, `SELF_APPROVAL`). Totals by day and by cashier.
  - **Khata report**: a date range, with each customer's opening balance, given, received and closing balance, and the totals.
  - **Distributor dues**: each supplier's balance and last payment, a statement per supplier (invoices, credits, payments with running balance), and a "Record payment" action.
  - **Reconciliation**: the latest run per branch with its differences per check, earlier runs, and "Run now" (owner).

Parts:
- **Server:** a migration; `BusinessDays` (close, is-closed); `LATE_DOCUMENT` in the posters through one place; `SupplierLedger` and `SupplierPayments`; `Reconciliation` with one class per check, and a `reconcile:nightly` command; `Reports` (daily, returns, khata, dues).
- **Back office:** Daily report, Returns report, Khata report, Distributor dues (with statement and Record payment) and Reconciliation pages.
- **Shell and POS:** no change.

#### Test list

Server (PHPUnit):
- `test_ACC_5_day_closes_when_all_its_shifts_closed`
- `test_ACC_5_day_closes_on_second_night_with_open_shifts_listed`
- `test_ACC_5_document_for_closed_day_flagged_late`
- `test_ACC_5_today_never_closes_so_back_office_documents_are_not_late`
- `test_ACC_5_closed_day_report_excludes_late_documents_and_lists_them`
- `test_ACC_5_open_day_report_is_live`
- `test_ACC_5_daily_report_sales_tenders_returns_khata_payouts_margin`
- `test_ACC_5_daily_report_by_counter_and_cashier`
- `test_ACC_5_returns_report_lists_documents_with_flags_and_totals`
- `test_ACC_5_khata_report_opening_given_received_closing`
- `test_ACC_1_invoice_adds_to_distributor_balance`
- `test_ACC_1_credit_takes_off_distributor_balance`
- `test_ACC_1_supplier_payment_takes_off_balance`
- `test_ACC_1_quick_receive_owes_nothing_until_invoice`
- `test_ACC_1_supplier_payment_needs_owner_or_manager`
- `test_ACC_1_existing_invoices_and_credits_back_filled`
- `test_ACC_2_stock_quantity_difference_reported`
- `test_ACC_2_stock_value_replay_matches_cost_state`
- `test_ACC_2_stock_value_difference_reported`
- `test_ACC_2_lot_difference_reported`
- `test_ACC_2_khata_difference_reported`
- `test_ACC_2_distributor_difference_reported`
- `test_ACC_2_shift_closing_difference_reported`
- `test_ACC_2_clean_store_has_no_differences`
- `test_ACC_2_never_corrects_and_exits_non_zero`
- `test_ACC_2_nightly_closes_days_then_reconciles`
- `test_ACC_2_reconciliation_screen_shows_differences_and_run_now`
- `test_ACC_5_report_pages_need_owner_or_manager`
- `test_ACC_5_report_pages_render`
- `test_ACC_1_distributor_dues_page_statement_and_record_payment`
- RLS: tenant isolation for `business_days`, `supplier_entries`, `supplier_balances`, `supplier_payments`, `reconciliation_runs` and `reconciliation_differences`

Manual acceptance pending: none beyond earlier slices.

#### Result (2026-12-15)

All tests in the list pass. Tests first: "Slice 14 tests", then three fixes:
- fix 1 compares a timeout's open shifts by field, since jsonb does not keep key order;
- fix 2 gives the daily report's khata customer a credit limit, so the khata sale is not also flagged `CREDIT_LIMIT_EXCEEDED`;
- fix 3 closes the day of trade's shift with a version 4 closing. A version 1 closing cannot carry the shift's refund, so it went to review as undecodable.

Changed in the plan while building:
- One test was renamed. It is now `test_ACC_5_today_never_closes_so_back_office_documents_are_not_late`, because back-office documents are always dated today and today never closes.
- The daily report has no rounding line and adds net takings.

- **Migration `000029`:**
  - adds the doc type `supplier_payment` and an index on documents by business date;
  - creates the six tables with RLS;
  - back-fills distributor entries for existing invoices and credits.
- **Server:**
  - **`BusinessDays`** closes due days under an advisory lock. Posting takes the lock shared in `PostingRecorder::finish`, so a document can't slip past a closing unflagged.
  - **`SupplierLedger`**: entries are written by purchases and credits.
  - **`SupplierPayments`.**
  - **`Reconciliation`** runs `LedgerChecks` (stock quantities, lots, khata, distributors, shift closings) and `StockValueReplay`.
  - **`StockValueReplay`** re-runs `CostLedger` per product over its documents. The trade price an uncounted product falls back to is not kept as it was. So a first count of a product with no cost row takes its value as posted: its `OPENING_BALANCE` fact plus the value recorded before it. This is noted in core-tables.md §19e.
  - **`reconcile:nightly`** runs at 02:30 Asia/Karachi in place of `stock:recompute`, which stays as a command.
  - **`Reports`**: daily, returns, khata, dues and statement.
- **Back office:** pages under "Reports": Daily report, Returns report, Khata report, Distributor dues (statement and Record payment) and Reconciliation (Run now for the owner).
- **Shell and POS:** no change.

Checks: server 401 tests, pint, `rules:check` (37 required rules have tests) and migration checksums pass. The dev database has migration 000029. `reconcile:nightly` on the dev data closed 13 Dec (all shifts closed) and found no differences.

**Owner testing on dev (2026-12-15).** The returns page showed unstyled, along with three other problems. They were fixed with tests first: fix 4, a new test `test_ACC_5_exchange_where_customer_pays_is_not_a_refund`, and fix 5.
- The report pages had used hand-written HTML with Tailwind classes that Filament's stylesheet does not include. All five are rebuilt with Filament's own sections, labelled figures and tables.
- The date filters now show the dates in use.
- An exchange where the customer pays more showed as a negative refund. Returns and the daily report now split refunds from "customer paid".
- Reconciliation differences name the product, customer or distributor.

Checks after the fixes: server 402 tests, pint, `rules:check` and migration checksums pass.

Owner tested on the dev server (2026-12-15). PR opened for review.

### Slice 15: Users, permissions and audit (AUD-1, PRM-1, PRM-4; Q-184 to Q-187)

Branch: `slice-15-users-permissions-audit`, base commit 16fae9c (main after PR #20). Built in the main session (Q-157). Scope from Q-170 (a). Questions Q-184 to Q-187 were answered by the owner on 2026-12-15: Q-184 (a), Q-185 daily windows and a per-tenant digest email (daily, weekly or off), Q-186 (a) with no permissions package, Q-187 (a).

#### Plan

Contracts first (one commit):
- core-tables.md §19f: `audit_events`, `audit_windows`, `role_permissions`, `staff_users` (global), `support_grants`, `tenants.audit_digest`, the `support` role on `users`.
- registry.yml: AUD-1 and PRM-4 become `required`; PRM-1 loses its "role matrix later" note.

Design taken by Claude within AUD-1, PRM-1, PRM-4 and Q-184 to Q-187:
- **Audit events (Q-184).** `Audit::record()` writes an event in the command's own transaction: actor (user, staff user or device), action, reason, subject, before and after. `Audit::refused()` writes on a second connection (`pgsql_audit`, same application role, its own transaction), so a rollback cannot erase it. Recorded:
  - sign-in and failed sign-in;
  - users, roles, PINs (never the PIN), store settings, permissions and support grants;
  - approvals and their wrong PINs, and own-profile changes;
  - device enrolment codes;
  - every back-office document, through `BackOfficeDocument`;
  - reconciliation runs, plus support sign-ins and page views.

  Refusals come from the one permission check every service now calls. Device documents are not events: their inbox hashes are chained.
- **Chain (Q-185).** `audit:chain` runs nightly at 02:15 (Asia/Karachi). It closes one window per tenant per day, catching up any missed days, including empty ones. A window's hash is SHA-256 over:
  - the previous window's hash (32 zero bytes at the first);
  - each audit row's SHA-256, in id order, taken over a fixed line of its columns;
  - each inbox row's `sha256`, in id order.

  `audit:verify` and the Audit page re-check it. After chaining, the digest email goes to enabled owners: daily, or weekly on Monday for the last 7 days, or off (`tenants.audit_digest`, set on the store screen). Sending is itself an audit event.
- **Permissions (Q-186).** `role_permissions` holds the owner's choices for manager, qp and cashier; a missing row means the default, which is today's behaviour. `App\Modules\Users\Permissions` reads it and replaces `ReceivingAccess`'s role list and the screens' role arrays. The permissions:
  - `approve_return_without_bill`, `void_bill`, `release_quarantine`;
  - `stock_and_purchases`, `supplier_returns`, `supplier_payments`;
  - `customers`, `promo_codes`, `reports`, `run_reconciliation`;
  - `set_pins`, `devices`.

  The owner always has every permission. Store settings, users and roles, permissions, support access and the audit log stay owner-only. The counter is unchanged (approvals are online).
- **Support (Q-187).** Netrex staff are in global `staff_users` (support or super_admin), created by `staff:create` and disabled by `staff:disable` (operator commands). The owner grants access on Support access:
  - 1 hour to 7 days, an optional reason, read-only unless "allow changes" is ticked;
  - the owner can end a grant early.

  A staff member signs in on the store's login page and acts as the tenant's single `support` user (role `support`, created with the first grant). The staff member is recorded on every audit event. That user is hidden from Users and from counters.
  - A read-only grant runs every request in a `READ ONLY` transaction, so PostgreSQL refuses any change.
  - Page views are audited on the audit connection.
  - When the grant ends, the session ends at its next request.
  - Support holds every permission in the list above but none of the owner-only screens.

  Super admin has no business screens.

Parts:
- **Server:**
  - migration `000030`;
  - `Audit` and `AuditChain` (with the `audit:chain` and `audit:verify` commands);
  - the `AuditDigest` mail;
  - `Permissions` as a service;
  - `SupportAccess` and `StaffSignIn`;
  - `staff:create` and `staff:disable`;
  - audit calls in the services listed above.
- **Back office:**
  - Audit log page (events, windows, Check chain);
  - Permissions page;
  - Support access page;
  - the digest setting on the store screen;
  - the login page accepts staff under a grant.
- **Shell and POS:** no change.

#### Test list

Server (PHPUnit):
- `test_AUD_1_app_role_cannot_update_or_delete_audit_rows`
- `test_AUD_1_event_records_actor_reason_tenant_branch_before_after`
- `test_AUD_1_event_rolls_back_with_its_command`
- `test_AUD_1_refusal_is_kept_when_command_rolls_back`
- `test_AUD_1_sign_in_and_failed_sign_in_logged`
- `test_AUD_1_user_pin_and_store_setting_changes_logged`
- `test_AUD_1_back_office_document_logged_device_document_not`
- `test_AUD_1_approval_and_wrong_pin_logged`
- `test_AUD_1_nightly_chain_closes_each_day_over_audit_rows_and_inbox_hashes`
- `test_AUD_1_chain_links_windows_and_catches_up_missed_days`
- `test_AUD_1_verify_finds_a_changed_row`
- `test_AUD_1_digest_email_daily_weekly_or_off`
- `test_AUD_1_audit_page_is_owner_only_and_checks_chain`
- `test_PRM_1_default_permissions_match_previous_roles`
- `test_PRM_1_owner_grants_and_removes_a_permission`
- `test_PRM_1_owner_permissions_cannot_be_edited`
- `test_PRM_1_only_owner_edits_permissions`
- `test_PRM_1_granted_permission_opens_screen_and_service`
- `test_PRM_1_removed_permission_refuses_approval`
- `test_PRM_4_staff_account_created_by_operator_command`
- `test_PRM_4_staff_cannot_sign_in_without_grant`
- `test_PRM_4_owner_grants_time_limited_access`
- `test_PRM_4_read_only_grant_refuses_changes`
- `test_PRM_4_allow_changes_grant_permits_changes`
- `test_PRM_4_ended_or_expired_grant_ends_session`
- `test_PRM_4_support_activity_audited_and_shown_to_owner`
- `test_PRM_4_support_cannot_open_owner_only_screens`
- `test_PRM_4_support_user_hidden_from_users_and_counters`
- `test_PRM_4_only_owner_grants_support_access`
- RLS: tenant isolation for `audit_events`, `audit_windows`, `role_permissions` and `support_grants`

Manual acceptance pending: none beyond earlier slices. A real SMTP server for the digest is Netrex's production setup.

#### Result (2026-12-15)

All tests in the list pass. Tests first: "Slice 15 tests", then three fixes:
- fix 1 lists `staff_users` as a global table in the RLS test;
- fix 2 expects `UserRefused` (`unknown_user`) when the support user's role is changed;
- fix 3 makes these updates:
  - the test login helpers find the store's own login page, which now handles staff sign-in;
  - the chain test turns the digest off, so the real clock's `audit.digest_sent` event does not fill an "empty" day;
  - the counter state test reads `changes.cashiers`;
  - TEN-3: tenant-level tables (`audit_windows`, `role_permissions`, `support_grants`) are listed with the supporting tables. An event with no user or device carries the store's first branch, as core-tables.md §19f now says.

- **Migrations:**
  - **`000030`:** audit events, audit windows, `tenants.audit_digest`, role permissions, staff users, support grants and the `support` role.
  - **`000031`** is a forward repair of 000030: an audit event's legal entity and branch are NOT NULL (TEN-3).
- **Server:**
  - **`Audit`** records an event in the command's transaction. Refusals and events outside a command are written on a second connection, so they are kept when the command rolls back.
  - **`RolePermissions`** (no package; Q-186) checks every screen and service by the role's permission. The owner's overrides are kept in `role_permissions` and the defaults match the earlier roles.
  - **Audit events** cover users, PINs, roles, profiles, store settings, back-office documents, customers, promo codes, enrolment codes, approvals, wrong PINs, sign-ins and failed sign-ins, and the reconciliation run.
  - **`AuditChain`:** `audit:chain` runs nightly at 02:15 Asia/Karachi. It hashes each day's audit rows and inbox document hashes, chained to the day before, and catches up missed days.
  - **`audit:verify`** recomputes the chain.
  - **`AuditDigests`** emails the owners the day's hashes, daily, weekly or off, as set per store (Q-185).
  - **Support access (Q-187):** `staff:create` and `staff:disable` are operator commands. The owner grants access for 1 hour to 7 days, read-only or with changes. Staff sign in on the store's login page as the store's hidden `support` user. A read-only grant runs every request in a read-only transaction. Every page view and change is logged with the staff member's name.
- **Back office:** under "Setup":
  - **Permissions:** the owner ticks permissions for each role.
  - **Support access:** give or end access, and see what staff did.
  - **Audit log:** events, daily fingerprints and Check chain.
  - **Store settings** gain the digest frequency.
- **Shell and POS:** no change. The counters feed leaves out the support user.
- **Tests:** `phpunit.xml` sets `memory_limit` to 512M. The suite peaks at about 110 MB, so the default 128 MB ran out when a request rendered an error page late in the run. Main's own run was at the same edge.

Checks: server 431 tests, pint, `rules:check` (39 required rules have tests) and migration checksums pass. The dev database has migrations 000030 and 000031. On the dev data, `audit:chain` closed one window and `audit:verify` found the chain intact.

Owner tested on the dev server (2026-12-15). PR #21 opened for review. Follow-up Q-188: the audit log and digest move to Netrex (internal use; the digest is premium, set per tenant, hourly, daily or weekly).

#### Q-188 changes in this PR (2026-12-15)

The owner moved the audit trail to Netrex and made the activity summary premium (Q-188). Done in PR #21 before merge, rules first:
- AUD-1, PRM-4, traceability and core-tables §19f updated.
- Migration `000032` renames `tenants.audit_digest` to `activity_summary` (off, daily or weekly; default off) and removes the application role's `UPDATE` on it.
- The owner's Audit log page and the store screen's digest setting are removed. The Support access page lists grants only.
- Commands: `tenant:activity-summary --tenant --frequency` and `audit:trail --tenant --staff`.

Tests changed (replacing `test_AUD_1_digest_email_daily_weekly_or_off`, `test_AUD_1_audit_page_is_owner_only_and_checks_chain` and `test_PRM_4_support_activity_audited_and_shown_to_owner`; the store-setting part of `test_AUD_1_user_pin_and_store_setting_changes_logged` loses the digest):
- `test_AUD_1_fingerprints_emailed_weekly_to_every_owner`
- `test_AUD_1_activity_summary_daily_or_weekly_set_by_netrex`
- `test_AUD_1_audit_trail_not_a_tenant_screen_netrex_reads_it_under_grant`
- `test_PRM_4_support_activity_audited_owner_sees_grants_only`

Result of the Q-188 changes: the tests above pass after fix 4 and fix 5. Fix 5 drops `/admin/audit-log` from the screens support is refused, because the page no longer exists for anyone. The changes in detail:
- The activity summary counts sales and their net total; returns and exchanges, voids and cancellations; wrong PINs, failed sign-ins and other refusals; back-office stock documents; setting changes; users added and disabled; and support grants.
- "Discounts above the limit" is not counted, because the counter refuses a discount above the store's limit, so none happens.
- `tenant:activity-summary` is itself an audit event, `netrex.activity_summary`.

Checks: server 432 tests, pint, `rules:check` and migration checksums pass. The dev database has migration 000032.

### Slice 21: Rule coverage (TXN-3, TXN-4, STK-5, STK-8, STK-9, ACC-3, ENG-1; Q-192 to Q-197)

Branch: `slice-21-rule-coverage`, base commit 056ec40 (main after PR #23). Built in the main session (Q-157). Questions from the survey: Q-194 to Q-197, all answered by the owner on 2026-12-21 with the recommended option.

#### What the survey found

- **STK-5:** none of the online half is built. The counter does not check stock, there is no stock-override approval and no sell-through setting. The server never raises `NEGATIVE_STOCK`, which flags.md defines. Q-194 (a): all of it is built here.
- **ACC-3:** output tax on sales was never planned. The counter always sends `unregistered_retailer, 0`. Q-195 (a): this slice tests what is built and adds slice 26.
- **STK-9:** stock rows are written in sorted order and deadlocks retry, but no lock timeout is set. Q-196 (a): 2 seconds.
- **TXN-3, TXN-4, STK-8:** these look built. Tests only, plus any fixes the tests show.
- **Q-193:** six commands do not take `--staff`. Q-197 (a): a new `audit_events.server_login` column.

#### Plan

Docs and contracts first (one commit each):
- **registry.yml:**
  - The rules in scope become `required`, as do STK-4 and RET-4.
  - A new status `deferred` covers RX-3, REC-6 and ACC-6.
  - Every other `not_yet` rule carries `# slice N`.
- **slices.md:** a new slice 26, "Output tax for registered stores" (ACC-3), blocking any registered pilot store. A new pilot gate: every pilot store is unregistered.
- **sync-api.yaml:**
  - `StockItem.counted` (boolean);
  - `sell_through` (boolean) on every state response;
  - the approval action `stock_override`.
- **core-tables.md:**
  - `tenants.sell_through` (boolean, default false; only the owner sets it);
  - `audit_events.server_login` (text, null);
  - the `stock_override` approval action.

Server:
- **Migration `000033`:** `tenants.sell_through` and `audit_events.server_login`.
- **`SalePoster`:** a line of a counted product that leaves saleable stock below zero is flagged with one of these:
  - `STOCK_OVERRIDE` when it carries a valid `stock_override` approval;
  - `SELL_THROUGH` when it was captured online with the store's sell-through on;
  - otherwise `NEGATIVE_STOCK`.
- **`Approvals`:** gains `stock_override`, with a new permission `override_stock` (default: manager).
- **Store screen:** the owner switches sell-through on or off, which is an audit event. Choosing `registered` shows a warning that sales record no output tax until slice 26.
- **Posting transactions:**
  - Stage 2 and the back-office stock documents run `SET LOCAL lock_timeout = '2s'`.
  - In stage 2, 55P03 counts as temporary: it is retried with the same document ID and not counted.
  - In the back office it shows "Busy, try again".
- **`rules:check`:** fails on a `not_yet` rule with no `# slice N`, or naming a slice not in slices.md. It accepts `deferred` only for rules that deferred.md lists.
- **Operator commands:**
  - These require `--staff=<email>` of an enabled staff user: `tenants:create`, `tenants:paid-through`, `tenant:activity-summary`, `devices:enrolment-code`, `catalog:import` and `users:set-pin`.
  - `staff:create` and `staff:disable` require a super admin. The first `staff:create` needs none.
  - Each writes an audit event with `staff_user_id` and `server_login` (the operating-system user). An unknown or disabled email is refused, and the refusal is logged.
  - `server_login` enters the chained hash line only when it is not null.

Counter (POS and shell):
- From `stock_snapshot`, the counter keeps counted saleable on-hand per product, less its own unsynced sales.
- Online, a line that takes a counted product below zero is refused with "Not enough stock". A manager's PIN (`stock_override`) or the store's sell-through lets it through.
- Offline, nothing is refused.
- Uncounted products are never refused.

#### Test list

Server (PHPUnit):
- `test_TXN_3_app_role_cannot_update_or_delete_posted_rows`
- `test_TXN_3_sale_line_keeps_price_mrp_tax_batch_conversion_and_cost`
- `test_TXN_3_correction_is_a_new_document_original_unchanged`
- `test_TXN_4_every_contract_schema_version_has_a_decoder`
- `test_TXN_4_old_schema_versions_still_post`
- `test_TXN_4_unknown_schema_version_goes_to_review`
- `test_TXN_1_shuffled_duplicated_delayed_delivery_gives_same_stock_and_khata`
- `test_TXN_2_replayed_duplicates_change_nothing`
- `test_STK_4_only_saleable_stock_covers_a_sale`
- `test_STK_5_offline_sale_beyond_stock_posts_flagged_negative_stock`
- `test_STK_5_racing_online_sales_flag_negative_stock`
- `test_STK_5_uncounted_product_never_flagged`
- `test_STK_5_override_approval_flags_stock_override`
- `test_STK_5_override_approval_needs_permission`
- `test_STK_5_sell_through_flags_sell_through`
- `test_STK_5_only_owner_switches_sell_through_and_it_is_audited`
- `test_STK_5_state_sends_counted_and_sell_through`
- `test_STK_8_stock_kept_per_branch`
- `test_STK_8_prices_kept_per_branch`
- `test_STK_8_reports_per_branch`
- `test_STK_8_device_state_covers_its_branch_only`
- `test_STK_9_overlapping_multi_line_documents_never_deadlock`
- `test_STK_9_posting_runs_with_two_second_lock_timeout`
- `test_STK_9_lock_timeout_retries_same_document_uncounted`
- `test_STK_9_back_office_lock_timeout_says_busy`
- `test_ACC_3_unregistered_sale_posts_no_output_tax`
- `test_ACC_3_unregistered_purchase_tax_goes_into_cost`
- `test_ACC_3_registered_purchase_records_input_tax`
- `test_ACC_3_profile_change_never_changes_posted_lines`
- `test_ACC_3_choosing_registered_warns_no_output_tax`
- `test_ENG_1_not_yet_rule_without_slice_fails`
- `test_ENG_1_not_yet_rule_naming_unknown_slice_fails`
- `test_ENG_1_deferred_status_only_for_deferred_rules`
- `test_ENG_1_repository_registry_passes`
- `test_PRM_4_operator_commands_require_enabled_staff`
- `test_PRM_4_unknown_or_disabled_staff_refused_and_logged`
- `test_PRM_4_first_staff_create_needs_no_staff`
- `test_AUD_1_operator_command_records_staff_and_server_login`
- `test_AUD_1_server_login_hashed_only_when_present`

Shell (Rust, `tests/negative_stock.rs`; the stock check runs in the shell, which knows the snapshot, its own unsynced sales and whether it is online):
- `test_STK_5_online_sale_beyond_counted_stock_refused`
- `test_STK_5_own_unsynced_sales_count_against_stock`
- `test_STK_5_sell_through_lets_line_through`
- `test_STK_5_offline_sale_beyond_stock_allowed`
- `test_STK_5_uncounted_product_never_refused`
- `test_STK_5_manager_override_lets_line_through` (sale schema version 2, `approval_ref`; Q-198)
- `test_ACC_3_unregistered_receipt_has_no_tax_line`

POS (Vitest, `NegativeStock.test.tsx`):
- `test_STK_5_online_sale_beyond_counted_stock_refused` (the screen keeps the bill and says why)
- `test_STK_5_manager_override_lets_line_through` (approval dialog, then the bill again)

Existing tests changed by Q-193: the fixtures that run operator commands pass `--staff` of an enabled super admin (`TestCase::operatorStaff()`), and the registry fixtures name a slice for their `not_yet` rule and carry a `slices.md` and `deferred.md`.

Manual acceptance pending: none beyond earlier slices.

#### Result (2026-12-21)

All tests in the list pass: server 471, POS 87, shell 142. Lint is clean (pint, `rules:check` with 47 required rules, migration checksums, tsc, cargo fmt and clippy). Tests first: "Slice 21 tests", then five fixes:
- fix 1: a flagged sale posts as `posted_flagged`, as flags.md says;
- fix 2: the deadlock test's slowed inserts overlap for less than the 2-second lock timeout;
- fix 3 makes two updates:
  - the replay test expects the counted product's sales below zero flagged NEGATIVE_STOCK (both stores alike);
  - the older suspense-customer race test (slice 6b) sleeps 0.5 s per flag, under the lock timeout;
- fix 4: pint;
- fix 5: the shell sends sales at schema version 2 (envelope and clock tests), and a clippy finding.

- **Migration `000033`:** `tenants.sell_through`, the `stock_override` approval action, `audit_events.server_login`.
- **Server:**
  - **Sale posting** flags a counted product's line that leaves saleable stock below zero, line by line in bill order: `STOCK_OVERRIDE` with a valid `stock_override` approval (schema version 2; one approval covers lines of one sale only), else `SELL_THROUGH` when captured online with sell-through on, else `NEGATIVE_STOCK`. Uncounted products and late bills moved back against a count are never flagged. An exchange's new lines can only be `NEGATIVE_STOCK`.
  - **Decoder:** sale schema version 2 (`resources/contracts/sale.v2.schema.json`); version 1 still posts.
  - **Approvals:** `stock_override`, needing the new `override_stock` permission (manager yes, QP and cashier no; on the Permissions page as "Sell beyond stock at the counter").
  - **State feed:** `counted` on each stock item and the store's `sell_through` on every response.
  - **Locking:** `SET LOCAL lock_timeout = '2s'` (`LockTimeout`) when stage 2 starts a document, in every cost lock and in every back-office document. In stage 2 a timeout (55P03) is temporary: the document stays pending, uncounted, and the sweeper retries it. Back-office stock pages say "Busy, try again" and write nothing.
  - **Rules check:** a `not_yet` rule must name a slice in docs/slices.md and a `deferred` rule an item of docs/deferred.md.
  - **Operator commands** (`tenants:create`, `tenants:paid-through`, `tenant:activity-summary`, `devices:enrolment-code`, `users:set-pin`, `catalog:import`) take `--staff=<email>` of an enabled staff user. `staff:create` and `staff:disable` need a super admin, except the first `staff:create`. Their audit events carry the staff member and the server login, which the chain hashes only when present. A refusal for a known store is an audit event (`unknown_staff`, `disabled_staff`, `not_super_admin`). `tenants:create`, `tenants:paid-through` and `users:set-pin` now write audit events (`netrex.tenant_create`, `netrex.paid_through`, `user.pin`).
- **Back office:** Store settings gain "Sell beyond stock" (owner only, audited), and choosing "Registered" warns that sales still record no output tax (slice 26).
- **Shell (database schema 10):** `stock.counted` and the `sell_through` setting come from `/sync/state`. Online, with sell-through off, a sale that takes a counted product below zero (the snapshot less the counter's own unsynced sales) is refused with `not_enough_stock` unless it carries a manager's `stock_override` approval. Offline nothing is refused. Sales are sent at schema version 2 with `approval_ref` on each line.
- **POS:** the sale screen keeps the bill and says "Not enough stock for this bill. A manager can let it through.", with a "Manager override" button that opens the approval dialog and sends the bill again. Urdu strings added.
- **Owner checks on the dev server:**
  - Store settings: turn "Sell beyond stock" on and off; choose "Registered" and see the warning.
  - Permissions: "Sell beyond stock at the counter".
  - Counter, online: sell more than the counted stock and get refused; use "Manager override"; sell an uncounted medicine freely.
  - Operator commands now need `--staff=<your staff email>`.

### Slice 22a: Batch pick and expiry block (SAF-1 expiry, STK-2; Q-190, Q-199 to Q-204)

Branch: `slice-22a-batch-pick-expiry`, base commit ed9bbf0 (main after PR #24). Built in the main session (Q-157). Questions Q-199 to Q-204 answered by the owner on 2026-12-21 with option (a); Q-062 kept as built.

#### What the survey found

- The counter sends every line as `unconfirmed`; no scan or pick exists, and nothing reads a DataMatrix.
- The sale schema (v2) and flags.md already carry a line's batch, `batch_source` and `EXPIRED_BATCH_SOLD_OFFLINE`; no schema change is needed (Q-202).
- Counters get `presumed_gone` only; "confirmed gone" (Q-201) is new.
- The shell already keeps a trusted time (the later of its checkpoint and the last server time, plus monotonic time since).

#### Plan

Docs and contracts first (done): SAF-1 and STK-2 wording (Q-199), registry; sync-api.yaml `expiry_margin_days` and BatchItem `confirmed_gone`; flags.md `BATCH_NOT_CONFIRMED` and the `EXPIRED_BATCH_SOLD_OFFLINE` wording; core-tables.md `tenants.expiry_margin_days`.

Server:
- **Migration `000034`:** `tenants.expiry_margin_days` smallint 0 to 365, default 90, `UPDATE` for the app role.
- **`ExpiryMargin`** (Tenancy): read and set by the owner, audited through `SettingChanges`. Store settings shows the field. The Stock screen's "expires soon" status uses it instead of the fixed 90 days.
- **`BatchFacts::confirmedGone`** (Stock): per batch, from `batch_gone` marks and named returns (Q-201).
- **`StateFeed`:** `expiry_margin_days` on every response; `confirmed_gone` on each batch.
- **`SalePoster`:** an inline scanned batch is matched to the branch's batch of the product by number and expiry. A line naming a batch expired before the sale's date gets `EXPIRED_BATCH_SOLD_OFFLINE`; a line without a batch, for a product with a batch expired or within the margin on the sale's date, received or sighted at or before the sale and not confirmed gone, gets `BATCH_NOT_CONFIRMED`.

Shell (schema 11): `batches.confirmed_gone`, meta `expiry_margin_days`, both from `/sync/state`.
- Products carry `batch_question` (a batch not confirmed gone with expiry on or before the trusted date plus the margin).
- `Pos::batches_for_pick(product_id)`: batches not confirmed gone, soonest expiry first, each with `expired` and `expiring`.
- `SaleLineInput.batch`: `picked {batch_id}`, `scanned {number, expiry}` or `not_listed`. A sale is refused (`Error::BatchRequired`) when a line of a `batch_question` product has none, and (`Error::ExpiredBatch`) when a picked or scanned batch's expiry is before the trusted date; nothing is saved.
- A picked or known scanned batch prices the line at its own printed MRP, prorated (Q-061), and is sent as `batch_id` with `picked` or `scanned`; an unknown scanned batch is sent inline (number and expiry) at today's price; `not_listed` is sent `unconfirmed`.
- The receipt prints batch and expiry under lines with a batch.

Counter screen: adding a `batch_question` product opens the pick (expired rows shown, not choosable; "Not in this list"); a GS1 DataMatrix scan in the search box (`gs1.ts`: AI 01, 17, 10; day 00 is month end) finds the pack and sets the batch.

#### Test list

Server (PHPUnit, `tests/Feature/Stock/ExpiryBlockTest.php`):
- `test_SAF_1_state_carries_expiry_margin`
- `test_SAF_1_owner_sets_expiry_margin_audited`
- `test_SAF_1_stock_screen_expiring_uses_store_margin`
- `test_STK_2_batch_confirmed_gone_by_shelf_check`
- `test_STK_2_batch_confirmed_gone_when_named_returns_cover_its_lots`
- `test_STK_2_presumed_gone_batch_not_confirmed_gone`
- `test_STK_2_batch_received_again_after_gone_mark_not_confirmed_gone`
- `test_SAF_1_line_without_batch_flagged_batch_not_confirmed`
- `test_SAF_1_no_flag_when_batch_confirmed_gone_or_beyond_margin`
- `test_SAF_1_no_flag_for_batch_received_after_the_sale`
- `test_SAF_1_expired_batch_sold_offline_posts_flagged`
- `test_SAF_1_scanned_batch_matched_by_number_and_expiry`

Shell (cargo, `tests/expiry.rs`):
- `test_SAF_1_state_applies_margin_and_confirmed_gone`
- `test_SAF_1_sale_refused_without_batch_when_question_applies`
- `test_SAF_1_no_question_for_confirmed_gone_or_beyond_margin`
- `test_SAF_1_presumed_gone_batch_still_asks`
- `test_SAF_1_picked_expired_batch_blocked`
- `test_SAF_1_expiry_uses_later_of_pc_clock_and_server_time`
- `test_SAF_1_not_listed_sells_unconfirmed`
- `test_STK_2_picked_batch_priced_at_its_mrp_and_sent`
- `test_STK_2_scanned_batch_known_and_unknown`
- `test_SAF_1_pick_list_soonest_first_with_marks`
- `test_SAF_1_receipt_prints_batch_and_expiry`

Counter (vitest, `src/BatchPick.test.tsx`, `src/gs1.test.ts`):
- `test_SAF_1_adding_product_opens_batch_pick`
- `test_SAF_1_expired_batch_cannot_be_chosen`
- `test_SAF_1_not_in_this_list_adds_line`
- `test_STK_2_gs1_scan_sets_batch`
- `test_STK_2_gs1_parse_month_end_and_separator`

Manual acceptance pending (Windows): a real DataMatrix scanner sends the group separator; batch and expiry print legibly on the thermal receipt.

#### Result

Built 2026-12-21. All tests named in the test list pass, with no change to their meaning: one rustfmt-only test commit ("Slice 22a tests (fix 1)").

- Server: `composer test` 483 passed; `pint --test`, `rules:check` (48 required rules, SAF-1 now among them) and `migrations:checksums --check` clean.
- Shell: `cargo test` all suites pass; `cargo fmt --check` and `cargo clippy --all-targets -- -D warnings` clean.
- Counter: `npm test` 92 passed (26 files); `tsc --noEmit` clean.

Notes:
- Existing shell tests that build `SaleLineInput` gained `batch: None` (a new field; no other change).
- Exchanges price their new lines through the same path, so the batch question and the expiry block apply to them too; the server raises the expiry flags on sales only (flags.md).
- The receipt reprint shows the batch from the held document.
- The Urdu texts for the new screen words are drafts, like the rest, for the owner to check.

For the owner on the dev server: switch on "Batches at receiving", receive a product with a batch expiring within the margin, then on the counter add it (the pick opens; an expired batch cannot be chosen; "Not in this list" sells and the web review list shows `BATCH_NOT_CONFIRMED`), and set the margin on the Store screen.

Manual acceptance pending (Windows): a real DataMatrix scanner sends the group separator; batch and expiry print legibly on the thermal receipt.

### Slice 16a: Monitoring, backup scripts and runbook (REC-2, REC-5; Q-191, Q-205 to Q-210)

Branch: `slice-16a-monitoring-backups`, base commit 50d2efd (main after PR #25). Built in the main session (Q-157). Built and tested on the Mac; nothing here needs the VPS (Q-205).

#### What the survey found

- `reconcile:nightly` logs each difference at error level and stores it in `reconciliation_differences`; its comment says "the alert channel comes with the REC slice".
- The lease is not stored: `LeaseIssuer` issues the earlier of now + 14 days and paid-through + grace at every sync, so a counter's lease end is `devices.last_synced_at` + 14 days, capped by the paid-through date.
- The counter already shows a banner once its lease has lapsed, and holds `lease_expires_at`.
- Review queue: `document_postings.status = 'review'`. Inbox backlog: `status = 'pending'`.
- Failed jobs go to the file failer (no `failed_jobs` table). Horizon is not installed; the queue is Redis.
- No pgBackRest, GnuPG, `pg_dump` on the PATH; PostgreSQL 18 binaries are in `/opt/homebrew/opt/postgresql@18/bin`.
- Prescription files do not exist yet (22b, 22c on hold), so REC-2's off-site file copy waits for them.

#### Plan (Q-206 to Q-210 answered (a), owner 2026-12-21)

Rules first: REC-5 gains the Q-191 alerts (reconciliation differences in product quantity and khata; leases ending within 3 days, shown to the store too; the uptime check outside the hosting provider, which is built in 16b). Registry: REC-5 `required`; REC-2 stays `not_yet # slice 16b`.

Server (`App\Modules\Monitoring`):
- **Migration `000035`:** `host_status` (core-tables.md 19g; Q-210), written by the owner role, read by the app role.
- **Checks**, one class each, returning ok or a failure with a message: `DatabaseHealth`, `WalArchiveAge`, `BackupFreshness` and `HostReports` (from `host_status`), `QueueBacklog`, `InboxBacklog`, `ReviewQueueGrowth`, `DiskUsage` (from `host_status`), `FailedJobs`, `UnsyncedCounters`, `ReconciliationDifferences`, `LeasesEndingSoon`. Store-level checks run per tenant through `TenantTransaction`. Limits in `config/monitoring.php` (Q-207).
- **`monitor:check`**, scheduled every 5 minutes: runs the checks, emails `MONITOR_ALERT_EMAIL` when a check starts failing, every 6 hours while it fails, and once when it clears; state in the cache (Q-206).
- **`LeaseWarnings`** (Sync): counters of the store whose lease ends within 3 days; a notice on Store settings for owners and managers.

Counter: a "Sync soon" banner when its lease ends within 3 days (Q-206).

Ops scripts (`server/ops/`): `pgbackrest.conf` template (`archive_timeout = 60`, repository cipher), `backup-full.sh`, `backup-dump.sh` (custom-format dump, GnuPG to a public key), `report-host.sh` (disk and `pgbackrest info` into `host_status`); the backup scripts record their result in `host_status`, `restore-pitr.sh`, `restore-dump.sh` (Q-208). `composer test:ops` runs them against a throwaway cluster (Q-209).

Runbook: `docs/runbook-operations.md`: deploy, schedules, alert meanings and first response, backup and restore steps, key handling.

#### Test list

Server (PHPUnit, `tests/Feature/Monitoring/MonitorChecksTest.php`):
- `test_REC_5_database_health_fails_when_a_role_cannot_connect`
- `test_REC_5_wal_archive_age_over_limit_alerts`
- `test_REC_5_backup_older_than_26_hours_alerts`
- `test_REC_5_failed_backup_run_alerts`
- `test_REC_5_queue_backlog_over_limit_alerts`
- `test_REC_5_inbox_pending_over_10_minutes_alerts`
- `test_REC_5_review_queue_growth_alerts`
- `test_REC_5_disk_over_80_percent_alerts`
- `test_REC_5_host_not_reporting_for_15_minutes_alerts`
- `test_REC_5_app_role_cannot_write_host_status`
- `test_REC_5_failed_job_alerts`
- `test_REC_5_counter_unsynced_over_24_hours_alerts`
- `test_REC_5_revoked_counter_or_lapsed_store_not_alerted`
- `test_REC_5_nothing_fails_on_a_healthy_system`, `test_REC_5_wal_archive_failure_count_rising_alerts`, `test_REC_5_no_backup_reported_alerts_when_required` (added while writing)
- `test_REC_5_reconciliation_quantity_or_khata_difference_alerts`
- `test_REC_5_reconciliation_value_or_lots_difference_not_alerted`
- `test_REC_5_lease_ending_within_3_days_alerts`
- `test_REC_5_lease_capped_by_paid_through_date`

Server (`tests/Feature/Monitoring/MonitorCommandTest.php`):
- `test_REC_5_alert_sent_once_when_check_starts_failing`
- `test_REC_5_alert_repeats_after_6_hours`
- `test_REC_5_cleared_email_sent_once`
- `test_REC_5_store_sees_leases_ending_soon`
- `test_REC_5_lease_notice_hidden_from_cashier`
- `test_REC_5_schedule_runs_every_5_minutes`, `test_REC_5_manager_sees_only_own_branch_leases` (added while writing and in fix 3)

Ops (PHPUnit, `tests/Ops/BackupScriptsTest.php`, `composer test:ops`, Mac only):
- `test_REC_2_archive_timeout_ships_a_segment_on_a_quiet_database`
- `test_REC_2_full_backup_then_point_in_time_restore`
- `test_REC_2_encrypted_dump_round_trip`
- `test_REC_2_dump_unreadable_without_private_key`
- `test_REC_5_report_host_records_disk_and_backup_times`
- `test_REC_5_failed_backup_recorded_in_host_status`

Counter (vitest, `src/StatusBanners.test.tsx`):
- `test_REC_5_counter_shows_sync_soon_within_3_days`
- `test_REC_5_no_sync_soon_banner_beyond_3_days`

Manual acceptance pending: none on Windows beyond the banner; the real object storage and the outside uptime check are 16b.

#### Result

Built 2026-12-21. Server suite 513 passed; `composer test:ops` 6 passed (about 90 seconds, throwaway cluster on port 54329); POS vitest 94 passed; Pint, `rules:check` (49 required rules, REC-5 now required) and migration checksums clean; `tsc` clean. Rust untouched.

- REC-5 changed first (Q-191). REC-2 stays `not_yet # slice 16b`: the off-site copies are 16b.
- Migration `000035` `host_status` (Q-210); `App\Modules\Monitoring` (checks `DatabaseHealth`, `WalArchive`, `Hosts`, `Queues`, `Stores`; `Monitor`; `monitor:check` every 5 minutes; `MonitorAlert` email); `LeaseIssuer::expiresAt` shared with `LeaseWarnings`.
- Lease warning for the store: a banner on every back-office page for owners and managers (Store settings is owner-only, noted under Q-206), branch-scoped like the device screen; the counter shows "Sync soon" 3 days ahead, with Urdu text.
- `server/ops`: templates, `backup-full.sh`, `backup-dump.sh` (GnuPG to the Netrex public key), `restore-pitr.sh`, `restore-dump.sh`, `report-host.sh`. `composer test` now runs `--testsuite=Feature`; `composer test:ops` runs the `Ops` suite.
- `docs/runbook-operations.md`: deploy, keys, backups, cron, alerts and first response, both restores, testing on the Mac.
- Found while testing: PostgreSQL's checkpointer starts during startup recovery and sleeps a full `checkpoint_timeout` before it honours `archive_timeout`, so the first forced WAL switch after a restart can take up to 5 minutes. Documented in the runbook; the test cluster uses `checkpoint_timeout = 30s`.
- Test fixes: fix 1 (fixtures), fix 2 (ops helper, gpg agent, first checkpoint), fix 3 (`host_status` as a global table in the RLS test; branch scope), fix 4 (Redis down), fix 5 (no alert email set).
- Owner's dev test (2026-12-21): `monitor:check` found a real unsynced counter; the lease banner showed for the owner and the manager. It also found `monitor:check` crashing with Redis stopped: its state was in the app cache (Redis). It now uses its own file store (`MONITOR_CACHE_STORE`), and an unreadable queue is a `queue_backlog` alert.

Manual acceptance pending: the counter's "Sync soon" banner on Windows (with the slice 7 lease checks). For 16b: object storage repository, dump copy to the second provider, the outside uptime check, real email delivery from the VPS.


### Slice 18: Catalog linking and provisional items (CAT-3; Q-211 to Q-217)

Branch: `slice-18-catalog-linking`, base commit 3cf238a (main after PR #26). Built in the main session (Q-157).

#### What the survey found

- Linking means `products.concept_id` set. No concept exists yet, and nothing creates one: verified concepts are slice 19. `catalog:import` adds every product unlinked.
- `UNLINKED_PRODUCT`, `PROVISIONAL_ITEM` and `PROVISIONAL_NAME_ONLY` are in the flag check constraint but never raised. `SalePoster::productFor` posts a provisional line against the suspense product with no flag (Q-038, Q-040).
- The counter cannot sell a provisional item: a scan that finds no pack does nothing.
- Purchase entry (supplier invoice, quick-receive) only picks products already in the catalog; the app role cannot write `products` or `packs`.
- No go-live flag exists. Operator commands use `RunsAsStaff` (`--staff`, Q-193, Q-197). The owner's daily audit digest exists (slice 15).

#### Plan

Q-211 to Q-217 answered (a) by the owner, 2026-12-21. The owner staffs the queue for the pilot (Q-217).

Contracts first: core-tables.md gains `catalog_link_queue` and the functions `add_store_product`, `queue_provisional_item`, `link_due_at` and `overdue_link_queue`; flags.md gives the details of `UNLINKED_PRODUCT`, `PROVISIONAL_ITEM` and `PROVISIONAL_NAME_ONLY`. Registry: CAT-3 `required`.

Server:
- **Migration `000036`:** `catalog_link_queue` (global, no grant to the app role; rows of kind `product` or `provisional`), the four functions (`SECURITY DEFINER`, owner role, fixed `search_path`), and a backfill of the catalog's unlinked products as `import` rows.
- **Posting** (`SalePoster`): `UNLINKED_PRODUCT` on a line of a product with no concept; `PROVISIONAL_ITEM` on every provisional line, plus `PROVISIONAL_NAME_ONLY` with no scan code; details carry the item, quantity, MRP and any catalog product its scan code now matches. Stock still moves against the suspense product. Each provisional item is queued through `queue_provisional_item`.
- **Operator commands** (`App\Modules\Catalog`, all `--staff`): `concepts:create`, `catalog:link`, `catalog:link-provisional`, `catalog:queue`, `catalog:unlinked --tenant`. `catalog:import` queues its new products.
- **Monitor:** a `LinkQueue` check alerts when a queue row is past its due time.
- **Back office:** "New product (not in the catalog)" on the supplier invoice and quick-receive forms (owners and managers) through `add_store_product`; the Products page shows "Not yet linked" and a count of active unlinked products; a "New items sold" page for owners and managers (managers: own branch); one line in the owner's daily digest.

Counter: "Sell as a new item" when a scan finds no pack, and "Item not in the catalog" for name only; the shell builds the provisional line (`pack_units` 1, at the MRP entered, no discount share), caps name-only lines at 5 per shift, refuses a scan code it knows and keeps provisional lines out of returns.

#### Test list

Server (`tests/Feature/Catalog/LinkingTest.php`):
- `test_CAT_3_concept_create_and_link_need_staff`
- `test_CAT_3_link_sets_concept_and_closes_queue_row`
- `test_CAT_3_relink_is_logged_with_before_and_after`
- `test_CAT_3_suspense_product_cannot_be_linked`
- `test_CAT_3_catalog_import_queues_new_products`
- `test_CAT_3_queue_lists_oldest_first_with_due_times`
- `test_CAT_3_due_same_day_or_noon_next_day_after_18`
- `test_CAT_3_unlinked_lists_store_active_unlinked_products`
- `test_CAT_3_app_role_cannot_read_or_write_link_queue`

Server (`tests/Feature/Catalog/StoreProductTest.php`):
- `test_CAT_3_purchase_entry_adds_unlinked_product_to_catalog_and_queue`
- `test_CAT_3_purchase_entry_refuses_gtin_already_in_catalog`
- `test_CAT_3_new_product_received_on_the_invoice_line`
- `test_CAT_3_cashier_cannot_add_new_product`
- `test_CAT_3_products_page_shows_not_yet_linked_count`

Server (`tests/Feature/Catalog/ProvisionalPostingTest.php`):
- `test_CAT_3_unlinked_product_line_flagged`
- `test_CAT_3_linked_product_line_not_flagged`
- `test_CAT_3_provisional_scan_line_flagged_against_suspense`
- `test_CAT_3_provisional_name_only_line_flagged_twice`
- `test_CAT_3_provisional_scan_matching_catalog_still_posts_as_sent`
- `test_CAT_3_provisional_item_queued_once_per_scan_code`
- `test_CAT_3_link_provisional_closes_row_and_changes_no_posting`

Server (`tests/Feature/Catalog/NewItemsSoldTest.php`):
- `test_CAT_3_new_items_page_lists_provisional_lines_by_day`
- `test_CAT_3_manager_sees_own_branch_new_items_only`
- `test_CAT_3_cashier_cannot_open_new_items_page`
- `test_CAT_3_digest_counts_yesterdays_name_only_items`

Server (`tests/Feature/Monitoring/MonitorChecksTest.php`):
- `test_REC_5_link_queue_overdue_alerts`

Counter (cargo, `tests/provisional.rs`):
- `test_CAT_3_provisional_scan_line_sent_as_provisional`
- `test_CAT_3_known_scan_code_refused_as_provisional`
- `test_CAT_3_name_only_capped_at_5_per_shift`
- `test_CAT_3_provisional_line_takes_no_discount`
- `test_CAT_3_provisional_line_not_returnable`

Counter (vitest, `src/Provisional.test.tsx`):
- `test_CAT_3_unknown_scan_offers_sell_as_new_item`
- `test_CAT_3_item_not_in_catalog_needs_a_name`
- `test_CAT_3_known_scan_adds_the_product`
- `test_CAT_3_cap_refusal_shown`

#### Result

Built 2026-12-21. Server suite 539 passed; POS vitest 98 passed; cargo tests all pass; Pint, `rules:check` (50 required rules, CAT-3 now required), migration checksums, `tsc`, `cargo fmt` and `clippy -D warnings` clean.

- Migration `000036` `catalog_link_queue` with `link_due_at`, `add_store_product`, `queue_provisional_item` and `overdue_link_queue`; the requester columns are `requested_tenant_id`, `requested_branch_id` and `requested_user_id` because the table is global (a `tenant_id` column makes the tests treat it as tenant-owned).
- `App\Modules\Catalog`: `Linking`, `StoreProducts`, `NewItemsSold`, commands `concepts:create`, `catalog:link`, `catalog:link-provisional`, `catalog:queue`, `catalog:unlinked --tenant` (all `--staff`). `catalog:import` queues its new products. `SalePoster` raises the three flags and queues provisional items. Monitor check `link_queue`.
- Back office: "New product (not in the catalog)" on the supplier invoice and quick-receive pages; Products shows "Not yet linked" and the count; "New items sold" page under Reports; the digest line.
- Counter: SQLite schema 12 (`shifts.name_only_count`); `SaleInput.provisional_lines`, sent after the catalog lines with no discount share, kept out of `bill_lines` (not returnable) and local stock; a known GTIN is refused; the 6th name-only item in a shift is refused (`name_only_cap`). Sale screen: "New item" dialog on an unknown barcode, an "Item not in the catalog" button, a "Not in catalog" badge on the line, Urdu text.
- Notes added under Q-214 (rx capture level `none` until 22b) and Q-215 (the digest is weekly by default).
- Test fixes: fix 1 (jsonb key order; timezone of monitor times), fix 2 (the slice 9 unlinked product fixture stays unlinked, since `makeProduct` now links by default).
- Owner's dev test (2026-12-21): passed.

Manual acceptance pending: the "New item" dialog with a real barcode scanner on Windows, and the provisional line on the printed receipt.


### Slice 20: Unpaid stores (PRM-6; Q-218 to Q-221)

Branch: `slice-20-unpaid-stores`, base commit 5c2f90f (main after PR #27). Built in the main session (Q-157).

#### What the survey found

- `tenants.paid_through_date` and `tenants:paid-through <slug> <date> --staff` exist (Q-078, Q-110, Q-193); `LeaseIssuer` ends leases at the paid-through date plus `LICENCE_GRACE_DAYS`; `LeaseWarnings::storeLapsed()` already tells whether a store is past it. No billing status column.
- Every back-office document goes through `Stock\BackOfficeDocument::create`.
- `/sync/documents` accepts every valid document; `/approvals` authorises counter returns and voids online.
- The counter blocks new sales and pay-outs once its lease lapses at a shift close (SYN-4); nothing tells it the store is unpaid.
- Nothing exports a store's data.
- Registry: PRM-6 `not_yet # slice 20`.

#### Plan

Q-218 to Q-221 answered (a) by the owner, 2026-12-21. No new tables, columns or dependencies.

Contracts first: core-tables.md defines "unpaid" and what it refuses under `tenants`; sync-api.yaml adds `store_unpaid` (required) to StateResponse and DocumentBatchResult and the 403 `store_unpaid` to `/approvals`. Registry: PRM-6 `required`.

Server:
- **`Tenancy\StoreBilling`:** `unpaid()` and `notice()` for the current tenant from `paid_through_date` and `LeaseIssuer::expiresAt`; `refuseIfUnpaid()` throws `Tenancy\Exceptions\StoreUnpaid`.
- **Back-office documents:** `BackOfficeDocument::create` calls `refuseIfUnpaid()`, so supplier invoices, quick-receive, counts and opening stock, supplier returns and payments and quarantine are refused. A Livewire exception listener turns `StoreUnpaid` into a danger notification. Master data stays editable.
- **Sync:** `/sync/documents` unchanged (every document accepted); `store_unpaid` in both responses; `/approvals` refuses with 403 `store_unpaid`.
- **Banner:** `BillingNotice` on every back-office page for owners and managers (due, then unpaid).
- **Export data page** (owner only, paid or unpaid): CSV downloads of products with stock on hand, customers with khata balances, suppliers with dues, and sales lines and purchase lines for a date range; each an audit event `export.<dataset>`.

Counter: `store_unpaid` from each state and documents response kept in the device database (absent: unchanged); `admit_new_document` refuses new sales and pay-outs with `store_unpaid`; status carries it; the sale screen shows "Store unpaid: new sales are blocked. Syncing still works." and disables Pay (Urdu too).

#### Test list

Server (`tests/Feature/Billing/UnpaidStoreTest.php`):
- `test_PRM_6_unpaid_from_end_of_paid_through_plus_grace`
- `test_PRM_6_null_paid_through_is_never_unpaid`
- `test_PRM_6_unpaid_store_refuses_back_office_documents`
- `test_PRM_6_refusal_shown_on_supplier_invoice_page`
- `test_PRM_6_master_data_stays_editable`
- `test_PRM_6_new_paid_through_date_lifts_read_only`
- `test_PRM_6_pending_bills_still_sync_and_post`
- `test_PRM_6_sync_responses_carry_store_unpaid`
- `test_PRM_6_approvals_refused_when_unpaid`
- `test_PRM_6_payment_due_banner_during_grace`
- `test_PRM_6_unpaid_banner_once_unpaid`

Server (`tests/Feature/Billing/ExportDataTest.php`):
- `test_PRM_6_export_products_with_stock`
- `test_PRM_6_export_customers_with_khata_balances`
- `test_PRM_6_export_suppliers_with_dues`
- `test_PRM_6_export_sales_lines_for_date_range`
- `test_PRM_6_export_purchase_lines_for_date_range`
- `test_PRM_6_export_works_when_unpaid`
- `test_PRM_6_only_owner_can_export`
- `test_PRM_6_each_export_is_audited`

Counter (cargo, `tests/unpaid.rs`):
- `test_PRM_6_unpaid_response_blocks_new_sales`
- `test_PRM_6_paid_response_lifts_the_block`
- `test_PRM_6_pending_bills_sync_while_unpaid`
- `test_PRM_6_response_without_field_leaves_state`

Counter (vitest, `src/Unpaid.test.tsx`):
- `test_PRM_6_unpaid_banner_shown_and_pay_disabled`

#### Result

Built 2026-12-21. Server suite 558 passed; POS vitest 99 passed; cargo tests all pass; Pint, `rules:check` (51 required rules, PRM-6 now required), migration checksums, `tsc`, `cargo fmt` and `clippy -D warnings` clean. No migration, table, column or dependency added.

- `Tenancy\StoreBilling` (`unpaid`, `refuseIfUnpaid`, `notice`), using the new `LeaseIssuer::graceEnds`, so the web and the leases end at the same instant. `Tenancy\Exceptions\StoreUnpaid`.
- `BackOfficeDocument::create` refuses while unpaid; a Livewire `exception` listener shows the refusal as a danger notification. Each poster already runs in its own savepoint, so nothing is half-written.
- `store_unpaid` in `/sync/state` and `/sync/documents`; `/approvals` answers 403 `store_unpaid`. `/sync/documents` still accepts every document.
- `BillingNotice` banner (owners and managers); Setup > Export data (owner): `Tenancy\DataExport` CSVs of products, customers, suppliers, sales lines and purchase lines, every branch, audit event `export.<dataset>`. Text cells starting like a spreadsheet formula get a leading apostrophe.
- Counter: `store_unpaid` kept in the device database from each response (absent: unchanged); `admit_new_document` refuses with `Error::StoreUnpaid`; status carries it; the sale screen shows "Store unpaid: new sales are blocked. Syncing still works." (Urdu too) and disables Pay.
- Runbook-operations section 8: billing and unpaid stores.
- Test fix 1: Pint quote style in `ExportDataTest`.

Owner's dev test (2026-12-21): passed. Steps: set a store's paid-through date to yesterday and see the "Payment due" banner; set it 8+ days back and check that a supplier invoice is refused, a customer edit still saves, a counter sale syncs but the counter then blocks Pay with the unpaid banner, and Export data downloads each CSV; then set a future date and check everything works again.

Manual acceptance pending: the unpaid banner and blocked Pay on the Windows counter.


### Slice 25: Recalls (SAF-1 recalls, RX-5 recalls; Q-222 to Q-227)

Branch: `slice-25-recalls`, base commit f0101dc (main after PR #28). Built in the main session (Q-157). Q-222 to Q-227 answered (a) by the owner, 2026-12-22.

#### What the survey found

- `/sync/state` sends `recalled` false on every batch; the counter stores it and does nothing with it. The flag code `RECALLED_BATCH_SOLD_OFFLINE` exists and is never raised.
- The counter's batch pick, the unskippable question and the expired-batch block (slice 22a) are in place, and work for exchanges too.
- Returns to a distributor already have the reason "recalled", from saleable stock or a quarantine lot.
- Quarantine lots are customer return lines only; nothing moves saleable stock to quarantine. `BatchFacts` expects a document that takes a batch off the shelf to join its "confirmed gone" facts (Q-201).
- No recall table, page or permission exists.

#### Plan

Docs and contracts first: SAF-1 and STK-2 wording (Q-224), registry (RX-5 `required`), flags.md, sync-api.yaml (`recalls`, RecallItem), core-tables.md section 19i.

Server:
- **Migration `000037`:** `recalls`, `recall_batches`, `recall_pulls`; `documents.doc_type` gains `recall_pull`.
- **`Stock\RecalledBatches`:** the standing recalls of a branch, with `to_pull`; read by sync, posting, receiving and quarantine.
- **`Stock\Recalls`:** record, pull, withdraw, list and the bills that sold a number. Permission `recalls`.
- **`StateFeed`:** `recalls` on every response; `recalled` on each batch, re-sent when a recall changes.
- **`SalePoster`:** `RECALLED_BATCH_SOLD_OFFLINE`; `BATCH_NOT_CONFIRMED` covers recalled batches.
- **`Quarantine`:** no release while the recall stands. **Receiving:** warning `batch_recalled`. **`StockValueReplay`:** costs `recall_pull`.
- **Web:** Stock > Recalls: record, enter units found, bills with this batch, withdraw.

Shell (schema 13): table `recalls`, replaced from each response. `batch_question` also for a recalled batch not confirmed gone; `PickBatch.recalled`; `CatalogPack.recalls` (every recalled number, each with `to_pull`); `Error::RecalledBatch` for a picked or scanned recalled number.

Counter screen: recalled rows in red and disabled in the pick; a warning toast with the numbers when the product is added; a recalled scan is refused.

#### Test list

Server (`tests/Feature/Stock/RecallsTest.php`):
- `test_RX_5_record_recall_with_batches_audited`
- `test_RX_5_recall_refusals`
- `test_RX_5_recalls_need_permission_and_stay_in_the_branch`
- `test_RX_5_recall_records_are_never_edited_or_deleted`
- `test_RX_5_pull_moves_units_to_quarantine_at_average_cost`
- `test_RX_5_pull_of_zero_units_marks_the_batch_gone`
- `test_RX_5_pull_beyond_stock_refused`
- `test_RX_5_batch_received_again_is_to_pull_again`
- `test_RX_5_pulled_lot_not_released_until_withdrawn`
- `test_RX_5_reconciliation_agrees_after_a_pull`
- `test_RX_5_bills_that_sold_the_batch`
- `test_RX_5_receiving_a_recalled_number_warns`
- `test_SAF_1_state_carries_recalls_and_recalled_batches`
- `test_SAF_1_withdrawn_recall_leaves_the_state`
- `test_SAF_1_recalled_batch_sold_posts_flagged`
- `test_SAF_1_line_without_batch_flagged_while_recalled_batch_not_gone`

Server (`tests/Feature/Stock/RecallScreenTest.php`):
- `test_RX_5_recalls_screen_records_pulls_and_withdraws`
- `test_RX_5_quarantine_screen_refuses_release_of_recalled_lot`

Shell (cargo, `tests/recalls.rs`):
- `test_SAF_1_recalled_batch_opens_the_question`
- `test_SAF_1_picked_recalled_batch_blocked`
- `test_SAF_1_scanned_recalled_number_blocked_without_record`
- `test_SAF_1_recall_blocks_offline_and_withdrawal_lifts_it`
- `test_SAF_1_recall_warning_until_pulled`

Counter (vitest, `src/Recalls.test.tsx`):
- `test_SAF_1_recalled_batch_cannot_be_chosen`
- `test_SAF_1_recall_warning_shown_when_product_added`
- `test_SAF_1_recalled_scan_refused`

#### Result

Built 2026-12-22. Server suite 576 passed; POS vitest 102 passed; cargo tests all pass; Pint, `rules:check` (52 required rules, RX-5 now required), migration checksums, `tsc`, `cargo fmt` and `clippy -D warnings` clean. Migration `000037` adds `recalls`, `recall_batches`, `recall_pulls` and the `recall_pull` document type; shell schema 13 adds `recalls`. No dependency added.

- `Stock\Recalls` (record, pull, withdraw, rows, bills) and `Stock\RecalledBatches` (what stands, what stood at a sale, what holds a quarantine lot). Audit events `recall.record`, `recall.withdraw` and `document.recall_pull`.
- A pull writes a `return_lines` lot, so quarantine, returns to a distributor and reconciliation work on it unchanged; the Quarantine list shows "Recall" where a return shows its receipt.
- "Bills with this batch" also finds scans of a number the store had no record of, read from the signed sale. Voided bills and returned units are left out.
- Stock > Recalls is the page `RecallsPage`. Receiving warns on a recalled number and needs the tick.
- Counter: recalled batches red and disabled in the pick; a warning when a product with a number still to pull is added; a recalled scan refused; Urdu strings.
- A counter that has not been updated keeps working but does not block recalled scans; its sales are flagged `RECALLED_BATCH_SOLD_OFFLINE`.
- Test fixes: (1) no backdating of append-only rows; (2) the bills modal read through its own assertion; (3) row-level security rows for the new tables. The full suite also caught a sale with an extreme time zone offset failing the recall check; the time is now compared in UTC.

Owner's dev test (2026-12-22): passed.

Manual acceptance pending: the recalled pick, warning and refused scan on the Windows counter with a real scanner.


### Slice 19: Medicine classification (CAT-2, RX-2; Q-228 to Q-233)

Branch: `slice-19-medicine-classification`, base commit f6eadbd (main after PR #29). Built in the main session (Q-157). Q-228 to Q-233 answered (a) by the owner, 2026-12-22.

#### What the survey found

- `rule_versions` and `concept_classifications` exist (slice 4), read-only to the app role, with no rows and nothing that writes them. Medicinal, licence restriction and QP supervision are missing.
- `/sync/state` already sends each product's capture level and controlled flag from its concept's classification under the version in force, and re-sends on a change. The counter stores both and acts on neither: that is 22b and 22c, on hold. This slice changes nothing at the counter.
- `CAPTURE_INCOMPLETE` is contracted but not raised; it stays with 22b.

#### Plan

- **Migration `000038`:** the three fields and the two contradiction checks; `rule_versions` refuses an unverified version in force; the two rule versions; `concept_classification_history`, insert-only.
- **`Catalog\Classification`** (owner role): the worksheet and its import. All or nothing; blank rows skipped; rows equal to the current answers change nothing; each row must still name the concept it was exported for.
- **Commands** (`--staff`): `concepts:worksheet {file} [--rule-version=PB_DR_2007] [--all]`, `concepts:classify {file} --verified-by --verified-on`. The rule version is a worksheet column, so a file cannot be imported under the wrong one.
- Runbook-mac-herd section 9: the pharmacist's worksheet.

#### Test list

Server (`tests/Feature/Catalog/ClassificationTest.php`):
- `test_RX_2_both_rule_versions_exist_and_2007_is_in_force`
- `test_RX_2_unverified_version_cannot_be_put_in_force`
- `test_RX_2_draft_classification_does_not_reach_the_counter`
- `test_CAT_2_worksheet_lists_unclassified_concepts_with_brands`
- `test_CAT_2_worksheet_never_overwrites_a_file`
- `test_CAT_2_worksheet_neutralises_spreadsheet_formulas`
- `test_CAT_2_classify_records_pharmacist_staff_and_history`
- `test_CAT_2_classify_needs_staff_pharmacist_and_date`
- `test_CAT_2_one_bad_row_refuses_the_whole_file`
- `test_CAT_2_contradictory_classifications_refused`
- `test_CAT_2_blank_and_unchanged_rows_change_nothing`
- `test_CAT_2_correction_keeps_the_earlier_answer`
- `test_CAT_2_history_is_never_edited_or_deleted`
- `test_CAT_2_linked_product_inherits_classification_and_unlinked_does_not`
- `test_CAT_2_app_role_cannot_write_regulatory_fields`

#### Result

Built 2026-12-22. Server suite 591 passed; POS vitest 102 passed; cargo tests all pass; Pint, `rules:check` (54 required rules, CAT-2 and RX-2 now required), migration checksums, `tsc`, `cargo fmt` and `clippy -D warnings` clean. Migration `000038`. No dependency added; nothing changed in `pos/`.

- `Catalog\Classification` with `concepts:worksheet` and `concepts:classify`. A row must still name its concept's ingredients, strength and form, so a sorted or shifted column is refused. The worksheet never overwrites a file, and text that a spreadsheet would read as a formula gets a leading apostrophe.
- `TestCase` keeps the two seeded rule versions between tests.
- Test fix 1: a fixed in-force date in the test clean-up, since the superuser's and the app's current dates can differ.
- The slice's questions were renumbered from Q-229 to Q-234 down to Q-228 to Q-233 (owner, 2026-12-22). Migration `000038` had already been applied, so its comments (ENG-5), and the earlier commit messages, keep the old numbers: read each as one lower.
- No real medicine is classified: that needs the contracted pharmacist's signed worksheet.

Owner's dev test (2026-12-22): passed. Steps: create a staff account and a made-up medicine, export the worksheet, see a contradictory answer refused, then import the corrected one.

### Slice 22b: Prescription capture and records (RX-1, RX-4, SAF-5, PRM-3, PRM-5; Q-234 to Q-240)

Branch: `slice-22b-prescriptions`, base commit 8715b85 (main after PR #30). Built in the main session (Q-157).

#### What the survey found

- The sale schema (versions 1 and 2) and the return schema (an exchange's new lines) already carry `rx` with all four levels, prescriber, patient and `dispensed_by_user_id`. Typed capture needs no new sale version.
- The counter stores each product's capture level and controlled flag, but sends `capture_level` `none` on every line.
- The server ignores `rx`: no prescriber, patient or prescription table exists, and `CAPTURE_INCOMPLETE` is never raised.
- No row-level security policy uses `app.user_role` yet; PRM-5's will be the first. `inbox.raw_bytes` holds the signed bill, patient details included, and any role's session in the store can select it.
- Only the `local` private disk works today; the `s3` disk needs a package that is not installed.
- No real medicine is classified yet, so every product asks for an acknowledgement (Q-055).

Q-234 to Q-240 answered (a) by the owner, 2026-12-22.

#### Plan

- **Contracts:** core-tables.md section 19j; `CAPTURE_INCOMPLETE` details; `prescribers` in `/sync/state`. No new sale version or endpoint.
- **Migration `000039`:** `prescribers`, `patients`, `prescriptions`, `prescription_lines`, `prescription_photos` with role policies; `record_prescription`; `signed_document`, `signed_bytes`; no `SELECT` on the raw bytes.
- **`Prescriptions\Capture`** (posting, sales and exchanges): the level each line needs, the flag, the record. **`Prescriptions\Prescriptions`:** list, patient search, open, photos, each access audited.
- **Web:** Prescriptions page for QP, manager and owner.
- **Logs:** a database error is reported without its values.
- **Shell (schema 14):** `prescribers`; the capture each line needs, enforced at the sale; batch always asked for a controlled product, typed from the pack when not listed; another dispenser by PIN.
- **Counter screen:** "Medicines checked" tap, the prescription form, who dispensed, Urdu strings.
- Decided while planning: the counter sends a prescriber inline every time, also one picked from the list, so a prescriber lost in a restore never matters.

#### Test list

Server (`tests/Feature/Prescriptions/CaptureTest.php`):
- `test_RX_1_line_below_the_required_level_posts_flagged`
- `test_RX_1_line_at_or_above_the_required_level_is_not_flagged`
- `test_RX_1_unlinked_and_provisional_lines_need_an_acknowledgement`
- `test_RX_1_exchange_new_lines_are_checked_and_recorded`
- `test_RX_1_prescription_reference_recorded_once_for_its_lines`
- `test_RX_4_full_record_creates_prescriber_and_patient`
- `test_RX_4_same_prescriber_and_patient_reused_only_on_exact_match`
- `test_RX_4_unknown_prescriber_and_patient_ids_still_post`
- `test_PRM_3_controlled_line_records_who_dispensed`
- `test_RX_4_prescribers_sync_to_the_counter_and_patients_never`

Server (`tests/Feature/Prescriptions/PatientDataTest.php`):
- `test_PRM_5_only_qp_manager_and_owner_see_rows`
- `test_PRM_5_only_posting_writes_prescriptions`
- `test_PRM_5_prescriptions_never_edited_or_deleted`
- `test_PRM_5_raw_bytes_not_readable_and_documents_carry_no_rx`
- `test_SAF_5_database_errors_are_logged_without_values`

Server (`tests/Feature/Prescriptions/PrescriptionScreenTest.php`):
- `test_PRM_5_page_only_for_qp_manager_and_owner`
- `test_SAF_5_list_shows_no_patient_details`
- `test_SAF_5_opening_a_record_is_logged`
- `test_SAF_5_patient_search_logged_without_the_text`
- `test_RX_4_photo_added_and_opened_privately`
- `test_RX_4_photo_refusals`
- `test_RX_4_voided_bill_keeps_its_prescription`

Shell (cargo, `tests/prescriptions.rs`):
- `test_RX_1_acknowledgement_needed_and_sent`
- `test_RX_1_prescription_reference_needed_and_sent`
- `test_RX_1_full_record_needed_and_sent_offline`
- `test_RX_1_exchange_new_lines_need_the_capture`
- `test_SAF_4_controlled_product_always_asks_for_its_batch`
- `test_SAF_4_typed_batch_from_the_pack`
- `test_PRM_3_dispensed_by_signed_in_user_or_a_user_with_their_pin`
- `test_RX_4_prescribers_searched_offline`
- `test_SAF_5_patient_not_on_receipt_or_bill`

Counter (vitest, `src/Prescriptions.test.tsx`):
- `test_RX_1_one_tap_covers_every_line`
- `test_RX_1_prescription_entered_once_for_the_bill`
- `test_RX_1_line_with_its_own_prescription`
- `test_RX_1_missing_fields_marked`
- `test_SAF_4_batch_typed_from_the_pack`
- `test_PRM_3_another_dispenser_needs_their_pin`

#### Result

Built 2026-12-22. Server Feature suite 613 passed (run in four parallel parts, each on its own PostgreSQL); cargo tests 176 passed (30 programs); POS vitest 108 passed; Pint, `rules:check` (59 required rules; PRM-3, PRM-5, SAF-5, RX-1 and RX-4 now required), migration checksums, `tsc`, `cargo fmt` and `clippy -D warnings` clean. Migration `000039`; counter schema 14. No dependency added.

- Test fixes: fix 1 (`select *` on `inbox` is now refused), fix 2 (`find_bill` answers an option), fix 3 (items not in the catalog need the tap).
- Patient details stay in the open bill's memory on the counter: the bill shows only the prescriber, and Clear or a saved bill removes them.
- "Medicines checked" is unticked when another medicine that needs it is added, so the tap always covers the whole bill.
- The Urdu texts for the new screen words are drafts, like the rest, for the owner to check.
- Found, not fixed (slice 18): `bill_detail` in `pos.rs` reads `product_id` on every line, and a provisional line has none, so opening a bill with an item not in the catalog on the counter's Bills screen fails. Handled on its own branches, not here.

Owner's dev test (2026-12-22): passed. Steps: runbook-mac-herd section 9, "Trying the prescription capture".

### Slice 22c: Controlled register (SAF-4, PRM-3, RX-5; Q-242 to Q-248)

Branch: `slice-22c-controlled-register`, base commit d9c31d0 (main after PR #32). Built in the main session (Q-157).

#### What the survey found

- `Stock\StockLedger::record` is the only writer of `stock_movements`, so register entries can be written there, in the movement's transaction, for sales, returns, voids, purchases, quick-receives, counts, recall pulls, quarantine and returns to a distributor.
- 22b already records everything else an entry needs: prescriber, patient, reference and who dispensed, by document and line. The counter captures them offline and needs no change.
- Movements are also posted by sessions that may not read patient data (PRM-5), so entries need a `SECURITY DEFINER` writer, as `record_prescription` is.
- A batch typed from the pack that the server does not know is only in the signed sale (`signed_document`), not on the movement.
- `server_epoch` is a setting (`sync.server_epoch`); nothing records when it started.
- `LATE_REGISTER_ENTRY`, `REGISTER_DISCREPANCY` and `REGISTER_REISSUED` are contracted but never raised.
- Lock order: numbering needs a lock per branch, taken after the cost and balance locks (STK-9). An exchange writes movements twice, so its new lines' cost rows must be locked before the first write.

Q-242 to Q-248 answered (a) by the owner, 2026-12-22.

#### Plan

- **Contracts:** core-tables.md section 19k; the three flags' details; reconciliation check `register`.
- **Migration `000040`:** `register_entries`, insert-only, readable by QP, manager and owner; its writer function.
- **`Register\Register`** (called by `StockLedger`): which products are controlled under the version in force, number, balance, late, opening and discrepancy entries. **`Register\RegisterBook`:** list, uncounted controlled medicines, printout, audited.
- **Web:** Controlled register page and print page.
- **Reconciliation:** each medicine's last balance against its stock.
- Nothing changes in `pos/`.

#### Test list

Server (`tests/Feature/Register/RegisterTest.php`):
- `test_SAF_4_every_movement_of_a_controlled_product_is_an_entry`
- `test_SAF_4_moves_between_shelf_and_quarantine_are_no_entry`
- `test_SAF_4_only_controlled_products_are_entered`
- `test_SAF_4_one_series_per_branch_with_a_balance_per_medicine`
- `test_SAF_4_two_counters_at_once_get_consecutive_numbers`
- `test_SAF_4_exchange_enters_the_return_and_the_new_line`
- `test_SAF_4_late_entry_is_marked_and_earlier_balances_stay`
- `test_SAF_4_a_fast_counter_clock_does_not_make_later_entries_late`
- `test_SAF_4_missing_stock_posts_with_a_discrepancy_entry`
- `test_STK_7_stock_before_the_first_count_is_opened_as_not_counted`
- `test_SAF_4_late_bill_after_a_count_enters_its_count_correction`
- `test_SAF_4_register_opens_with_the_stock_when_a_medicine_becomes_controlled`
- `test_STK_7_entries_say_not_counted_until_the_first_count`
- `test_SAF_4_entries_after_a_restore_are_marked_reissued`
- `test_TXN_5_register_entries_post_with_their_document_or_not_at_all`
- `test_SAF_4_reconciliation_finds_a_register_that_is_not_the_stock`
- `test_PRM_5_register_entries_only_for_qp_manager_and_owner`
- `test_RX_5_register_prescriptions_and_recalls_are_never_deleted`

Server (`tests/Feature/Register/RegisterScreenTest.php`):
- `test_PRM_5_register_page_and_printout_only_for_qp_manager_and_owner`
- `test_SAF_5_register_list_shows_no_patient_details`
- `test_SAF_4_list_filtered_by_medicine`
- `test_SAF_4_printout_has_what_the_paper_register_has`
- `test_SAF_5_each_printout_is_logged_without_patient_details`
- `test_SAF_4_a_printed_day_never_changes`
- `test_SAF_4_printout_marks_reissued_and_discrepancy_entries`
- `test_SAF_4_print_action_opens_the_print_page`
- `test_SAF_4_printout_refuses_a_bad_range`
- `test_STK_7_controlled_medicines_never_counted_are_listed`

#### Result

Built 2026-12-22. Server Feature suite 643 passed; Pint, `rules:check` (60 required rules, SAF-4 now required) and migration checksums clean. Nothing changed in `pos/`, so its tests were not run here. Migrations `000040` and `000041`. No dependency added.

- `Register\Register` picks the movements that belong in the register; the database function `record_register_entries` numbers and writes them, since a cashier's or device's session may not read the register.
- `StockLedger::record` now returns the entries it wrote, and `SalePoster` raises the three flags from them.
- An exchange locks its new lines' cost rows before its returned lines are entered, so it cannot deadlock with a sale over the register's lock.
- A bill that arrives after a count of its medicine enters twice: the sale, and the count correction that STK-10 posts with it.
- A mistyped `SERVER_EPOCH_STARTED_AT` is reported and ignored; it never stops a sale.
- Test fix 1: the fixtures' sales are dated before today's counts, so the counts are moved back; a count-correction test and a print-action test added.
- Test fix 2, from the owner's dev test: a first count that opens a medicine's register marked the stock from before it as counted. Migration `000041` marks that opening entry not counted.
- Also from the dev test: a first count of products with no trade price names them and says to activate them under Products (`test_STK_7_count_of_products_never_activated_names_them`, `CountScreensTest`).
- Not covered: narcotics have no electronic register in R1 (plan.md); a returned or voided line shows no batch when that batch was typed from the pack and the server does not know it.

Owner's dev test: passed 2026-12-22. Steps: runbook-mac-herd section 9, "Trying the controlled register".

### Slice 24: Substitute suggestions by salt (SAF-3, PRM-3; Q-249 to Q-252)

Branch: `slice-24-substitutes`, base commit 0222209 (main after PR #34). Built in the main session (Q-157).

#### What the survey found

- `concepts` already holds ingredients, strength and form, and products link to one (slices 18, 19). No new catalog data model is needed, but the salt data itself is not loaded: the dev database has 2 linked products of 10, both test rows.
- The counter gets only the concept's `form`. Its search matches brand names and barcodes, so salt search needs `/sync/state` to send the ingredients and strength.
- The counter already checks another user's PIN offline (`confirm_dispenser`, Q-238) and knows each user's role.
- Nothing in the sale or return contract records a substitution or who confirmed it.

Q-249 to Q-252 answered (a) by the owner, 2026-12-22.

#### Plan

- **Contracts:** `sale.v3.schema.json`; ProductItem `ingredients`, `strength`, `substitute_concept_id`; core-tables.md section 19l; flag `SUBSTITUTE_NOT_CONFIRMED`.
- **Migration `000042`:** `sale_substitutions` and the flag code.
- **Server:** sale version 3 decodes; `Catalog\Substitutions` records a line's substitution at posting, flags it, and reads the web list. `StateFeed` sends the three fields. Web page Substitutions.
- **Shell:** database version 15; `substitutes(product_id)`; `confirm_substitute` returns a confirmation tied to that pair of products, which the bill line then names; sales are sent as version 3.
- **Counter:** search by salt; the salt on each card; "Substitutes" on a card that has any; the QP's PIN, or one tap when the QP is signed in; "In place of ..." on the bill line; who dispensed shown for a substitute too.
- Deploy order: the server first, as with every new document version. An older server would hold version 3 sales for review.

#### Test list

Server (`tests/Feature/Catalog/SubstitutionTest.php`):
- `test_SAF_3_state_sends_the_salt_and_the_verified_concept`
- `test_SAF_3_state_sends_no_substitute_concept_for_an_unverified_medicine`
- `test_SAF_3_classifying_a_concept_resends_its_products_for_substitutes`
- `test_PRM_3_substitution_records_who_confirmed_and_who_dispensed`
- `test_SAF_3_substitution_moves_the_stock_of_the_brand_sold`
- `test_SAF_3_substitution_not_confirmed_by_a_qp_posts_flagged`
- `test_SAF_3_substitution_with_an_unknown_product_still_posts`
- `test_SAF_3_substitution_without_a_dispenser_does_not_decode`
- `test_TXN_4_sale_versions_1_and_2_still_decode_without_substitutions`
- `test_TXN_3_substitutions_are_never_changed_or_deleted`
- `test_SAF_3_substitutions_page_lists_what_was_asked_for_and_sold`
- `test_SAF_3_substitutions_page_only_for_qp_manager_and_owner`
- `test_SAF_3_manager_sees_own_branch_substitutions_only`

Shell (`pos/src-tauri/tests/substitutes.rs`):
- `test_SAF_3_catalog_carries_the_salt`
- `test_SAF_3_substitutes_are_other_brands_of_the_same_verified_concept`
- `test_SAF_3_substitutes_in_stock_come_first`
- `test_SAF_3_qp_confirms_with_their_own_pin_offline`
- `test_SAF_3_signed_in_qp_confirms_without_a_pin`
- `test_SAF_3_only_a_qp_confirms`
- `test_SAF_3_confirmation_is_for_that_pair_only`
- `test_SAF_3_confirmation_lasts_one_bill_and_survives_a_lock`
- `test_PRM_3_substitute_line_names_who_dispensed`
- `test_SAF_3_no_substitutes_on_an_exchange`
- `test_SAF_3_controlled_substitute_still_needs_batch_and_full_record`

Counter (`pos/src/Substitutes.test.tsx`):
- `test_SAF_3_search_by_salt_adds_without_a_confirmation`
- `test_SAF_3_name_matches_come_before_salt_matches`
- `test_SAF_3_substitutes_button_only_where_there_are_any`
- `test_SAF_3_substitute_added_only_after_the_qp_confirms`
- `test_SAF_3_signed_in_qp_confirms_with_one_tap`
- `test_SAF_3_no_qp_no_substitute`
- `test_SAF_3_substitute_is_its_own_line`
- `test_SAF_3_substitute_with_a_batch_question_keeps_its_confirmation`
- `test_SAF_3_no_substitutes_during_an_exchange`
- `test_PRM_3_substitute_shows_who_dispensed`

#### Result

Built 2026-12-22. Server Feature suite 656 passed, shell 194, counter 118; Pint, `rules:check` (61 required rules, SAF-3 now required), migration checksums, `tsc`, `cargo fmt` and clippy clean. Migration `000042`, device schema 15. No dependency added.

- The confirmation is kept in the shell's memory for one bill: it survives a lock, not a restart of the app. The counter then asks for the substitute to be chosen again.
- The screen gets the signed-in user only to offer the one-tap confirmation; the shell checks it again, and the sale still takes its cashier from the shell.
- An enrolled counter pulls everything once after the update, so its products get their salts.
- Test fix 1: the existing checks that list the sale versions and the tenant tables now include version 3 and `sale_substitutions`.
- Not covered: the salt data itself. Substitutes appear only once brands are linked to concepts and the pharmacist's worksheet is imported.

Owner's dev test: passed 2026-12-22. Steps: runbook-mac-herd section 9, "Trying substitutes".

### Slice 23: Super admin panel (PRM-4, AUD-1; Q-253 to Q-256)

Branch: `slice-23-super-admin-panel`, base commit 7febf07 (main after PR #35). Built in the main session (Q-157). Brought forward from "after pilots" by the owner, 2026-12-23.

#### What the survey found

- Everything Netrex does is an operator command run as the owner role, with the staff member checked by `OperatorStaff` (Q-193). The services behind them can be called by a panel unchanged, except that three commands write their audit events themselves.
- The Livewire update route runs every request inside a store's tenant transaction, so a panel on a host that is no store would get 404.
- The audit trail reader (`AuditViewer`) already needs an active grant and logs each reading.
- Filament's authenticator-app sign-in is installed with its packages; no dependency is added.

Q-253 to Q-256 answered (a) by the owner, 2026-12-23.

#### Plan

- **Contracts:** core-tables.md section 19f: `staff_users.app_code_secret` and "The Netrex panel".
- **Migration `000043`:** the column.
- **Support:** `Staff` model and `staff` guard; `OperatorStaff::beginPanel`; `NetrexDesk`, the one service the panel's screens call, which checks the staff member and role for each action; `staff:reset-code`.
- **Tenancy:** `StoreOperations` holds the three store changes with their audit events, for the commands and the panel; the slug `netrex` is reserved.
- **Panel:** host and session middleware; Stores, Linking, Catalog files, Audit trail and Staff screens.

#### Test list

`tests/Feature/Support/NetrexPanelTest.php` (sign-in and hosts):
- `test_PRM_4_panel_only_on_the_netrex_host`
- `test_PRM_4_slug_netrex_is_reserved`
- `test_PRM_4_sign_in_needs_password_then_app_code`
- `test_PRM_4_sign_in_form_posts_on_the_netrex_host`
- `test_PRM_4_staff_without_a_code_can_only_set_one_up`
- `test_PRM_4_disabled_staff_session_ends`
- `test_PRM_4_store_user_cannot_enter_the_panel`
- `test_PRM_4_staff_session_does_not_open_a_store`
- `test_PRM_4_app_code_secret_is_stored_encrypted`
- `test_PRM_4_reset_code_needs_a_super_admin`

`tests/Feature/Support/NetrexDeskTest.php` (what each role may do):
- `test_PRM_4_support_cannot_do_super_admin_work`
- `test_PRM_4_role_and_disabling_are_checked_on_every_action`
- `test_AUD_1_panel_changes_write_the_same_events_as_commands`
- `test_AUD_1_refused_panel_change_is_logged_in_the_store_trail`
- `test_PRM_4_store_list_shows_account_data_only`
- `test_PRM_4_super_admin_cannot_disable_themself`
- `test_CAT_3_panel_links_and_records_the_staff_member`

`tests/Feature/Support/NetrexScreensTest.php`:
- `test_PRM_4_stores_screen_lists_and_changes_stores`
- `test_PRM_4_support_sees_no_super_admin_screens_or_actions`
- `test_PRM_4_staff_screen_creates_disables_and_resets`
- `test_CAT_3_linking_screen_works_the_queue`
- `test_CAT_2_worksheet_downloads_and_imports`
- `test_CAT_1_catalog_file_imports`
- `test_AUD_1_trail_only_under_an_active_grant_and_each_reading_logged`

`tests/Feature/Support/NetrexDashboardTest.php` (added after the owner's first dev test, Q-257):
- `test_PRM_4_dashboard_counts_stores_by_billing_and_lists_payments_due`
- `test_REC_5_dashboard_counts_counters_and_those_not_syncing`
- `test_CAT_3_dashboard_counts_catalog_work_waiting`
- `test_REC_5_dashboard_shows_failures_without_hiding_them_from_the_monitor`
- `test_PRM_4_dashboard_is_the_super_admins_first_page_only`

#### Result

Built 2026-12-23. Server Feature suite 685 tests passed (run in parallel parts; the incremental-sync tests that the parallel run disturbs passed when run alone); Pint, `rules:check` and migration checksums clean. Migration `000043`. No dependency added. Nothing changed in `pos/`, so its tests were not run.

- The suite was run in four parts at once, each on its own database. Eight incremental-sync tests failed that way and passed when their classes ran alone: the sync cursor is `pg_snapshot_xmin`, which waits for open transactions anywhere on the PostgreSQL server, other databases included. Run the sync tests with nothing else on the server.
- The sign-in, the code setup and all five screens were also opened in a browser on a throwaway database.
- A super admin cannot disable their own account in the panel, so the last one is not locked out by a slip. The command still allows it.
- Test fix 1: the home page only forwards to Stores, so it is not in the list of pages a staff member without a code is kept from; the unlinked count is read from its notification; the worksheet's blank row has one comma more than the test had.
- Not in the panel: `audit:verify` and `monitor:check` stay commands. There is no way to change a staff password yet, by command or in the panel: disable the account and make a new one with another email.
- Known cost: the Stores screen reads each store in its own tenant transaction, which is fine for the pilots and would need another way at hundreds of stores.
- Deploy: `netrex.<product domain>` needs DNS and a certificate, as each store's address does (slice 16b).

Owner's dev test: passed 2026-12-23, the dashboard asked for after the first round (Q-257) included. Steps: runbook-mac-herd section 10a.

### Store dashboard (PRM-1, PRM-5, ACC-1, ACC-2, ACC-5; Q-258 to Q-260)

Branch: `store-dashboard`, base commit da0d85d (main after PR #36). Built in the main session (Q-157). Not a slice: asked for by the owner at the slice 23 dev test, 2026-12-23.

#### What the survey found

- `/admin` is Filament's stock dashboard with no widgets, so every store user lands on an empty page.
- Nearly every figure already has a service that checks the permission and the branch. Only quick-receives still without an invoice and quarantine lots need a count of their own.
- Those services log a refused event when the permission is missing, so the dashboard must check first and not call them.

Q-258 to Q-260 answered (a) by the owner, 2026-12-23.

#### Plan

- **Contract:** core-tables.md section 19m.
- **Service:** `Reports\StoreDashboard::figures(User)`; a section the user may not see is null.
- **Page:** `Filament\Pages\StoreDashboard` in place of Filament's, at the same address and route name. It only renders.
- No migration, column, endpoint or dependency.

#### Test list

`tests/Feature/Reports/StoreDashboardTest.php`:
- `test_ACC_5_dashboard_shows_today_and_yesterday_as_the_daily_report_does`
- `test_ACC_1_dashboard_totals_khata_and_distributor_dues`
- `test_STK_2_dashboard_counts_stock_by_status`
- `test_STK_6_dashboard_counts_deliveries_without_an_invoice_after_48_hours`
- `test_RX_5_dashboard_counts_quarantine_and_recalled_batches_to_pull`
- `test_REC_5_dashboard_counts_counters_not_syncing`
- `test_ACC_2_dashboard_shows_the_latest_reconciliation`
- `test_STK_7_dashboard_names_controlled_medicines_never_counted`
- `test_PRM_1_dashboard_shows_each_figure_only_with_its_permission`
- `test_PRM_1_dashboard_shows_the_users_own_branch_only`
- `test_TEN_2_dashboard_shows_no_other_store`
- `test_PRM_1_dashboard_page_for_each_role`
- `test_PRM_5_support_sees_no_prescription_section`

#### Result

Built 2026-12-23. Server Feature suite 698 passed; Pint, `rules:check` and migration checksums clean. No migration, column, endpoint or dependency. Nothing changed in `pos/`, so its tests were not run.

- Checked in a browser on a throwaway database as manager, QP and cashier; every link opens, and it fits a phone.
- `LeaseWarnings::notSyncing` now holds the count of counters behind, used by the Netrex dashboard too.
- The Quarantine page lists the whole store's lots, the dashboard the user's branch only. The same thing while stores have one branch (deferred.md).
- Known cost: the page works out the whole Stock screen and two daily reports at each opening. Not measured on a large store.

Owner's dev test: passed 2026-12-23. Steps: runbook-mac-herd section 10, "Trying the store dashboard".

### Fixes after product testing (Q-261 to Q-270)

Branch: `mac-test-fixes`, base commit 21b4b66 (main after PR #37). Built in the main session (Q-157). Not a slice: the owner asked for the problems found while testing the whole product on a Mac to be fixed before the Windows tests, 2026-12-28.

#### Plan

Highest severity first, each with a failing test before its fix. Q-261 to Q-270 answered (a) by the owner, 2026-12-28, with their contract changes in the first commit.

- **Selling:** a slow server no longer holds the counter up (SYN-4); a typed decimal is refused, not read as a number 10 or 100 times too big (SAF-2, ACC-4); the bill is fixed while it saves (SYN-2).
- **Money:** back-office amounts in rupees (Q-264); cash rounds down to the whole rupee (Q-268); a first count keeps its rate, so a count of 0 is no nightly difference (Q-265); a pay-out above the drawer's cash asks first (Q-267).
- **Access:** password length, change and reset (Q-261, Q-262); the authenticator code for Netrex staff at a store too (Q-263).
- **Clarity:** times in Karachi time, names in place of emails, plain messages in English and Urdu, what is short and how many are left, room for the bill on a small window (Q-266, Q-269, Q-270).
- **Back office and Netrex:** search and pages on Stock, row buttons first, address rules and wording, lists that refresh, read-only support told so, a cap on promo caps.

Migration `000044` (the rate a first count used: `rate_amount_paisa`, `rate_units` on `stock_count_lines`). No dependency or API endpoint added.

#### Test list

- POS, new files: `CashRounding`, `CounterClarity`, `ReturnsClarity`, `Register`; the others are added to the existing files.
- Shell, among others: `test_ACC_1_a_number_with_92_is_the_same_mobile_number`, `test_PRM_1_a_slip_names_people_not_emails`, `test_SYN_6_document_without_open_shift_opens_one_with_zero_float` and the stock refusal in `negative_stock.rs`.
- Server, among others: `test_RET_3_ACC_4_void_and_cancel_give_back_a_rounded_bill_exactly`, `test_STK_2_stock_page_searches_and_pages`, `test_STK_6_row_buttons_come_first`, `test_STK_10_count_screens_ask_for_single_units`, `test_PRM_4_read_only_save_on_a_screen_answers_423`.

#### Result

Built 2026-12-28. Server Feature suite 718 tests (one more added after that run passed on its own), POS 145 and shell 200, all passed; Pint, `rules:check`, migration checksums, `tsc`, `cargo fmt` and clippy clean.

- Checked in a browser: the sale and returns screens with a made-up shell, in English and Urdu at 1280 x 800; Stock, Products and Stock counts on a throwaway database. Stock opened in 0.14 s with 3,000 medicines, none with stock or batches. The real counter app was not opened.
- The screen tests of the last group (returns, sale screen, enrolment) were written before their fixes but not run to see them fail first.
- `rate_units` on `stock_count_lines` is a bigint, not the integer of `trade_price_units`: it holds a stock quantity.
- A change refused under read-only support access is no longer in the error log, so it raises no alarm.
- A customer already saved as `92300…` keeps that number until someone saves the customer again.
- The price CSV has a new header; an old file is refused.

Owner's dev test: passed 2026-12-28. Steps: runbook-mac-herd section 10, "Trying the fixes after product testing".

### Fixes after the Windows tests

Branch: `windows-fixes`, on top of the Windows build commits, base commit 4e647e3 (main after PR #38). Built in the main session (Q-157). Not a slice: the owner asked for the counter app problems found on a real Windows PC to be fixed, 2026-12-29.

#### Plan and test list

- **Updates (SYN-9):** the copy taken before a local migration is synced through a handle open for writing, which Windows requires; before, the app did not open after an update with a migration. Tests: the existing `update.rs` and `db.rs` tests, run on Windows by the `Windows build` workflow.
- **Reprint (RET-1, RET-2, RET-3):** a return, exchange, cancellation or void prints its slip again, with the drawer shut. `test_RET_1_return_and_exchange_slips_reprint`, `test_RET_2_slip_of_a_return_without_a_bill_reprints`, `test_RET_3_cancel_and_void_slips_reprint`.
- **One window (SYN-2):** a second start on Windows shows the window that is already open. `test_SYN_2_second_copy_waits_until_the_first_ends`.
- **Clarity (LOC-1, LOC-2):** a too short enrolment code and a missing receipt printer are named in plain words; the Urdu screens no longer scroll sideways. `test_LOC_2_a_code_that_is_too_short_is_called_wrong`, `test_SYN_5_reprint_without_a_printer_names_the_printer`, `test_LOC_1_nothing_is_parked_outside_the_screen`.

No crate, table, column or endpoint added; one more feature of the `windows` crate already in use (`Win32_UI_WindowsAndMessaging`).

#### Result

Built 2026-12-29. POS 147 and shell 205 tests passed on Linux; `tsc`, `cargo fmt` and clippy clean. The new screen and slip tests were seen to fail on the old code. The server is unchanged, so its tests were not run.

- Not run on Windows yet: the update fix and the single window can only be proven there.
- A cancellation or void document holds only its total, so its slip is rebuilt from the counter's own records. When units of the bill came back earlier, an odd paisa may sit on another line than on the first print; the total is always the document's.

Owner's dev test: pending, with the Windows installers.

### App builds on demand

Branch: `app-builds-on-demand`, base commit eb196ae (main after PR #39). Built in the main session (Q-157). Not a slice: asked for by the owner, 2026-12-31, to give the counter app to two testers.

#### Plan and test list

- **Builds:** the counter app is built only by hand (GitHub, Actions, App builds), for Windows, Mac or both, with a version number and the server's address. The tests on pull requests and `main` stay as they are.
- **Server address (SYN-7):** the app knows the address it was built with, so nothing is set by hand on a counter PC. `PHARMICA_API_URL` on the PC still wins when it is set. `test_SYN_7_a_counter_uses_the_address_its_installer_was_built_with`.
- **Urdu (LOC-1):** "Roll", "Piece" and "Injection" on the medicine tiles. `test_LOC_1_rolls_pieces_and_injections_are_in_urdu`.

No crate, package, table, column or endpoint added.

#### Result

Built 2026-12-31. POS 148 and shell 206 tests passed on the Mac; `tsc`, `cargo fmt` and clippy clean. Both new tests were seen to fail first. The server is unchanged, so its tests were not run.

- The Mac disk image was built on the owner's Mac with an address and a version of its own. The workflow itself has not run on GitHub yet.
- The update installer (0.1.1) is no longer built each time: give a higher version instead.
- The printer name still comes from `PHARMICA_PRINTER` on the PC (default `POS-80`).

Owner's dev test: passed, confirmed 2027-01-01, with the Mac test app.

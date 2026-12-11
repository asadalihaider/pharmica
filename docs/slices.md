# Build slices (in order)

Each slice: fresh Claude Code session, plan mode, approve the test list, implement, review the diff in a second fresh session against `docs/rules` and `docs/deferred.md`, read money and stock code yourself, commit.

| # | Slice | Rules in scope |
|---|---|---|
| 1 | Contracts (plan mode, reviewed line by line, committed to `docs/contracts/`): document envelope (fields, signature, schema version, device sequence, install epoch; hash = exact bytes), sale JSON schema, flag codes, posting-fact categories, OpenAPI for `/sync/documents` and `/sync/state`, core tables | TXN, SYN-3 |
| 2 | Foundation: tenancy, row-level security, transaction middleware, CI with cross-tenant tests and the rule-ID test check | TEN-1–TEN-4, ENG-1, ENG-5 |
| 3 | Walking skeleton (no UI): a script signs a sale, posts it to the inbox, stage 2 posts it, stock moves | TXN-1, TXN-2, TXN-5, STK-1 |
| 4 | Shell skeleton: Tauri, encrypted SQLite, one sale screen, receipt print, sync with the skeleton, device registration and `/sync/state` (Q-050) | SYN-2 (SQLite full-sync save before printing, database key in Windows secure storage; Q-047), SYN-3, SYN-5 |
| 5 | Costing and purchases, using the accountant's worked examples as tests | STK-3, STK-6, STK-7, STK-10 |
| 6 | Khata, tenders and cash closing | ACC-1, ACC-4, SYN-6 |
| 7 | Offline hardening: lease, clocks, epochs, journal drive, update rings | SYN-2 (journal and database key backup; Q-047, Q-048), SYN-4, SYN-7, SYN-8, SYN-9 |

Slices 2–7 are the first pilot scope. Later slices: returns and exchanges (RET), catalog and linking (CAT), controlled register (SAF-4), permissions and audit (PRM, AUD), reports and reconciliation (ACC-2), restore drill (REC).

## Prompt template

> Read CLAUDE.md, docs/decisions.md, docs/deferred.md, docs/rules/<families>.md and docs/contracts/. Implement slice <n>: <description>. Rules in scope: <IDs>. Out of scope: everything else. First list the tests you will write per rule ID and the files you will touch. Do not write code until I approve.

## Review prompt (fresh session)

> Read CLAUDE.md, docs/rules/ and docs/deferred.md. Review this diff only for: does it violate any rule in docs/rules, or build anything in docs/deferred.md? List violations with rule IDs. Do not suggest improvements.

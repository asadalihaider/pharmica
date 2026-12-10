# Project: PharmicaPro (R1)

The design is frozen. Your job is to implement it, not improve it.

- `docs/decisions.md`, `docs/rules/` and `docs/contracts/` are authoritative. Never contradict them.
- `docs/deferred.md` lists things you must not build, stub or prepare for.
- If a rule is ambiguous or seems wrong, stop, add an entry to `docs/questions.md`, and ask. Do not resolve it by redesigning.
- Every task names rule IDs. Write the tests for those rules first, named by rule ID (e.g. `test_STK_3_receipt_into_negative_stock`). See `docs/traceability.md`.
- Stack is fixed: Laravel 13, PHP 8.5, PostgreSQL 18.7, Redis + Horizon, Filament, React + TypeScript in Tauri 2, SQLite on the device.
- Tests run against real PostgreSQL as the non-owner app role, with row-level security on.
- Money and quantities are integers (paisa, base units). Posted documents are never edited.
- Document hashes are SHA-256 of the exact bytes first sent (TXN-2). Do not invent a canonical serialisation.
- Do not add dependencies, tables, endpoints or columns outside the task without asking.
- Keep business logic in plain PHP services under `server/app/Modules/*`, not in controllers or Filament resources.

## Layout
- `server/`: Laravel API, stage-2 posting, Filament back office
- `pos/`: Tauri 2 shell with the React + TypeScript POS
- `docs/`: frozen design (read only unless asked)

## Commands
- Server tests: `<fill in>`
- POS tests: `<fill in>`
- Lint: `<fill in>`
- Migrate: `<fill in>`

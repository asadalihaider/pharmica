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

## Slice workflow

Slices and their rules in scope are listed in `docs/slices.md`.

1. Plan the slice and list the tests per rule ID. Stop for my approval.
2. Write the tests, see them fail, then implement until they pass.
3. Run the full test suite and lint. If a command under "Commands" is still `<fill in>` and this slice creates it, fill it in.
4. Run the `reviewer` subagent on the diff, passing it the slice number and the approved test list. Fix blocking findings and run it again, up to 3 rounds. If it still finds blocking issues, stop and show me.
5. Show me the reviewer's final report and the diff summary. Stop for my approval before committing.
6. Never resolve an ambiguous or wrong-seeming rule yourself: add it to `docs/questions.md` and stop.

## Layout
- `server/`: Laravel API, stage-2 posting, Filament back office
- `pos/`: Tauri 2 shell with the React + TypeScript POS
- `docs/`: frozen design (read only unless asked)

## Commands
- Server tests: `cd server && composer test` (recreates `pharmica_test` as a PostgreSQL superuser, migrates as `pharmica_owner`, runs PHPUnit as `pharmica_app`; superuser from `PGSUPER_URL`, default the local socket)
- POS tests: `<fill in>`
- Lint: `cd server && vendor/bin/pint --test && php artisan rules:check --env=testing && php artisan migrations:checksums --check --env=testing`
- Migrate: `cd server && php artisan migrate --database=pgsql_owner` (new migration: then `php artisan migrations:checksums --write`)
- Local PostgreSQL: there is no compose.yaml. Tests use the Homebrew `postgresql@18` server (18.4; CI pins `postgres:18.7`) on `127.0.0.1:5432`, data in `/opt/homebrew/var/postgresql@18`. Start it with `LC_ALL=en_US.UTF-8 /opt/homebrew/opt/postgresql@18/bin/pg_ctl -D /opt/homebrew/var/postgresql@18 -l /opt/homebrew/var/log/postgresql@18.log start` (without `LC_ALL` it refuses to start).

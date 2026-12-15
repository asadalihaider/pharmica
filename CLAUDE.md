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

## Orchestrated build

**From slice 11 (owner decision Q-157, 2026-12-14): build directly in the main session.** No test-writer, implementer, arbiter or reviewer agents. Still: re-read `docs/build-log.md` first; one branch per slice off up-to-date `main`; contracts before code; tests first, named by rule ID; small commits; ask the owner about open questions in one batch; the owner tests on the dev server before Claude pushes and opens the PR; never merge or push `main`. The steps below describe the earlier orchestrated mode and apply only where they do not conflict with this.

The main session is the orchestrator. It does not write code or tests itself. `docs/build-log.md` is the state file: re-read it after any context reset, before doing anything else.

Each slice gets its own branch off up-to-date `main` (for example `slice-6-khata-tenders-closing`). Run the remaining slices in `docs/slices.md` in the order 4, 6, 7, then 5. For each slice:

0. Create the slice branch from up-to-date `main`. Start only once the previous slice's PR is merged.

1. Write the plan and test list to `docs/build-log.md`.
2. Run the `test-writer` subagent. It commits the tests as "Slice N tests".
3. Run the `implementer` subagent until the slice's tests pass.
4. Run the full suite and lint. If a command under "Commands" is still `<fill in>` and this slice creates it, the implementer fills it in.
5. Run the `reviewer` subagent with the slice number, the approved test list and the slice's base commit. Send blocking findings in code to the implementer and blocking findings in a test to the test writer, then review again, up to 3 rounds.
6. Commit the implementation on the slice branch as small commits, one per function or task (each migration, module, command, screen, fix). Never put the whole slice in one commit.
7. Log the slice result in `docs/build-log.md`, push the slice branch and open a PR. Stop there: I review and merge it. The next slice starts only after the merge.

Slices 4 and 7 build and run their automated tests on this Mac. A real Windows PC is needed only for manual acceptance (silent printing, cash drawer, install and update on Windows 10 or 11). List those checks under the slice in `docs/build-log.md` as "manual acceptance pending" and continue.

Test fixes: when the reviewer finds a blocking problem in a test, or the implementer reports a wrong test and the arbiter confirms it is wrong, send it to the test writer. The test writer fixes it and commits "Slice N tests (fix K)". The implementer's no-change check and the reviewer's tests-frozen check use the latest "Slice N tests" commit, fix commits included. If the arbiter says the test is right, the implementer carries on. If a test is wrong because of a rule, contract or decision, that is an arbiter `ESCALATE`, not a test fix.

Open questions go to the `arbiter` subagent. Record its answers in `docs/questions.md` as "answered by arbiter <date>, pending owner review", and list them in the build log.

Hard stops (stop and tell me):

- an arbiter `ESCALATE`;
- the reviewer still blocking after round 3;
- a dependency outside the fixed stack;
- slice 5, until I provide the accountant's worked examples (ENG-2);
- anything else needing a person (manual acceptance on Windows for slices 4 and 7 is logged, not a stop);
- an open slice PR waiting for my review and merge;
- a push to `main`, or merging a PR, which you never do.

## Layout
- `server/`: Laravel API, stage-2 posting, Filament back office
- `pos/`: Tauri 2 shell with the React + TypeScript POS
- `docs/`: frozen design (read only unless asked)

## Commands
- Server tests: `cd server && composer test` (recreates `pharmica_test` as a PostgreSQL superuser, migrates as `pharmica_owner`, runs PHPUnit as `pharmica_app`; superuser from `PGSUPER_URL`, default the local socket)
- POS tests: `cd pos && npm test && (cd src-tauri && cargo test)` (Node from `pos/.nvmrc`, e.g. `nvm use`)
- Lint: `cd server && vendor/bin/pint --test && php artisan rules:check --env=testing && php artisan migrations:checksums --check --env=testing`; POS: `cd pos && npx tsc --noEmit && (cd src-tauri && cargo fmt --check && cargo clippy --all-targets -- -D warnings)`
- Migrate: `cd server && php artisan migrate --database=pgsql_owner` (new migration: then `php artisan migrations:checksums --write`)
- Local PostgreSQL: there is no compose.yaml. Tests use the Homebrew `postgresql@18` server (18.4; CI pins `postgres:18.7`) on `127.0.0.1:5432`, data in `/opt/homebrew/var/postgresql@18`. Start it with `LC_ALL=en_US.UTF-8 /opt/homebrew/opt/postgresql@18/bin/pg_ctl -D /opt/homebrew/var/postgresql@18 -l /opt/homebrew/var/log/postgresql@18.log start` (without `LC_ALL` it refuses to start).

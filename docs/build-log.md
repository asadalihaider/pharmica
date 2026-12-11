# Build log

State file for the orchestrated build (see "Orchestrated build" in `CLAUDE.md`). Re-read it after any context reset.

Branch: `build/r1`

## Status

| # | Slice | State | Commit |
|---|---|---|---|
| 1 | Contracts | done (before orchestrated mode) | cd029bc |
| 2 | Foundation | done (before orchestrated mode) | 641df5a |
| 3 | Walking skeleton | done (before orchestrated mode) | 6e1d5bd, 9176130 |
| 4 | Shell skeleton | stopped at planning: arbiter ESCALATE on Q-051–Q-054 | |
| 6 | Khata, tenders and cash closing | not started | |
| 7 | Offline hardening | not started; manual acceptance on Windows to follow | |
| 5 | Costing and purchases | hard stop until the accountant's worked examples (ENG-2) are provided | |

Order: 4, 6, 7, then 5.

Current slice: 4

## Arbiter answers pending owner review

None.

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

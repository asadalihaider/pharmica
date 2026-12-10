# Architecture (reference)

### Stack

| Layer | Choice | Notes |
|---|---|---|
| Backend | Laravel 13, PHP 8.5 (current patch, pinned) | Modular monolith in `app/Modules/*`; business logic in plain PHP services; boundaries checked in CI |
| Database | PostgreSQL 18.7 on its own server | 19 is adopted after its first minor release; row-level security; encrypted volume |
| Queues | Redis + Horizon on the app server | Stage-2 posting and notifications run as idempotent jobs |
| POS | React + TypeScript inside Tauri 2 | Needs WebView2, so Windows 10 or later; local SQLite; silent ESC/POS printing; cash drawer; signed updates |
| Back office | Filament | Owners, managers, super admin; works on phones |
| Auth | Laravel Sanctum | Per-device tokens for POS shells; `__Host-` session cookies for the back office |
| Files | S3-compatible object storage | Private buckets for prescription images and backups |
| Errors | Sentry | Allowlisted fields only |

### API

- Versioned REST API (`/api/v1`) with OpenAPI types generated for the POS.
- `POST /sync/documents` accepts batches of signed documents (sales, exchanges, returns, cancellations, pay-outs, customer payments, cash closings, controlled entries) into the inbox.
- `GET /sync/state` returns catalog, prices, stock snapshot and credit limits changed since the device's cursor, plus a "posted through device sequence N" mark for each device; the shell re-applies its own documents above N so stock and credit headroom are never overstated. The cursor is gap-safe (a transaction-snapshot watermark, so rows committed out of order are never skipped) and includes deletions.
- Every response carries the server epoch; after a server restore the epoch changes and devices re-send their documents and re-download full state.
- Back-office commands (purchases, quick-receives, adjustments, approvals, catalog, users) go through the same server command handlers; Filament never edits posted records directly.

### Printing and scanning

- The shell prints receipts silently in ESC/POS (Urdu rendered as an image) and opens the cash drawer.
- Certified bundle: Windows 10 or later PC, 80mm thermal printer, DataMatrix-capable scanner, UPS for PC and router.
- The scanner parser handles GS1 DataMatrix and 1D codes, keeps the raw scan, and copes with missing separators.

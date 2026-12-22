# Document envelope (contract)

Status: frozen 2026-12-11 (slice 1); amended 2026-12-11 by Q-041, Q-043, Q-044, Q-063 and Q-064, and 2026-12-14 by Q-158. Changes need a questions.md entry. Rules in scope: TXN-1–TXN-5, SYN-3.

Every document a device sends (`sale`; from slice 6 also `payout` and `shift_close`, Q-063, Q-064; from slice 11 also `khata_payment`, Q-158) is a signed envelope. This file defines what is signed, what is hashed, the envelope fields, and what the server does with them at stage 1.

## 1. Bytes, signature and hash

| Item | Definition | Rule |
|---|---|---|
| Document bytes | The UTF-8 JSON object described in section 2, exactly as the device serialised it. The server never re-serialises, normalises or reorders them. | TXN-1, TXN-2 |
| Signature | Ed25519 detached signature over exactly the document bytes. 64 bytes, base64url (no padding) in JSON. | SYN-7 (Q-001, Q-002) |
| Device public key | Ed25519, 32 raw bytes, base64url (no padding) in JSON. Registered through `POST /devices/register` (sync-api.yaml). | SYN-7 (Q-001) |
| Hash | SHA-256 of exactly the document bytes first sent. The signature is not hashed. There is no canonical serialisation. | TXN-2 (Q-002) |

The device keeps the exact bytes it first sent and re-sends the same bytes on every retry and after a server epoch change (SYN-5), so the hash stays the same.

## 2. Envelope fields (inside the signed document bytes)

| Field | Type | Required | Meaning | Rule |
|---|---|---|---|---|
| `doc_id` | string, UUIDv7 | yes | Created on the device; unique per tenant and device | TXN-2 |
| `doc_type` | string, enum `sale`, `payout`, `shift_close`, `khata_payment`, `return`, `sale_void`, `sale_cancel` | yes | Document type. Later slices add their own types | TXN-1 (Q-017, Q-063, Q-064, Q-158, Q-162) |
| `schema_version` | integer ≥ 1 | yes | Version of this `doc_type`'s body schema the document was created in; starts at 1 per type | TXN-4 (Q-005) |
| `install_epoch` | integer ≥ 1 | yes | Epoch issued by the server at registration (every install or restore) | SYN-3 |
| `device_sequence` | integer ≥ 1 | yes | Restarts at 1 for each install epoch; increases by 1 per document | TXN-1, SYN-3, SYN-8 (Q-004) |
| `receipt_number` | string | yes | Printed number `branch-device-epoch-sequence`, as in SYN-3's example `B2-W3-E2-000453`; built from the branch code, device code, install epoch and device sequence | SYN-3 |
| `captured_offline` | boolean | yes | Set by the device: true if the document was captured while the device was offline | STK-5, SAF-1 (Q-009) |
| `occurred_at` | string, RFC 3339 date-time with offset, year 2000 to 2100 (pattern) | yes | When the document happened, by the device clock | ACC-5, TXN-1 (Q-043) |
| `business_date` | string, `YYYY-MM-DD`, year 2000 to 2100 (pattern) | yes | Business date of the shift the document belongs to | ACC-5, SYN-8, TXN-1 (Q-043) |
| `shift_id` | string, UUID | yes | Shift the document belongs to, created on the device | SYN-6, SYN-8 |
| `body` | object | yes | Type-specific payload at the given `schema_version`: `sale.schema.json` (version 1), `sale.v2.schema.json` (version 2, Q-198) or `sale.v3.schema.json` (version 3, Q-252), `payout.schema.json`, `shift_close.schema.json` (version 1), `shift_close.v2.schema.json` (version 2, Q-081) or `shift_close.v3.schema.json` (version 3, Q-158), `khata_payment.schema.json` (Q-158) | TXN-4 |

Not in the envelope:

- `tenant_id`, `legal_entity_id`, `branch_id`, `device_id`: the server takes them from the authenticated device token, never from request data (TEN-3).
- `posted_at`: set by the server at stage 2 (ACC-5).
- Cost: the device sends no cost; it becomes a COGS posting fact at posting (Q-006).

## 3. Clear-text copy in transport

Each transport item in `POST /sync/documents` repeats these fields in clear text next to the base64url document bytes, so stage 1 can key the inbox row even when the bytes cannot be decoded (TXN-1, Q-003):

`doc_id`, `doc_type`, `schema_version`, `install_epoch`, `device_sequence`

If any of them differs from the decoded document, the document goes to review with reason `ENVELOPE_MISMATCH` (flags.md).

## 4. Stage 1 (ingest)

| Step | Behaviour | Rule |
|---|---|---|
| Authenticate | Per-device bearer token identifies device, tenant, legal entity and branch | TEN-3 |
| Validate | Each transport item is validated on its own against DocumentItem (sync-api.yaml). An item that does not match, including a missing or empty signature, bytes or signature that are not valid base64url, or a `schema_version` or `install_epoch` above 2147483647, is rejected (`rejected_malformed`) and the rest of the batch is processed. Only an invalid batch shape fails the request (400) | TXN-1 (Q-041, Q-044) |
| Verify | Ed25519 signature over the document bytes against the device's registered public key. A signature that does not verify is rejected (`rejected_signature`). `rejected_malformed` and `rejected_signature` are the only rejections | TXN-1 |
| Store | Insert the raw bytes, signature, SHA-256 hash and clear-text fields into `inbox` with `INSERT … ON CONFLICT DO NOTHING` on (tenant_id, device_id, doc_id) | TXN-1, TXN-2 |
| Duplicate | Same `doc_id` and same hash: return the original acknowledgement (`duplicate`) | TXN-2 (Q-010) |
| Conflict | Same `doc_id`, different hash: write a `sync_conflicts` row for review and return `conflict`; the original inbox row is unchanged | TXN-2 (Q-012) |
| Acknowledge | Return the acknowledgement (section 5). On the device, this acknowledgement is what "backed up" means | TXN-1 |

Undecodable bytes are still stored and acknowledged; stage 2 sends them to review (`UNDECODABLE`).

## 5. Acknowledgement

| Field | Type | Rule |
|---|---|---|
| `doc_id` | string, UUIDv7 | TXN-2 |
| `sha256` | string, lowercase hex, 64 chars | TXN-2 |
| `inbox_id` | integer | TXN-1 |
| `received_at` | string, RFC 3339 date-time | TXN-1 |
| `server_epoch` | integer | SYN-5 |

The acknowledgement is not signed; TLS protects it (Q-010). A duplicate returns this same acknowledgement.

## 6. Stage 2 (posting) rules that depend on the envelope

| Behaviour | Rule |
|---|---|
| Each device's documents post one at a time in order of (device_id, install_epoch, device_sequence), each in its own transaction | TXN-1, TXN-5 (Q-004) |
| A gap in a device's sequence is flagged (`SEQUENCE_GAP`) after a timeout and never waited on | TXN-1 |
| Any decodable signed sale posts, possibly with flags; unknown references map to the suspense product or the tenant's suspense customer. Valid JSON that fails the body schema for its `doc_type` (`sale.schema.json`, `payout.schema.json`, `shift_close.schema.json` and its later versions, `khata_payment.schema.json`, `return.schema.json`, `sale_void.schema.json`, `sale_cancel.schema.json`) goes to review as `UNDECODABLE` | TXN-1 |
| Posting a device document creates its `documents` row (source `device`, with `inbox_id`); stock movements, flags and posting facts reference that row | TXN-5 (Q-025) |
| Documents that depend on one under review are held (`HELD_DEPENDENT`), not failed | TXN-1 |
| A `return`, `sale_void` or `sale_cancel` depends on its original sale (`original.sale_doc_id`). While that sale is not posted (not yet arrived, or under review) the document is held (status `held`; flag `HELD_DEPENDENT` when the sale is under review), the device's later documents keep posting, and it posts as soon as the sale posts (Q-034, Q-162) | TXN-1, RET-1 |
| Old schema versions are decoded forever | TXN-4 |
| Posted documents are never edited; corrections are new documents | TXN-3 |
| Posting status lives in `document_postings`; the inbox stays insert-only | TXN-1 (Q-011) |

## 7. Example

Document bytes (shown pretty-printed for reading; the real bytes are whatever the device serialised):

```json
{
  "doc_id": "0193b2a4-6c1e-7d2a-9f10-3b4c5d6e7f80",
  "doc_type": "sale",
  "schema_version": 1,
  "install_epoch": 2,
  "device_sequence": 453,
  "receipt_number": "B2-W3-E2-000453",
  "captured_offline": true,
  "occurred_at": "2026-12-10T14:32:05+05:00",
  "business_date": "2026-12-10",
  "shift_id": "0193b1f0-0000-7000-8000-000000000001",
  "body": { "...": "see sale.schema.json" }
}
```

Transport item:

```json
{
  "doc_id": "0193b2a4-6c1e-7d2a-9f10-3b4c5d6e7f80",
  "doc_type": "sale",
  "schema_version": 1,
  "install_epoch": 2,
  "device_sequence": 453,
  "bytes": "<base64url of the exact document bytes>",
  "signature": "<base64url Ed25519 signature over those bytes>"
}
```

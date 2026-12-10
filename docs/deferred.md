# Deferred: do not build or prepare for

Nothing on this list may be built, stubbed, scaffolded or "prepared for" in R1, apart from the `legal_entity_id` and `branch_id` columns D8 requires.

## Until ten paying stores
- Branch transfers and multi-branch tenants
- Multi-entity accounting
- Warm standby, replication failover, fencing
- Tamper-proof audit copies (Object Lock)
- Serialized-package tracking
- QP duty tracking, QP passkeys, cross-tenant QP registry
- Prescription refill logic
- Self-signup
- Settlement of card and wallet payments
- Expiry-claim workflow states
- SMS and WhatsApp
- Custom domains

## R3
- Double-entry journal and accounting screens (R1 stores posting facts only)
- FBR / PRAL integration
- HR and payroll
- Customer mobile app

## Not planned
- Synchronous replication of any kind
- Hard-block QP mode
- Browser-based POS (the POS is the Tauri shell)
- SQLite support on the server, dual-database CI
- Canonical JSON serialisation for hashing (TXN-2 hashes the exact bytes first sent)

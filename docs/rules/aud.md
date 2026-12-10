# Audit (AUD)

- **AUD-1 Append-only, hash-chained log:** the application database role cannot change or delete audit rows. Each event records actor, reason, tenant, branch and before/after references, in the same transaction as its command; refusals and conflicts are logged on a separate connection so a rollback cannot erase them. A background job hash-chains each closed time window of audit rows and inbox hashes per tenant (no lock on every write), and the day's digest appears in the owner's daily summary email, so later tampering by anyone, including Netrex, would be visible.

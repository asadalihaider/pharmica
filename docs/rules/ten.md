# Tenancy (TEN)

- **TEN-1 Two walls:** application scopes plus PostgreSQL row-level security with `FORCE`; the application role does not own tables and has no `BYPASSRLS`; migrations run from CI with a separate owner role and short-lived credentials.
- **TEN-2 Context:** every request and job runs in one transaction (enforced by middleware) that sets `SET LOCAL app.tenant_id` and the user's role; policies read these through a sub-select; missing context fails closed.
- **TEN-3 Keys:** tenant-owned tables carry `tenant_id` first in unique constraints and foreign keys, plus `legal_entity_id` and `branch_id`; tenant and branch always come from the authenticated user or device, never request data. **Single exception:** `enrolment_codes.code_hash` has a global unique index across all rows, because the enrolment code is the lookup key used before the tenant is known (Q-026); no other unique key may omit `tenant_id`.
- **TEN-4 Subdomains:** each tenant gets `{slug}.<product domain>` for its back office login; a user is refused on another tenant's subdomain.

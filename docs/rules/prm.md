# Permissions (PRM)

- **PRM-1 Roles:** super admin, support, owner, manager, qualified person (QP), cashier.
- **PRM-2 Approvals:** discounts above limit, overrides, no-invoice returns, voids, adjustments and quarantine release need a manager or owner other than the person who started them. **Sole-operator mode:** a one-person shift lets the owner approve their own action after a passkey or 2FA check; each one appears on an exception report.
- **PRM-3 Dispensed by:** controlled entries and substitute confirmations record the user who dispensed, as a paper register does. R1 has no QP duty state, flag or pending list.
- **PRM-4 Support and super admin:** support access is read-only by default, time-limited, logged and shown to the owner; super admin cannot read business data outside audited support access and cannot delete tenant data.
- **PRM-5 Patient data access:** prescriptions, patient details and register entries are readable only by the store's QP, manager and owner; cashiers can create them but not browse them. This is also enforced by row-level security using the role set in the transaction context (TEN-2).
- **PRM-6 Unpaid stores:** become read-only for new documents online but can always sync pending bills and export data; offline, the device follows its licence lease, which never runs past the paid-through date plus grace (SYN-4).

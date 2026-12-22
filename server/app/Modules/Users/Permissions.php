<?php

namespace App\Modules\Users;

/**
 * The permissions an owner gives other roles, and their defaults (PRM-1, PRM-2; Q-162, Q-186;
 * core-tables.md section 19f `role_permissions`). The owner always has every one; the support role
 * (Netrex staff under a grant, PRM-4) too. Store settings, users and roles, permissions, support
 * access and the audit log are owner-only and not in this list. RolePermissions reads the owner's
 * choices; a role with no stored choice for a permission has the default here.
 */
final class Permissions
{
    public const APPROVE_RETURN_WITHOUT_BILL = 'approve_return_without_bill';

    public const VOID_BILL = 'void_bill';

    /** Approve an online sale line beyond counted stock (STK-5, Q-194). */
    public const OVERRIDE_STOCK = 'override_stock';

    public const RELEASE_QUARANTINE = 'release_quarantine';

    /** Record, pull and withdraw recalls (RX-5, Q-227). */
    public const RECALLS = 'recalls';

    /** Suppliers, invoices, quick-receives, counts, opening stock, stock screen, batch search, products, receipt lots. */
    public const STOCK_AND_PURCHASES = 'stock_and_purchases';

    public const SUPPLIER_RETURNS = 'supplier_returns';

    public const SUPPLIER_PAYMENTS = 'supplier_payments';

    public const CUSTOMERS = 'customers';

    public const PROMO_CODES = 'promo_codes';

    /** The report pages, the reconciliation screen included. */
    public const REPORTS = 'reports';

    public const RUN_RECONCILIATION = 'run_reconciliation';

    public const SET_PINS = 'set_pins';

    /** Devices and their enrolment codes. */
    public const DEVICES = 'devices';

    /** Every permission, in the order the Permissions page lists them, with its label. */
    public const LABELS = [
        self::APPROVE_RETURN_WITHOUT_BILL => 'Approve returns without a bill',
        self::VOID_BILL => 'Void bills',
        self::OVERRIDE_STOCK => 'Sell beyond stock at the counter',
        self::RELEASE_QUARANTINE => 'Release or write off quarantine',
        self::RECALLS => 'Recalls',
        self::STOCK_AND_PURCHASES => 'Stock, receiving and purchases',
        self::SUPPLIER_RETURNS => 'Returns to a distributor',
        self::SUPPLIER_PAYMENTS => 'Payments to distributors',
        self::CUSTOMERS => 'Customers and credit limits',
        self::PROMO_CODES => 'Promo codes',
        self::REPORTS => 'Reports and reconciliation',
        self::RUN_RECONCILIATION => 'Run reconciliation now',
        self::SET_PINS => 'Set and clear PINs',
        self::DEVICES => 'Devices and enrolment codes',
    ];

    /** The roles whose permissions the owner edits. */
    public const EDITABLE_ROLES = ['manager', 'qp', 'cashier'];

    /** @var array<string, list<string>> role => permissions it has by default */
    public const DEFAULTS = [
        'manager' => [
            self::APPROVE_RETURN_WITHOUT_BILL, self::VOID_BILL, self::OVERRIDE_STOCK, self::RELEASE_QUARANTINE, self::RECALLS, self::STOCK_AND_PURCHASES,
            self::SUPPLIER_RETURNS, self::SUPPLIER_PAYMENTS, self::CUSTOMERS, self::PROMO_CODES, self::REPORTS,
            self::SET_PINS, self::DEVICES,
        ],
        'qp' => [],
        'cashier' => [],
    ];

    /** The permission an approval action needs (sync-api.yaml ApprovalRequest). */
    public const FOR_ACTION = [
        'return_without_bill' => self::APPROVE_RETURN_WITHOUT_BILL,
        'void_bill' => self::VOID_BILL,
        'stock_override' => self::OVERRIDE_STOCK,
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::LABELS);
    }
}

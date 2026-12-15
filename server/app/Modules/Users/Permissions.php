<?php

namespace App\Modules\Users;

/**
 * What each role may approve or do (PRM-1, PRM-2; Q-162; core-tables.md section 19b
 * Permissions). Named in code until the permissions slice lets the owner edit roles; owner and
 * manager have every permission here, qp and cashier none.
 */
final class Permissions
{
    public const APPROVE_RETURN_WITHOUT_BILL = 'approve_return_without_bill';

    public const VOID_BILL = 'void_bill';

    public const RELEASE_QUARANTINE = 'release_quarantine';

    /** @var array<string, list<string>> role => permissions */
    private const ROLES = [
        'owner' => [self::APPROVE_RETURN_WITHOUT_BILL, self::VOID_BILL, self::RELEASE_QUARANTINE],
        'manager' => [self::APPROVE_RETURN_WITHOUT_BILL, self::VOID_BILL, self::RELEASE_QUARANTINE],
        'qp' => [],
        'cashier' => [],
    ];

    /** The permission an approval action needs (sync-api.yaml ApprovalRequest). */
    public const FOR_ACTION = [
        'return_without_bill' => self::APPROVE_RETURN_WITHOUT_BILL,
        'void_bill' => self::VOID_BILL,
    ];

    public static function allows(?string $role, string $permission): bool
    {
        return in_array($permission, self::ROLES[$role] ?? [], true);
    }
}

<?php

namespace App\Modules\Prescriptions;

use App\Modules\Tenancy\Models\User;

/**
 * Who may read prescriptions: QP, manager and owner, always (PRM-5, SAF-5, Q-240). Not a permission
 * the owner can change, and never Netrex staff. The database refuses everyone else as well.
 */
final class PrescriptionAccess
{
    private const ROLES = ['qp', 'manager', 'owner'];

    public static function allows(?User $user): bool
    {
        return $user !== null && in_array($user->role, self::ROLES, true);
    }
}

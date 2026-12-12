<?php

namespace App\Modules\Stock;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Receiving, opening stock and counts are done online by an owner or manager (STK-6, STK-7,
 * STK-10, Q-093), inside the tenant transaction of the back-office request, for the user's own
 * tenant. Tenant, legal entity and branch come from the user (TEN-3).
 */
final class ReceivingAccess
{
    public const ROLES = ['owner', 'manager'];

    public function __construct(private readonly TenantTransaction $transaction) {}

    public static function allows(?User $user): bool
    {
        return $user !== null && in_array($user->role, self::ROLES, true);
    }

    /**
     * @return object tenant_id, legal_entity_id, branch_id of the user
     *
     * @throws AuthorizationException
     */
    public function authorize(User $user, string $what = 'receive stock'): object
    {
        if (! self::allows($user)) {
            throw new AuthorizationException("Only an owner or manager can {$what}.");
        }

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Back-office stock documents run inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $user->tenant_id) {
            throw new TenantMismatch;
        }

        return (object) [
            'tenant_id' => (int) $user->tenant_id,
            'legal_entity_id' => (int) $user->legal_entity_id,
            'branch_id' => (int) $user->branch_id,
        ];
    }
}

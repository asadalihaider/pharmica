<?php

namespace App\Modules\Stock;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Permissions;
use App\Modules\Users\RolePermissions;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Back-office stock, purchase, report and reconciliation work is done online by a user whose role
 * has the permission (STK-6, STK-7, STK-10, Q-093; PRM-1, Q-186: by default owners and managers),
 * inside the tenant transaction of the back-office request, for the user's own tenant. Tenant,
 * legal entity and branch come from the user (TEN-3).
 */
final class ReceivingAccess
{
    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly RolePermissions $permissions,
    ) {}

    public static function allows(?User $user, string $permission = Permissions::STOCK_AND_PURCHASES): bool
    {
        return app(RolePermissions::class)->allows($user, $permission);
    }

    /**
     * @return object tenant_id, legal_entity_id, branch_id of the user
     *
     * @throws AuthorizationException
     */
    public function authorize(User $user, string $what = 'receive stock', string $permission = Permissions::STOCK_AND_PURCHASES): object
    {
        if ($this->transaction->current() === null) {
            throw new MissingTenantContext('Back-office stock documents run inside a tenant transaction.');
        }

        $this->permissions->authorize($user, $permission, $what);

        return (object) [
            'tenant_id' => (int) $user->tenant_id,
            'legal_entity_id' => (int) $user->legal_entity_id,
            'branch_id' => (int) $user->branch_id,
        ];
    }
}

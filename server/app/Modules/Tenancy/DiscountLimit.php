<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The store's bill discount limit (PRM-2, Q-127; core-tables.md tenants.max_discount_percent), a
 * whole percent from 0 to 100, set by the owner on the store screen inside the back-office
 * request's tenant transaction. Devices get it in every /sync/state response (Q-132).
 */
final class DiscountLimit
{
    public function __construct(private readonly TenantTransaction $transaction) {}

    public function current(User $by): int
    {
        $this->authorize($by);

        return (int) DB::selectOne('select max_discount_percent from tenants where id = ?', [(int) $by->tenant_id])->max_discount_percent;
    }

    /**
     * @throws AuthorizationException the user is not the owner
     * @throws InvalidArgumentException not a whole percent from 0 to 100
     */
    public function set(int $percent, User $by): void
    {
        $this->authorize($by);

        if ($percent < 0 || $percent > 100) {
            throw new InvalidArgumentException("The discount limit [{$percent}] is not between 0 and 100.");
        }

        $after = $percent;
        $before = (int) DB::selectOne('select max_discount_percent from tenants where id = ?', [(int) $by->tenant_id])->max_discount_percent;
        DB::update('update tenants set max_discount_percent = ? where id = ?', [$after, (int) $by->tenant_id]);
        app(SettingChanges::class)->changed('discount_limit', 'max_discount_percent', $before, $after, by: $by);
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'discount_limit');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

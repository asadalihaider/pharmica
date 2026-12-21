<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Whether a counter that is online may sell a counted product beyond its stock without a manager
 * override (STK-5, Q-194; core-tables.md tenants.sell_through). Off by default; switched by the
 * owner on the store screen. Such lines post flagged SELL_THROUGH; offline sales are flagged
 * NEGATIVE_STOCK whatever the switch, since the counter cannot know it was on.
 */
final class SellThrough
{
    public function __construct(private readonly TenantTransaction $transaction) {}

    public function current(User $by): bool
    {
        $this->authorize($by);

        return (bool) DB::selectOne('select sell_through from tenants where id = ?', [(int) $by->tenant_id])->sell_through;
    }

    public function set(bool $on, User $by): void
    {
        $this->authorize($by);

        $after = $on;
        $before = (bool) DB::selectOne('select sell_through from tenants where id = ?', [(int) $by->tenant_id])->sell_through;
        DB::update('update tenants set sell_through = ? where id = ?', [$after, (int) $by->tenant_id]);
        app(SettingChanges::class)->changed('sell_through', 'sell_through', $before, $after, by: $by);
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'sell_through');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Whether the store records batch, expiry and printed MRP at receiving (STK-2, Q-175, Q-176;
 * core-tables.md tenants.batches_at_receiving), switched by the owner on the store screen. Counters
 * without the price fix get no batches whatever the switch (StateFeed), so it has no precondition.
 */
final class BatchesAtReceiving
{
    public function __construct(private readonly TenantTransaction $transaction) {}

    public function current(User $by): bool
    {
        $this->authorize($by);

        return (bool) DB::selectOne('select batches_at_receiving from tenants where id = ?', [(int) $by->tenant_id])->batches_at_receiving;
    }

    public function set(bool $on, User $by): void
    {
        $this->authorize($by);

        $after = $on;
        $before = (bool) DB::selectOne('select batches_at_receiving from tenants where id = ?', [(int) $by->tenant_id])->batches_at_receiving;
        DB::update('update tenants set batches_at_receiving = ? where id = ?', [$after, (int) $by->tenant_id]);
        app(SettingChanges::class)->changed('batches_at_receiving', 'batches_at_receiving', $before, $after, by: $by);
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'batches_at_receiving');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

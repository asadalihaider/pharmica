<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The store's expiry margin in days (SAF-1, Q-190, Q-200; core-tables.md
 * tenants.expiry_margin_days): counters ask for a batch scan or pick for a product with a batch,
 * not confirmed gone, that expires within it, and the Stock screen marks such products as
 * expiring. Default 90; set by the owner on the store screen, 0 to 365.
 */
final class ExpiryMargin
{
    public function __construct(private readonly TenantTransaction $transaction) {}

    public const MAX_DAYS = 365;

    public function current(User $by): int
    {
        $this->authorize($by);

        return (int) DB::selectOne('select expiry_margin_days from tenants where id = ?', [(int) $by->tenant_id])->expiry_margin_days;
    }

    public function set(int $days, User $by): void
    {
        $this->authorize($by);
        if ($days < 0 || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException('The expiry margin is 0 to '.self::MAX_DAYS.' days.');
        }

        $after = $days;
        $before = (int) DB::selectOne('select expiry_margin_days from tenants where id = ?', [(int) $by->tenant_id])->expiry_margin_days;
        DB::update('update tenants set expiry_margin_days = ? where id = ?', [$after, (int) $by->tenant_id]);
        app(SettingChanges::class)->changed('expiry_margin_days', 'expiry_margin_days', $before, $after, by: $by);
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'expiry_margin_days');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

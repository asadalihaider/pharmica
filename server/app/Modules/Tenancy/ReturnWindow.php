<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * How many days after a sale a counter accepts a return against it (RET-1, Q-163; core-tables.md
 * tenants.return_window_days), 1 to 90, default 90, set by the owner on the store screen inside
 * the back-office request's tenant transaction. Devices get it in every /sync/state response.
 */
final class ReturnWindow
{
    public const MAX_DAYS = 90;

    public function __construct(private readonly TenantTransaction $transaction) {}

    public function current(User $by): int
    {
        $this->authorize($by);

        return (int) DB::selectOne('select return_window_days from tenants where id = ?', [(int) $by->tenant_id])->return_window_days;
    }

    /**
     * @throws AuthorizationException the user is not the owner
     * @throws InvalidArgumentException a window outside 1 to MAX_DAYS
     */
    public function set(int $days, User $by): void
    {
        $this->authorize($by);

        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException("The return window [{$days}] is not between 1 and ".self::MAX_DAYS.' days.');
        }

        $after = $days;
        $before = (int) DB::selectOne('select return_window_days from tenants where id = ?', [(int) $by->tenant_id])->return_window_days;
        DB::update('update tenants set return_window_days = ? where id = ?', [$after, (int) $by->tenant_id]);
        app(SettingChanges::class)->changed('return_window', 'return_window_days', $before, $after, by: $by);
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'return_window');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

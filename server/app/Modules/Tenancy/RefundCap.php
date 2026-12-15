<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The most a counter may refund in cash per shift while offline (RET-1, Q-162; core-tables.md
 * tenants.offline_refund_cap_paisa), default Rs 5,000, set by the owner on the store screen in
 * whole rupees inside the back-office request's tenant transaction. Devices get it in every
 * /sync/state response.
 */
final class RefundCap
{
    public const MAX_RUPEES = 10_000_000;

    public function __construct(private readonly TenantTransaction $transaction) {}

    /** The cap in whole rupees. */
    public function current(User $by): int
    {
        $this->authorize($by);

        return intdiv((int) DB::selectOne('select offline_refund_cap_paisa from tenants where id = ?', [(int) $by->tenant_id])->offline_refund_cap_paisa, 100);
    }

    /**
     * @throws AuthorizationException the user is not the owner
     * @throws InvalidArgumentException a negative amount or one above MAX_RUPEES
     */
    public function set(int $rupees, User $by): void
    {
        $this->authorize($by);

        if ($rupees < 0 || $rupees > self::MAX_RUPEES) {
            throw new InvalidArgumentException("The offline refund cap [{$rupees}] is not between 0 and ".self::MAX_RUPEES.'.');
        }

        $after = $rupees * 100;
        $before = (int) DB::selectOne('select offline_refund_cap_paisa from tenants where id = ?', [(int) $by->tenant_id])->offline_refund_cap_paisa;
        DB::update('update tenants set offline_refund_cap_paisa = ? where id = ?', [$after, (int) $by->tenant_id]);
        app(SettingChanges::class)->changed('refund_cap', 'offline_refund_cap_paisa', $before, $after, by: $by);
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'refund_cap');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

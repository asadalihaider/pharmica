<?php

namespace App\Modules\Tenancy;

use App\Modules\Sync\LeaseIssuer;
use App\Modules\Tenancy\Exceptions\StoreUnpaid;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Whether a store is unpaid (PRM-6; core-tables.md tenants; Q-218, Q-219, Q-221): from the end of
 * paid_through_date + LICENCE_GRACE_DAYS in Asia/Karachi, the instant its leases end
 * (LeaseIssuer). With no paid_through_date a store is never unpaid (Q-083). Reads the tenant of the
 * current tenant transaction unless a tenant ID is given; must run inside a tenant transaction.
 */
final class StoreBilling
{
    private const ZONE = 'Asia/Karachi';

    public function unpaid(?int $tenantId = null): bool
    {
        $end = $this->readOnlyFrom($this->paidThrough($tenantId));

        return $end !== null && ! CarbonImmutable::now()->lessThan($end);
    }

    /** @throws StoreUnpaid */
    public function refuseIfUnpaid(?int $tenantId = null): void
    {
        if ($this->unpaid($tenantId)) {
            throw new StoreUnpaid;
        }
    }

    /**
     * The back-office banner (Q-221): 'unpaid' once unpaid; 'due' from the day after the paid-through
     * date, with the first read-only day; otherwise null.
     *
     * @return array{state: 'due'|'unpaid', read_only_on: string}|null read_only_on as Y-m-d (Asia/Karachi)
     */
    public function notice(?int $tenantId = null): ?array
    {
        $paidThrough = $this->paidThrough($tenantId);
        $end = $this->readOnlyFrom($paidThrough);
        if ($end === null) {
            return null;
        }
        $now = CarbonImmutable::now();
        $readOnlyOn = $end->setTimezone(self::ZONE)->toDateString();

        if (! $now->lessThan($end)) {
            return ['state' => 'unpaid', 'read_only_on' => $readOnlyOn];
        }
        if ($now->setTimezone(self::ZONE)->toDateString() > $paidThrough) {
            return ['state' => 'due', 'read_only_on' => $readOnlyOn];
        }

        return null;
    }

    /** The instant the store becomes unpaid, or null with no paid-through date. */
    private function readOnlyFrom(?string $paidThrough): ?CarbonImmutable
    {
        if ($paidThrough === null) {
            return null;
        }

        return LeaseIssuer::graceEnds($paidThrough);
    }

    private function paidThrough(?int $tenantId): ?string
    {
        return DB::selectOne(
            "select to_char(paid_through_date, 'YYYY-MM-DD') as d from tenants
              where id = coalesce(?::bigint, nullif(current_setting('app.tenant_id', true), '')::bigint)",
            [$tenantId],
        )?->d;
    }
}

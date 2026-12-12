<?php

namespace App\Modules\Stock;

use Illuminate\Support\Facades\DB;

/**
 * Read-only facts for the back-office opening stock and stock count screens, for the tenant in
 * context and the user's branch (STK-7, STK-10, Q-106, Q-107). Row-level security limits every
 * tenant table to the tenant.
 */
final class CountScreen
{
    /** The server time now, as ISO 8601 in UTC with microseconds: when a count screen was opened. */
    public function now(): string
    {
        return DB::selectOne("select to_char(clock_timestamp() at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') as t")->t;
    }

    /** Products activated in the branch and not yet counted (STK-7, Q-107). */
    public function uncountedProducts(int $branchId): int
    {
        return (int) DB::selectOne(
            'select count(*) as n from tenant_products t
             where t.branch_id = ? and t.activated_at is not null
               and not exists (select 1 from product_costs c
                               where c.tenant_id = t.tenant_id and c.branch_id = t.branch_id
                                 and c.product_id = t.product_id and c.counted)',
            [$branchId],
        )->n;
    }

    /**
     * Codes of the branch's devices whose last sync (push or /sync/state, Q-106) is before the count
     * started, or that have never synced: their bills made before the count may still arrive and
     * adjust it (STK-10).
     *
     * @return list<string>
     */
    public function devicesNotSyncedSince(int $branchId, string $startedAt): array
    {
        return array_map(fn ($d) => (string) $d->code, DB::select(
            'select code from devices
             where branch_id = ? and (last_synced_at is null or last_synced_at < ?::timestamptz)
             order by code',
            [$branchId, $startedAt],
        ));
    }
}

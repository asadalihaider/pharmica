<?php

namespace App\Modules\Sync;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The store's counters whose licence lease ends soon (SYN-4, REC-5; Q-191 item 2, Q-206). The
 * server keeps no lease: each sync issues one ending at the earlier of the sync + 14 days and the
 * paid-through date plus grace (LeaseIssuer), so a counter's current lease ends at that instant
 * computed from devices.last_synced_at. Counters whose current token is revoked are left out.
 * Must run inside the store's tenant transaction.
 */
final class LeaseWarnings
{
    /**
     * Enrolled counters, with the instant their lease ends (null until they first sync); only those
     * of $branchIds when given.
     *
     * @param  list<int>|null  $branchIds
     * @return list<array{device_id: int, code: string, last_synced_at: ?CarbonImmutable, registered_at: CarbonImmutable, lease_ends_at: ?CarbonImmutable}>
     */
    public function counters(?array $branchIds = null): array
    {
        $paidThrough = $this->paidThrough();

        $rows = DB::select(
            'select d.id, d.branch_id, d.code, d.last_synced_at, e.registered_at
               from devices d
               join device_epochs e on e.tenant_id = d.tenant_id and e.device_id = d.id and e.install_epoch = d.current_install_epoch
              where exists (select 1 from device_tokens t
                             where t.tenant_id = d.tenant_id and t.device_id = d.id
                               and t.install_epoch = d.current_install_epoch and t.revoked_at is null)
              order by d.code',
        );

        if ($branchIds !== null) {
            $rows = array_filter($rows, fn (object $row) => in_array((int) $row->branch_id, $branchIds, true));
        }

        return array_values(array_map(function (object $row) use ($paidThrough) {
            $synced = $row->last_synced_at === null ? null : CarbonImmutable::parse($row->last_synced_at);

            return [
                'device_id' => (int) $row->id,
                'code' => $row->code,
                'last_synced_at' => $synced,
                'registered_at' => CarbonImmutable::parse($row->registered_at),
                'lease_ends_at' => $synced === null ? null : LeaseIssuer::expiresAt($synced, $paidThrough),
            ];
        }, $rows));
    }

    /**
     * Counters whose lease ends after now and within the warning days (default 3); only those of
     * $branchIds when given.
     *
     * @param  list<int>|null  $branchIds
     * @return list<array{device_id: int, code: string, lease_ends_at: CarbonImmutable}>
     */
    public function endingSoon(?array $branchIds = null): array
    {
        $now = CarbonImmutable::now();
        $limit = $now->addDays((int) config('monitoring.lease_warning_days'));

        return array_values(array_map(
            fn (array $c) => ['device_id' => $c['device_id'], 'code' => $c['code'], 'lease_ends_at' => $c['lease_ends_at']],
            array_filter($this->counters($branchIds), fn (array $c) => $c['lease_ends_at'] !== null
                && $c['lease_ends_at']->greaterThan($now) && $c['lease_ends_at']->lessThanOrEqualTo($limit)),
        ));
    }

    /**
     * How many of these counters have not synced (or, never synced, were enrolled) within
     * `monitoring.unsynced_max_hours`; none once the store has lapsed, as in monitoring (REC-5).
     *
     * @param  list<array{last_synced_at: ?CarbonImmutable, registered_at: CarbonImmutable}>  $counters  from counters()
     */
    public function notSyncing(array $counters): int
    {
        if ($this->storeLapsed()) {
            return 0;
        }
        $limit = CarbonImmutable::now()->subHours((int) config('monitoring.unsynced_max_hours'));

        return count(array_filter($counters, fn (array $c) => ($c['last_synced_at'] ?? $c['registered_at'])->lessThan($limit)));
    }

    /** Whether the store is past its paid-through date and grace, so no lease would be issued now. */
    public function storeLapsed(): bool
    {
        $now = CarbonImmutable::now();

        return LeaseIssuer::expiresAt($now, $this->paidThrough())->lessThanOrEqualTo($now);
    }

    private function paidThrough(): ?string
    {
        return DB::selectOne(
            "select to_char(paid_through_date, 'YYYY-MM-DD') as d from tenants
              where id = (select nullif(current_setting('app.tenant_id', true), '')::bigint)",
        )?->d;
    }
}

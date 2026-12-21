<?php

namespace App\Modules\Monitoring\Checks;

use App\Modules\Sync\LeaseWarnings;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantDirectory;
use App\Modules\Tenancy\TenantTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The store-level checks, each store in its own tenant transaction (REC-5; Q-191, Q-207):
 * inbox backlog (a document pending over 10 minutes), review-queue growth (10 or more documents
 * received in the last 24 hours now in review), counters unsynced for over 24 hours, a
 * product-quantity or khata difference in the latest nightly reconciliation of a branch, and
 * counters whose lease ends within 3 days. Counters of a store past its paid-through date and
 * grace are left out: billing, not monitoring, follows those up.
 */
final class Stores implements Check
{
    /** Reconciliation checks over hard rules; batch estimates and values are left out (Q-191 item 1). */
    private const RECONCILED = ['stock_quantity', 'khata'];

    public function __construct(
        private readonly TenantDirectory $tenants,
        private readonly TenantTransaction $transaction,
        private readonly LeaseWarnings $leases,
    ) {}

    public function failures(): array
    {
        $failures = [];

        foreach ($this->tenants->ids() as $tenantId) {
            $failures += $this->transaction->run(
                new TenantContext(tenantId: $tenantId, role: ''),
                fn () => $this->store($tenantId),
            );
        }

        return $failures;
    }

    /** @return array<string, string> */
    private function store(int $tenantId): array
    {
        $now = CarbonImmutable::now();
        $name = DB::selectOne('select name from tenants where id = ?', [$tenantId])?->name ?? "Store {$tenantId}";
        $failures = [];

        $minutes = (int) config('monitoring.inbox_pending_max_minutes');
        $pending = (int) DB::selectOne(
            "select count(*) as n from document_postings p join inbox i on i.tenant_id = p.tenant_id and i.id = p.inbox_id
              where p.status = 'pending' and i.received_at < ?",
            [$now->subMinutes($minutes)->toIso8601String()],
        )->n;

        if ($pending > 0) {
            $failures["inbox_backlog:{$tenantId}"] = "{$name}: {$pending} document(s) pending for more than {$minutes} minutes";
        }

        $reviewAt = (int) config('monitoring.review_alert_count');
        $review = (int) DB::selectOne(
            "select count(*) as n from document_postings p join inbox i on i.tenant_id = p.tenant_id and i.id = p.inbox_id
              where p.status = 'review' and i.received_at >= ?",
            [$now->subDay()->toIso8601String()],
        )->n;

        if ($review >= $reviewAt) {
            $failures["review_growth:{$tenantId}"] = "{$name}: {$review} document(s) received in the last 24 hours are in the review queue";
        }

        $differences = DB::select(
            "select r.branch_id, d.check_name, count(*) as n
               from reconciliation_differences d
               join reconciliation_runs r on r.tenant_id = d.tenant_id and r.id = d.run_id
              where r.id in (select distinct on (branch_id) id from reconciliation_runs
                              where trigger = 'nightly' order by branch_id, started_at desc, id desc)
                and d.check_name in ('".implode("', '", self::RECONCILED)."')
              group by r.branch_id, d.check_name order by r.branch_id, d.check_name",
        );

        if ($differences !== []) {
            $failures["reconciliation:{$tenantId}"] = "{$name}: the latest nightly reconciliation found "
                .implode(', ', array_map(fn ($d) => "{$d->n} {$d->check_name} difference(s) in branch {$d->branch_id}", $differences));
        }

        if ($this->leases->storeLapsed()) {
            return $failures;
        }

        $hours = (int) config('monitoring.unsynced_max_hours');

        foreach ($this->leases->counters() as $counter) {
            $since = $counter['last_synced_at'] ?? $counter['registered_at'];

            if ($since->lessThan($now->subHours($hours))) {
                $failures["unsynced:{$tenantId}:{$counter['device_id']}"] = "{$name}: counter {$counter['code']} has not synced since {$since->toDateTimeString()} UTC";
            }
        }

        foreach ($this->leases->endingSoon() as $counter) {
            $failures["lease:{$tenantId}:{$counter['device_id']}"] = "{$name}: counter {$counter['code']}'s licence lease ends at "
                .$counter['lease_ends_at']->setTimezone('Asia/Karachi')->format('Y-m-d H:i').' (Asia/Karachi)';
        }

        return $failures;
    }
}

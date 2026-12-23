<?php

namespace App\Modules\Support;

use App\Modules\Monitoring\Checks\Hosts;
use App\Modules\Monitoring\Checks\LinkQueue;
use App\Modules\Monitoring\Checks\Stores;
use App\Modules\Sync\LeaseWarnings;
use App\Modules\Tenancy\StoreProvisioning;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantDirectory;
use App\Modules\Tenancy\TenantTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The figures on the super admin's dashboard (PRM-4, REC-5, CAT-3; Q-257; core-tables.md section
 * 19f "The Netrex panel"). Account and system facts only: never sales, stock or khata, which
 * Netrex sees only under a store's support grant. Called through NetrexDesk, which checks the
 * staff member.
 */
final class NetrexDashboard
{
    /** Payments listed when the paid-through date is past or at most this many days ahead. */
    public const PAYMENT_DAYS = 14;

    /**
     * Only checks that remember nothing between runs. Queues and WalArchive keep what they last
     * reported: run here, they would hide a failure from monitor:check's next email.
     */
    private const CHECKS = [Stores::class, Hosts::class, LinkQueue::class];

    public function __construct(
        private readonly Container $container,
        private readonly TenantDirectory $tenants,
        private readonly TenantTransaction $transaction,
        private readonly LeaseWarnings $leases,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $stores  NetrexDesk::stores()
     * @return array{stores: array<string, int>, payments: list<array<string, mixed>>, counters: array<string, int>, catalog: array<string, int>, attention: list<string>}
     */
    public function figures(array $stores): array
    {
        return [
            'stores' => $this->stores($stores),
            'payments' => $this->payments($stores),
            'counters' => $this->counters(),
            'catalog' => $this->catalog(),
            'attention' => $this->attention(),
        ];
    }

    /** @return array{total: int, paid: int, due: int, unpaid: int, no_date: int, support_open: int} */
    private function stores(array $stores): array
    {
        $billing = array_count_values(array_column($stores, 'billing'));

        return [
            'total' => count($stores),
            'paid' => $billing['paid'] ?? 0,
            'due' => $billing['due'] ?? 0,
            'unpaid' => $billing['unpaid'] ?? 0,
            'no_date' => count(array_filter($stores, fn (array $s) => $s['paid_through_date'] === null)),
            'support_open' => count(array_filter($stores, fn (array $s) => $s['support_until'] !== null)),
        ];
    }

    /** @return list<array<string, mixed>> soonest first */
    private function payments(array $stores): array
    {
        $until = CarbonImmutable::now('Asia/Karachi')->addDays(self::PAYMENT_DAYS)->toDateString();
        $due = array_filter($stores, fn (array $s) => $s['paid_through_date'] !== null && $s['paid_through_date'] <= $until);
        usort($due, fn (array $a, array $b) => [$a['paid_through_date'], $a['slug']] <=> [$b['paid_through_date'], $b['slug']]);

        return $due;
    }

    /** @return array{enrolled: int, not_syncing: int} counters of unpaid stores are never "not syncing", as in monitoring */
    private function counters(): array
    {
        $limit = CarbonImmutable::now()->subHours((int) config('monitoring.unsynced_max_hours'));
        $enrolled = 0;
        $notSyncing = 0;

        foreach ($this->tenants->ids() as $tenantId) {
            $this->transaction->run(new TenantContext(tenantId: $tenantId, role: ''), function () use ($limit, &$enrolled, &$notSyncing): void {
                $counters = $this->leases->counters();
                $enrolled += count($counters);
                if (! $this->leases->storeLapsed()) {
                    $notSyncing += count(array_filter($counters, fn (array $c) => ($c['last_synced_at'] ?? $c['registered_at'])->lessThan($limit)));
                }
            });
        }

        return ['enrolled' => $enrolled, 'not_syncing' => $notSyncing];
    }

    /** @return array{products: int, unlinked: int, queue: int, queue_overdue: int, unclassified: int} */
    private function catalog(): array
    {
        // The linking queue is readable only as the owner role.
        $row = DB::connection(StoreProvisioning::CONNECTION)->selectOne(
            'select (select count(*) from products where not is_suspense) as products,
                    (select count(*) from products where not is_suspense and concept_id is null) as unlinked,
                    (select count(*) from catalog_link_queue where linked_at is null) as queue,
                    (select count(*) from catalog_link_queue where linked_at is null and due_at < now()) as queue_overdue,
                    (select count(*) from concepts k where not exists (
                        select 1 from concept_classifications c
                         where c.concept_id = k.id
                           and c.rule_version_id = (select id from rule_versions where in_force_from <= current_date order by in_force_from desc limit 1)
                    )) as unclassified',
        );

        return array_map('intval', (array) $row);
    }

    /** @return list<string> */
    private function attention(): array
    {
        $messages = [];
        foreach (self::CHECKS as $class) {
            try {
                array_push($messages, ...array_values($this->container->make($class)->failures()));
            } catch (Throwable $e) {
                Log::error('Dashboard check '.class_basename($class).' failed to run', ['exception' => $e]);
                $messages[] = 'The '.class_basename($class).' check could not run. See the application log.';
            }
        }

        return $messages;
    }
}

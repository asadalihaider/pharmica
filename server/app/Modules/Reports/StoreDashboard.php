<?php

namespace App\Modules\Reports;

use App\Modules\Devices\DeviceScreen;
use App\Modules\Prescriptions\PrescriptionAccess;
use App\Modules\Reconciliation\Reconciliation;
use App\Modules\Register\RegisterBook;
use App\Modules\Returns\Models\QuarantineLot;
use App\Modules\Stock\RecalledBatches;
use App\Modules\Stock\StockOverview;
use App\Modules\Stock\UnmatchedQuickReceives;
use App\Modules\Sync\LeaseWarnings;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use App\Modules\Users\RolePermissions;
use Carbon\CarbonImmutable;

/**
 * The figures on the store back office's first page (PRM-1, PRM-5, ACC-1, ACC-2, ACC-5; Q-258 to
 * Q-260; core-tables.md section 19m), inside the request's tenant transaction, for the user's own
 * branch. They come from the services behind the pages they link to, so they agree with them. Each
 * permission is checked before its service is called: the services log a refusal, and opening the
 * first page is no attempt at anything.
 */
final class StoreDashboard
{
    public function __construct(
        private readonly RolePermissions $permissions,
        private readonly Reports $reports,
        private readonly Reconciliation $reconciliation,
        private readonly StockOverview $stock,
        private readonly UnmatchedQuickReceives $quickReceives,
        private readonly RecalledBatches $recalled,
        private readonly LeaseWarnings $leases,
        private readonly DeviceScreen $devices,
        private readonly RegisterBook $register,
    ) {}

    /**
     * A figure the user may not see is null.
     *
     * @return array{
     *     money: ?array{today: array<string, mixed>, yesterday: array<string, mixed>, khata: array{owed_paisa: int, customers: int}, dues: array{owed_paisa: int, distributors: int}},
     *     reconciliation: ?array{ran_at: ?string, differences: int},
     *     stock: ?array{out: int, negative: int, expiring: int, uncounted: int},
     *     deliveries: ?int,
     *     quarantine: ?int,
     *     recalls: ?int,
     *     counters: ?array{enrolled: int, not_syncing: int},
     *     controlled_uncounted: ?list<string>
     * }
     */
    public function figures(User $user): array
    {
        $may = fn (string $permission) => $this->permissions->allows($user, $permission);
        $branchId = (int) $user->branch_id;

        return [
            'money' => $may(Permissions::REPORTS) ? $this->money($user) : null,
            'reconciliation' => $may(Permissions::REPORTS) ? $this->latestReconciliation($user) : null,
            'stock' => $may(Permissions::STOCK_AND_PURCHASES) ? $this->stockStatuses($user) : null,
            'deliveries' => $may(Permissions::STOCK_AND_PURCHASES) ? $this->quickReceives->waiting($branchId) : null,
            'quarantine' => $may(Permissions::RELEASE_QUARANTINE)
                ? QuarantineLot::query()->where('branch_id', $branchId)->where('state', 'quarantine')->count() : null,
            'recalls' => $may(Permissions::RECALLS)
                ? count(array_filter($this->recalled->standing($branchId), fn (object $b) => $b->to_pull)) : null,
            'counters' => $may(Permissions::DEVICES) ? $this->counters($user) : null,
            'controlled_uncounted' => PrescriptionAccess::allows($user) ? $this->register->uncounted($user) : null,
        ];
    }

    private function money(User $user): array
    {
        $today = CarbonImmutable::now('Asia/Karachi');
        $khata = $this->reports->khata($today->toDateString(), $today->toDateString(), $user);
        $dues = array_column($this->reports->dues($user), 'balance_paisa');

        return [
            'today' => $this->day($today->toDateString(), $user),
            'yesterday' => $this->day($today->subDay()->toDateString(), $user),
            'khata' => [
                'owed_paisa' => $khata['totals']['closing_paisa'],
                'customers' => count(array_filter($khata['rows'], fn (array $r) => $r['closing_paisa'] > 0)),
            ],
            'dues' => [
                'owed_paisa' => array_sum($dues),
                'distributors' => count(array_filter($dues, fn (int $balance) => $balance > 0)),
            ],
        ];
    }

    /** @return array{date: string, bills: int, net_takings_paisa: int, returns: int} */
    private function day(string $date, User $user): array
    {
        $day = $this->reports->daily($date, $user);

        return [
            'date' => $date,
            'bills' => $day['sales']['count'],
            'net_takings_paisa' => $day['net_takings_paisa'],
            'returns' => $day['returns']['count'],
        ];
    }

    /** @return array{ran_at: ?string, differences: int} */
    private function latestReconciliation(User $user): array
    {
        $run = $this->reconciliation->latest($user);

        return ['ran_at' => $run['started_at'] ?? null, 'differences' => $run['difference_count'] ?? 0];
    }

    /** @return array{out: int, negative: int, expiring: int, uncounted: int} */
    private function stockStatuses(User $user): array
    {
        $counts = array_count_values(array_filter(array_column($this->stock->rows($user), 'status')));

        return [
            'out' => $counts['out'] ?? 0,
            'negative' => $counts['negative'] ?? 0,
            'expiring' => $counts['expiring'] ?? 0,
            'uncounted' => $counts['uncounted'] ?? 0,
        ];
    }

    /** @return array{enrolled: int, not_syncing: int} the owner every branch, others their own (Q-117) */
    private function counters(User $user): array
    {
        $counters = $this->leases->counters($this->devices->branchScope($user));

        return ['enrolled' => count($counters), 'not_syncing' => $this->leases->notSyncing($counters)];
    }
}

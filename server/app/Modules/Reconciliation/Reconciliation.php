<?php

namespace App\Modules\Reconciliation;

use App\Modules\Audit\Audit;
use App\Modules\Stock\ReceivingAccess;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Nightly reconciliation (ACC-2, D9; Q-037, Q-183; core-tables.md section 19e), for the tenant in
 * context: per branch, stock quantities, stock value, lots, khata, distributors, shift closings and
 * the controlled register, each against its source. One reconciliation_runs row per branch with its differences. It
 * reports only and never corrects.
 */
final class Reconciliation
{
    /** The checks, in the order their differences are stored and shown. */
    public const CHECKS = ['stock_quantity', 'stock_value', 'lots', 'khata', 'distributor', 'shift_closing', 'register'];

    public const LABELS = [
        'stock_quantity' => 'Stock quantities',
        'stock_value' => 'Stock value',
        'lots' => 'Quarantine and distributor lots',
        'khata' => 'Khata',
        'distributor' => 'Distributors',
        'shift_closing' => 'Shift closings',
        'register' => 'Controlled register',
    ];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly LedgerChecks $ledgers,
        private readonly StockValueReplay $stockValue,
        private readonly ReceivingAccess $access,
        private readonly Audit $audit,
    ) {}

    /** A run the owner starts from the back office, now (Q-183). */
    public function runNow(User $by): void
    {
        $this->access->authorize($by, 'run reconciliation', Permissions::RUN_RECONCILIATION);
        $this->run('manual', $by);
        $this->audit->record('reconciliation.run', 'branch', (int) $by->branch_id);
    }

    /**
     * The latest run for the user's branch, with its differences in check order; null before any.
     *
     * @return array{started_at: string, trigger: string, difference_count: int, differences: list<object>}|null each difference with the name of what it is about, where it has one
     */
    public function latest(User $user): ?array
    {
        $tenancy = $this->access->authorize($user, 'see reconciliation', Permissions::REPORTS);
        $db = $this->db->connection();
        $run = $db->selectOne(
            'select id, started_at, trigger, difference_count from reconciliation_runs where tenant_id = ? and branch_id = ? order by id desc limit 1',
            [$tenancy->tenant_id, $tenancy->branch_id],
        );
        if ($run === null) {
            return null;
        }
        $differences = $db->select(
            'select check_name, subject, expected, found from reconciliation_differences where tenant_id = ? and run_id = ?
             order by array_position(?::text[], check_name), id',
            [$tenancy->tenant_id, $run->id, '{'.implode(',', self::CHECKS).'}'],
        );

        foreach ($differences as $d) {
            $d->name = $this->nameOf($db, $d->subject);
        }

        return ['started_at' => (string) $run->started_at, 'trigger' => $run->trigger, 'difference_count' => (int) $run->difference_count, 'differences' => $differences];
    }

    /** The product's, customer's or distributor's name a difference is about; null for a document or shift. */
    private function nameOf(Connection $db, string $subject): ?string
    {
        if (preg_match('/^(product|customer|supplier) (\d+)/', $subject, $m) !== 1) {
            return null;
        }
        [$table, $column] = ['product' => ['products', 'brand_name'], 'customer' => ['customers', 'name'], 'supplier' => ['suppliers', 'name']][$m[1]];

        return $db->selectOne("select {$column} as name from {$table} where id = ?", [(int) $m[2]])?->name;
    }

    /**
     * @param  'nightly'|'manual'  $trigger
     * @return list<array{run_id: int, branch_id: int, differences: list<array{check: string, subject: string, expected: string, found: string}>}>
     */
    public function run(string $trigger, ?User $by = null): array
    {
        $db = $this->db->connection();
        $runs = [];

        foreach ($db->select('select tenant_id, legal_entity_id, id from branches order by id') as $branch) {
            $started = $db->selectOne('select clock_timestamp() as t')->t;
            $differences = [];
            foreach (self::CHECKS as $check) {
                $found = match ($check) {
                    'stock_quantity' => $this->ledgers->stockQuantity($db, $branch),
                    'stock_value' => $this->stockValue->differences($db, $branch),
                    'lots' => $this->ledgers->lots($db, $branch),
                    'khata' => $this->ledgers->khata($db, $branch),
                    'distributor' => $this->ledgers->distributor($db, $branch),
                    'shift_closing' => $this->ledgers->shiftClosing($db, $branch),
                    'register' => $this->ledgers->register($db, $branch),
                };
                foreach ($found as $difference) {
                    $differences[] = ['check' => $check] + $difference;
                }
            }

            $runId = (int) $db->selectOne(
                'insert into reconciliation_runs (tenant_id, legal_entity_id, branch_id, started_at, finished_at, trigger, started_by_user_id, difference_count)
                 values (?, ?, ?, ?, clock_timestamp(), ?, ?, ?) returning id',
                [$branch->tenant_id, $branch->legal_entity_id, $branch->id, $started, $trigger, $by?->id, count($differences)],
            )->id;
            foreach ($differences as $d) {
                $db->insert(
                    'insert into reconciliation_differences (tenant_id, legal_entity_id, branch_id, run_id, check_name, subject, expected, found, details)
                     values (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb)',
                    [$branch->tenant_id, $branch->legal_entity_id, $branch->id, $runId, $d['check'], $d['subject'], $d['expected'], $d['found'], json_encode((object) $d['details'])],
                );
            }

            $runs[] = [
                'run_id' => $runId,
                'branch_id' => (int) $branch->id,
                'differences' => array_map(fn ($d) => ['check' => $d['check'], 'subject' => $d['subject'], 'expected' => $d['expected'], 'found' => $d['found']], $differences),
            ];
        }

        return $runs;
    }
}

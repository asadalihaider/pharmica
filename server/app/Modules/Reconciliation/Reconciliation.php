<?php

namespace App\Modules\Reconciliation;

use App\Modules\Tenancy\Models\User;
use Illuminate\Database\DatabaseManager;

/**
 * Nightly reconciliation (ACC-2, D9; Q-037, Q-183; core-tables.md section 19e), for the tenant in
 * context: per branch, stock quantities, stock value, lots, khata, distributors and shift closings,
 * each against its source. One reconciliation_runs row per branch with its differences. It
 * reports only and never corrects.
 */
final class Reconciliation
{
    /** The checks, in the order their differences are stored and shown. */
    public const CHECKS = ['stock_quantity', 'stock_value', 'lots', 'khata', 'distributor', 'shift_closing'];

    public const LABELS = [
        'stock_quantity' => 'Stock quantities',
        'stock_value' => 'Stock value',
        'lots' => 'Quarantine and distributor lots',
        'khata' => 'Khata',
        'distributor' => 'Distributors',
        'shift_closing' => 'Shift closings',
    ];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly LedgerChecks $ledgers,
        private readonly StockValueReplay $stockValue,
    ) {}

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

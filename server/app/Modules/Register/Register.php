<?php

namespace App\Modules\Register;

use App\Modules\Sync\ServerMeta;
use Illuminate\Database\Connection;

/**
 * Enters each movement of a controlled product in the register, in the movement's own transaction
 * (SAF-4, TXN-5; Q-242 to Q-247; core-tables.md section 19k). Called only by StockLedger, after it
 * has written the movements and balances, so the register's balance always equals stock.
 *
 * Works out which movements belong in it: products controlled under the rule version in force
 * (CAT-2), and only units that enter or leave what the store holds, on the shelf or in quarantine.
 * The database function record_register_entries numbers and writes them, because a movement can be
 * posted by a session that may not read the register (PRM-5).
 */
final class Register
{
    private const HELD = ['saleable', 'quarantine'];

    /**
     * @param  list<array{product_id: int, batch_id: ?int, stock_state: string, quantity_base_units: int, source_line_id: ?string, missing_base_units?: int}>  $movements
     * @return list<object> r_line_id, r_kind, r_number, r_missing_base_units, r_late, r_reissued
     */
    public function record(Connection $db, object $document, array $movements): array
    {
        $entries = [];
        foreach ($this->enteringOrLeaving($movements) as $m) {
            $entries[] = [
                'product_id' => $m['product_id'],
                'batch_id' => $m['batch_id'],
                'line_id' => $m['source_line_id'],
                'quantity_base_units' => $m['quantity_base_units'],
                'missing_base_units' => $m['missing_base_units'] ?? null,
            ];
        }
        if ($entries === []) {
            return [];
        }

        $controlled = array_flip(Controlled::among($db, array_column($entries, 'product_id')));
        $entries = array_values(array_filter($entries, fn (array $e) => isset($controlled[$e['product_id']])));
        if ($entries === []) {
            return [];
        }

        return $db->select(
            'select * from record_register_entries(?, ?::jsonb, ?::timestamptz)',
            [$document->id, json_encode($entries, JSON_THROW_ON_ERROR), ServerMeta::epochStartedAt()],
        );
    }

    /**
     * The movements that change what the store holds: not those with the distributor or written
     * off, and not a line's pair that moves units between the shelf and quarantine (Q-242).
     *
     * @param  list<array<string, mixed>>  $movements
     * @return list<array<string, mixed>>
     */
    private function enteringOrLeaving(array $movements): array
    {
        $held = array_values(array_filter($movements, fn (array $m) => in_array($m['stock_state'], self::HELD, true)));

        foreach ($held as $i => $out) {
            foreach ($held as $j => $in) {
                if (isset($held[$i], $held[$j]) && $out['source_line_id'] !== null && $in['source_line_id'] === $out['source_line_id']
                    && $in['product_id'] === $out['product_id'] && $in['stock_state'] !== $out['stock_state']
                    && $in['quantity_base_units'] === -$out['quantity_base_units']) {
                    unset($held[$i], $held[$j]);
                }
            }
        }

        return array_values($held);
    }
}

<?php

namespace App\Modules\Stock;

use Illuminate\Database\Connection;

/**
 * Late bills against counts (STK-10, Q-098, Q-104, Q-105; method rule 11, E12, E17). A sale line
 * adjusts a count of its product when its device sequence is above the count's posted-through
 * mark for its device and install epoch and its occurred_at is before the count's counted_at: the
 * units were already off the shelf when counted. Only the latest such count is adjusted.
 *
 * The sale posts as usual; then its units move back against the count with the same cost, on the
 * sale's document: COUNT_VARIANCE (negative) for a counted product, OPENING_BALANCE (positive) when
 * the count was the product's first (Q-104). One stock_count_adjustments row records each, with
 * the units and cost moved back. Runs in the sale's posting transaction, under the product locks.
 */
final class CountAdjustments
{
    public function __construct(private readonly CostLedger $costs) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, device_id, install_epoch, device_sequence)
     * @param  object  $document  the sale's documents row (id, occurred_at)
     * @param  array<int, CostState>  $states  locked cost states by product, after the sale
     * @param  list<array{0: string, 1: int, 2: int, 3: ?int}>  $lines  [line_id, product_id, units sold, COGS]
     * @return list<array{movement: array{product_id: int, batch_id: null, stock_state: string, quantity_base_units: int, source_line_id: string}, fact: array{0: string, 1: int, 2: string, 3: int}}>
     */
    public function adjust(Connection $db, object $row, object $document, array $states, array $lines): array
    {
        $adjustments = [];

        foreach ($lines as [$lineId, $productId, $units, $cogs]) {
            if ($units === 0) {
                continue;
            }

            $count = $db->selectOne(
                'select c.id, l.first_count
                 from stock_counts c
                 join stock_count_lines l on l.tenant_id = c.tenant_id and l.stock_count_id = c.id
                 join stock_count_marks m on m.tenant_id = c.tenant_id and m.stock_count_id = c.id
                 where c.tenant_id = ? and c.branch_id = ? and l.product_id = ?
                   and m.device_id = ? and m.install_epoch = ? and m.posted_through_sequence < ?
                   and c.counted_at > ?::timestamptz
                 order by c.counted_at desc, c.id desc
                 limit 1',
                [$row->tenant_id, $row->branch_id, $productId, $row->device_id, $row->install_epoch, $row->device_sequence, $document->occurred_at],
            );

            if ($count === null) {
                continue;
            }

            $cost = $cogs ?? 0;
            $this->costs->restore($states[$productId], $units, $cost);

            $db->insert(
                'insert into stock_count_adjustments (tenant_id, legal_entity_id, branch_id, stock_count_id, product_id, sale_document_id, line_id, units, amount_paisa)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $count->id, $productId, $document->id, $lineId, $units, $cost],
            );

            $adjustments[] = [
                'movement' => [
                    'product_id' => $productId,
                    'batch_id' => null,
                    'stock_state' => 'saleable',
                    'quantity_base_units' => $units,
                    'source_line_id' => $lineId,
                ],
                'fact' => $count->first_count
                    ? [$lineId, $productId, 'OPENING_BALANCE', $cost]
                    : [$lineId, $productId, 'COUNT_VARIANCE', -$cost],
            ];
        }

        return $adjustments;
    }
}

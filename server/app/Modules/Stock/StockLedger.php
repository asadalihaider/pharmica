<?php

namespace App\Modules\Stock;

use App\Modules\Register\Register;
use Illuminate\Database\Connection;
use OverflowException;

/**
 * Writes stock movements, the source of truth, and updates the stock_balances projection
 * in the same transaction (STK-1). Quantities are integer base units. Balance rows are
 * written in sorted product order (STK-9) and may go negative (STK-5). Movements of controlled
 * products are then entered in the register (SAF-4).
 */
final class StockLedger
{
    public function __construct(private readonly Register $register) {}

    /**
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id
     * @param  object  $document  id, occurred_at, business_date, posted_at
     * @param  list<array{product_id: int, batch_id: ?int, stock_state: string, quantity_base_units: int, source_line_id: ?string, missing_base_units?: int}>  $movements  missing_base_units: units of a sale line the stock did not show
     * @return list<object> the register entries written (Register::record)
     */
    public function record(Connection $db, object $tenancy, object $document, array $movements): array
    {
        $deltas = [];

        foreach ($movements as $m) {
            $db->insert(
                'insert into stock_movements (tenant_id, legal_entity_id, branch_id, product_id, batch_id, stock_state,
                                              quantity_base_units, document_id, source_line_id, occurred_at, business_date, posted_at)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $m['product_id'], $m['batch_id'],
                    $m['stock_state'], $m['quantity_base_units'], $document->id, $m['source_line_id'],
                    $document->occurred_at, $document->business_date, $document->posted_at,
                ],
            );

            $key = sprintf('%020d|%s', $m['product_id'], $m['stock_state']);
            $sum = ($deltas[$key] ?? 0) + $m['quantity_base_units'];

            // Quantities are integers: never let an overflow turn into a float (Q-043, open).
            if (! is_int($sum)) {
                throw new OverflowException('Stock quantity for one product exceeds 64 bits.');
            }

            $deltas[$key] = $sum;
        }

        ksort($deltas, SORT_STRING);

        foreach ($deltas as $key => $delta) {
            [$productId, $state] = explode('|', $key);
            $db->insert(
                'insert into stock_balances (tenant_id, legal_entity_id, branch_id, product_id, stock_state, quantity_base_units)
                 values (?, ?, ?, ?, ?, ?)
                 on conflict (tenant_id, branch_id, product_id, stock_state)
                 do update set quantity_base_units = stock_balances.quantity_base_units + excluded.quantity_base_units',
                [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, (int) $productId, $state, $delta],
            );
        }

        return $this->register->record($db, $document, $movements);
    }
}

<?php

namespace App\Modules\Stock;

use Illuminate\Support\Facades\DB;

/**
 * Recomputes balances from movements for the tenant in context and returns every row where
 * the projection differs (STK-1). It reports only and never corrects (Q-037).
 */
final class BalanceRecompute
{
    /** @return list<array{branch_id: int, product_id: int, stock_state: string, balance: int, sum_of_movements: int}> */
    public function differences(): array
    {
        $rows = DB::select(
            'select coalesce(b.branch_id, m.branch_id) as branch_id,
                    coalesce(b.product_id, m.product_id) as product_id,
                    coalesce(b.stock_state, m.stock_state) as stock_state,
                    coalesce(b.quantity_base_units, 0) as balance,
                    coalesce(m.quantity, 0) as sum_of_movements
             from stock_balances b
             full join (select branch_id, product_id, stock_state, sum(quantity_base_units)::bigint as quantity
                        from stock_movements group by branch_id, product_id, stock_state) m
               on m.branch_id = b.branch_id and m.product_id = b.product_id and m.stock_state = b.stock_state
             where coalesce(b.quantity_base_units, 0) <> coalesce(m.quantity, 0)
             order by 1, 2, 3'
        );

        return array_map(fn ($r) => [
            'branch_id' => (int) $r->branch_id,
            'product_id' => (int) $r->product_id,
            'stock_state' => $r->stock_state,
            'balance' => (int) $r->balance,
            'sum_of_movements' => (int) $r->sum_of_movements,
        ], $rows);
    }
}

<?php

namespace App\Modules\Stock;

use Illuminate\Support\Facades\DB;

/**
 * The shelf estimate (STK-2, SAF-2; Q-174 to Q-176; core-tables.md section 19c): which receipt
 * lots may still be on the shelf, per product of a branch, worked out from saleable stock on hand.
 *
 * Stock on hand H is allocated to the live lots newest first (received_at, then id). A lot is
 * reached when the units left before it plus its margin (the larger of 10 % of its units, rounded
 * up, and one pack of the pack it was received in) are above 0. Stock from before lots began is a
 * last, oldest lot with the product's largest pack as its margin. H at or below 0 reaches nothing;
 * an uncounted product (STK-7) reaches everything. A lot's MRP is its batch's current MRP, else
 * its own. Known facts (section 19d, slice 13b): returns to a distributor that name a batch take
 * their units off its lots; a shelf check can mark a batch or the old stock gone, or add a batch
 * seen on the shelf, which is live until sold through.
 */
final class ShelfEstimate
{
    private const MARGIN_PERCENT = 10;

    /**
     * Must run inside a tenant transaction.
     *
     * @param  list<int>|null  $productIds  null: every product of the branch with live lots or shelf-check marks
     * @return array<int, array{lowest_mrp_paisa: ?int, reference_counts: bool, batches: array<int, bool>}> by
     *                                                                                                      product id; `batches` maps each batch with live lots to whether it is presumed gone
     */
    public function forProducts(int $branchId, ?array $productIds = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $filter = fn (string $alias) => $productIds === null ? '' : " and {$alias}.product_id = any(?::bigint[])";
        $bindings = $productIds === null ? [$branchId] : [$branchId, '{'.implode(',', $productIds).'}'];

        // Lots newest first; a lot of a batch marked gone at or after its receipt is not reached.
        $lots = DB::select(
            "select l.product_id, l.batch_id, l.not_printed, coalesce(b.printed_mrp_paisa, l.printed_mrp_paisa) as mrp,
                    l.units_base_units, l.margin_pack_units,
                    exists (select 1 from stock_marks m where m.tenant_id = l.tenant_id and m.kind = 'batch_gone'
                            and m.batch_id = l.batch_id and m.marked_at >= l.received_at) as marked_gone
             from receipt_lots l left join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             where l.branch_id = ? and l.replaced_by_correction_id is null{$filter('l')}
             order by l.product_id, l.received_at desc, l.id desc",
            $bindings,
        );

        // Shelf-check marks (Q-176, Q-180): old stock gone, and the latest sighting of each batch with
        // the units sold since it (sales, voids, cancellations and exchanges posted after it, less returns).
        $marks = DB::select(
            "select m.product_id, m.kind, m.batch_id, m.units_seen, m.margin_pack_units, b.printed_mrp_paisa as mrp,
                    exists (select 1 from stock_marks g where g.tenant_id = m.tenant_id and g.kind = 'batch_gone'
                            and g.batch_id = m.batch_id and g.marked_at > m.marked_at) as marked_gone,
                    case when m.kind = 'batch_seen' then (
                        select coalesce(-sum(case when v.stock_state = 'saleable' then v.quantity_base_units else 0 end), 0)
                             - coalesce(sum(case when v.stock_state = 'quarantine' and v.quantity_base_units > 0 then v.quantity_base_units else 0 end), 0)
                        from stock_movements v join documents d on d.tenant_id = v.tenant_id and d.id = v.document_id
                        where v.tenant_id = m.tenant_id and v.branch_id = m.branch_id and v.product_id = m.product_id
                          and d.doc_type in ('sale', 'sale_void', 'sale_cancel', 'return') and v.posted_at > m.marked_at
                    ) end as sold_since
             from (
                select distinct on (product_id, kind, coalesce(batch_id, 0)) *
                from stock_marks where branch_id = ?
                order by product_id, kind, coalesce(batch_id, 0), marked_at desc, id desc
             ) m left join batches b on b.tenant_id = m.tenant_id and b.id = m.batch_id
             where m.kind in ('old_stock_gone', 'batch_seen'){$filter('m')}",
            $bindings,
        );

        // Units returned to distributors from saleable stock by batch, less cancelled units.
        $returned = DB::select(
            "select l.product_id, l.batch_id,
                    sum(l.units_base_units) - coalesce(sum((select sum(x.units_base_units) from supplier_return_settlements x
                        where x.tenant_id = l.tenant_id and x.supplier_return_line_id = l.id and x.kind = 'cancel')), 0) as units
             from supplier_return_lines l
             where l.branch_id = ? and l.from_state = 'saleable' and l.batch_id is not null{$filter('l')}
             group by l.product_id, l.batch_id",
            $bindings,
        );

        $byProduct = [];
        foreach ($lots as $lot) {
            $byProduct[(int) $lot->product_id]['lots'][] = $lot;
        }
        foreach ($marks as $mark) {
            $byProduct[(int) $mark->product_id]['marks'][] = $mark;
        }
        foreach ($returned as $r) {
            if (isset($byProduct[(int) $r->product_id])) {
                $byProduct[(int) $r->product_id]['returned'][(int) $r->batch_id] = (int) $r->units;
            }
        }
        if ($byProduct === []) {
            return [];
        }

        $ids = '{'.implode(',', array_keys($byProduct)).'}';
        $onHand = collect(DB::select(
            "select product_id, quantity_base_units from stock_balances
             where branch_id = ? and stock_state = 'saleable' and product_id = any(?::bigint[])",
            [$branchId, $ids],
        ))->mapWithKeys(fn ($r) => [(int) $r->product_id => (int) $r->quantity_base_units]);
        $counted = collect(DB::select(
            'select product_id, counted from product_costs where branch_id = ? and product_id = any(?::bigint[])',
            [$branchId, $ids],
        ))->mapWithKeys(fn ($r) => [(int) $r->product_id => (bool) $r->counted]);
        $largest = collect(DB::select(
            'select product_id, max(pack_units) as u from packs where product_id = any(?::bigint[]) group by product_id',
            [$ids],
        ))->mapWithKeys(fn ($r) => [(int) $r->product_id => (int) $r->u]);

        $result = [];
        foreach ($byProduct as $productId => $facts) {
            $result[$productId] = $this->estimate(
                $facts['lots'] ?? [],
                $facts['marks'] ?? [],
                $facts['returned'] ?? [],
                $onHand[$productId] ?? 0,
                $counted[$productId] ?? false,
                $largest[$productId] ?? 1,
            );
        }

        return $result;
    }

    /**
     * @param  list<object>  $lots  newest first
     * @param  list<object>  $marks  old_stock_gone and the latest batch_seen per batch
     * @param  array<int, int>  $returned  units returned from saleable by batch id
     * @return array{lowest_mrp_paisa: ?int, reference_counts: bool, old_stock: bool, batches: array<int, bool>}
     */
    private function estimate(array $lots, array $marks, array $returned, int $onHand, bool $counted, int $largestPackUnits): array
    {
        // A named return takes its units off that batch's lots, oldest first.
        foreach (array_reverse(array_keys($lots)) as $i) {
            $batchId = $lots[$i]->batch_id === null ? null : (int) $lots[$i]->batch_id;
            if ($batchId === null || ($returned[$batchId] ?? 0) <= 0) {
                $lots[$i]->units_left = (int) $lots[$i]->units_base_units;

                continue;
            }
            $take = min($returned[$batchId], (int) $lots[$i]->units_base_units);
            $returned[$batchId] -= $take;
            $lots[$i]->units_left = (int) $lots[$i]->units_base_units - $take;
        }

        $reached = [];
        if (! $counted) {
            $reached = array_fill(0, count($lots), true);
            $oldStock = true;
        } elseif ($onHand <= 0) {
            $reached = array_fill(0, count($lots), false);
            $oldStock = false;
        } else {
            $left = $onHand;
            foreach ($lots as $i => $lot) {
                $units = $lot->units_left;
                $margin = max(intdiv($units * self::MARGIN_PERCENT + 99, 100), (int) $lot->margin_pack_units);
                $reached[$i] = $left + $margin > 0;
                $left -= $units;
            }
            $oldStock = $left + $largestPackUnits > 0;
        }
        foreach ($lots as $i => $lot) {
            // Known facts: nothing left after named returns, or the batch marked gone at a shelf check.
            if ($lot->units_left <= 0 || $lot->marked_gone) {
                $reached[$i] = false;
            }
        }

        $lowest = null;
        $batches = [];
        foreach ($marks as $mark) {
            if ($mark->kind === 'old_stock_gone') {
                $oldStock = false;
            }
        }
        $referenceCounts = $oldStock;
        foreach ($lots as $i => $lot) {
            if ($lot->batch_id !== null) {
                $batchId = (int) $lot->batch_id;
                // Presumed gone only when none of the batch's lots is reached.
                $batches[$batchId] = ($batches[$batchId] ?? true) && ! $reached[$i];
            }
            if (! $reached[$i]) {
                continue;
            }
            if ($lot->not_printed) {
                $referenceCounts = true;
            } else {
                $lowest = $lowest === null ? (int) $lot->mrp : min($lowest, (int) $lot->mrp);
            }
        }

        // A batch seen at a shelf check is live until sales since pass the units seen plus a margin,
        // or stock on hand reaches 0. It takes no share of on hand (Q-180).
        foreach ($marks as $mark) {
            if ($mark->kind !== 'batch_seen') {
                continue;
            }
            $batchId = (int) $mark->batch_id;
            $units = (int) $mark->units_seen;
            $margin = max(intdiv($units * self::MARGIN_PERCENT + 99, 100), (int) $mark->margin_pack_units);
            $live = ! $mark->marked_gone && (int) $mark->sold_since <= $units + $margin && (! $counted || $onHand > 0);
            $batches[$batchId] = ($batches[$batchId] ?? true) && ! $live;
            if ($live) {
                $lowest = $lowest === null ? (int) $mark->mrp : min($lowest, (int) $mark->mrp);
            }
        }

        return ['lowest_mrp_paisa' => $lowest, 'reference_counts' => $referenceCounts, 'old_stock' => $oldStock, 'batches' => $batches];
    }
}

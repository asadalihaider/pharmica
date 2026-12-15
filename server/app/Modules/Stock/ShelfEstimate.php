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
 * its own.
 */
final class ShelfEstimate
{
    private const MARGIN_PERCENT = 10;

    /**
     * Must run inside a tenant transaction.
     *
     * @param  list<int>|null  $productIds  null: every product of the branch with live lots
     * @return array<int, array{lowest_mrp_paisa: ?int, reference_counts: bool, batches: array<int, bool>}> by
     *                                                                                                      product id; `batches` maps each batch with live lots to whether it is presumed gone
     */
    public function forProducts(int $branchId, ?array $productIds = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $filter = $productIds === null ? '' : ' and l.product_id = any(?::bigint[])';
        $bindings = $productIds === null ? [$branchId] : [$branchId, '{'.implode(',', $productIds).'}'];

        $lots = DB::select(
            "select l.product_id, l.batch_id, l.not_printed, coalesce(b.printed_mrp_paisa, l.printed_mrp_paisa) as mrp,
                    l.units_base_units, l.margin_pack_units
             from receipt_lots l left join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             where l.branch_id = ? and l.replaced_by_correction_id is null{$filter}
             order by l.product_id, l.received_at desc, l.id desc",
            $bindings,
        );

        $byProduct = [];
        foreach ($lots as $lot) {
            $byProduct[(int) $lot->product_id][] = $lot;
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
        foreach ($byProduct as $productId => $productLots) {
            $result[$productId] = $this->estimate(
                $productLots,
                $onHand[$productId] ?? 0,
                $counted[$productId] ?? false,
                $largest[$productId] ?? 1,
            );
        }

        return $result;
    }

    /**
     * @param  list<object>  $lots  newest first
     * @return array{lowest_mrp_paisa: ?int, reference_counts: bool, batches: array<int, bool>}
     */
    private function estimate(array $lots, int $onHand, bool $counted, int $largestPackUnits): array
    {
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
                $units = (int) $lot->units_base_units;
                $margin = max(intdiv($units * self::MARGIN_PERCENT + 99, 100), (int) $lot->margin_pack_units);
                $reached[$i] = $left + $margin > 0;
                $left -= $units;
            }
            $oldStock = $left + $largestPackUnits > 0;
        }

        $lowest = null;
        $referenceCounts = $oldStock;
        $batches = [];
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

        return ['lowest_mrp_paisa' => $lowest, 'reference_counts' => $referenceCounts, 'batches' => $batches];
    }
}

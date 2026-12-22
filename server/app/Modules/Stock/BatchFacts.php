<?php

namespace App\Modules\Stock;

use Illuminate\Support\Facades\DB;

/**
 * Known facts about a branch's batches, apart from the shelf estimate (STK-2, SAF-1; Q-190, Q-201;
 * sync-api.yaml BatchItem.confirmed_gone).
 *
 * A batch is confirmed gone when a shelf check marked it gone at or after its latest live receipt
 * lot and its latest sighting, or when returns to distributors from saleable stock that name it,
 * less cancelled units, cover every unit of its live lots with no sighting after the last of those
 * returns. A recall pull marks its batches gone (Q-225). A batch is in the store from its first live lot or sighting.
 */
final class BatchFacts
{
    /**
     * @param  list<int>|null  $productIds  null: every product of the branch
     * @return array<int, object{product_id: int, number: string, expiry: string, confirmed_gone: bool, first_at: ?int}> by batch id; first_at in Unix seconds
     */
    public function forBranch(int $branchId, ?array $productIds = null): array
    {
        if ($productIds === []) {
            return [];
        }
        $filter = $productIds === null ? '' : ' and b.product_id = any(?::bigint[])';
        $bindings = $productIds === null ? [$branchId] : [$branchId, '{'.implode(',', $productIds).'}'];

        $rows = DB::select(
            "select b.id, b.product_id, b.number, to_char(b.expiry, 'YYYY-MM-DD') as expiry,
                    (g.last_gone is not null
                       and (l.last_received is null or g.last_gone >= l.last_received)
                       and (s.last_seen is null or g.last_gone >= s.last_seen))
                    or (coalesce(l.units, 0) > 0 and coalesce(r.units, 0) >= l.units
                       and (s.last_seen is null or s.last_seen <= r.last_returned)) as confirmed_gone,
                    extract(epoch from least(l.first_received, s.first_seen)) as first_at
             from batches b
             left join lateral (
                select sum(units_base_units) as units, min(received_at) as first_received, max(received_at) as last_received
                from receipt_lots where tenant_id = b.tenant_id and batch_id = b.id and replaced_by_correction_id is null
             ) l on true
             left join lateral (
                select min(marked_at) as first_seen, max(marked_at) as last_seen
                from stock_marks where tenant_id = b.tenant_id and batch_id = b.id and kind = 'batch_seen'
             ) s on true
             left join lateral (
                select max(marked_at) as last_gone
                from stock_marks where tenant_id = b.tenant_id and batch_id = b.id and kind = 'batch_gone'
             ) g on true
             left join lateral (
                select sum(x.units_base_units - coalesce((select sum(c.units_base_units) from supplier_return_settlements c
                           where c.tenant_id = x.tenant_id and c.supplier_return_line_id = x.id and c.kind = 'cancel'), 0)) as units,
                       max(t.returned_at) as last_returned
                from supplier_return_lines x
                join supplier_returns t on t.tenant_id = x.tenant_id and t.id = x.supplier_return_id
                where x.tenant_id = b.tenant_id and x.batch_id = b.id and x.from_state = 'saleable'
             ) r on true
             where b.branch_id = ?{$filter}
             order by b.id",
            $bindings,
        );

        $facts = [];
        foreach ($rows as $r) {
            $facts[(int) $r->id] = (object) [
                'product_id' => (int) $r->product_id,
                'number' => (string) $r->number,
                'expiry' => (string) $r->expiry,
                'confirmed_gone' => (bool) $r->confirmed_gone,
                'first_at' => $r->first_at === null ? null : (int) floor((float) $r->first_at),
            ];
        }

        return $facts;
    }
}

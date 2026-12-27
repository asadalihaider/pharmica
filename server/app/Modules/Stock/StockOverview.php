<?php

namespace App\Modules\Stock;

use App\Modules\Tenancy\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The web Stock screen's figures (STK-2, STK-4, SAF-2; Q-173 to Q-176), for an owner or manager
 * of the user's branch, read inside the back-office tenant transaction:
 * - one row per activated product: stock in each state, the estimated nearest expiry among
 *   batches not presumed gone, and a status (uncounted, negative, out, or expiring within the store's expiry margin);
 * - the date from which expiry is known (the branch's first receipt lot);
 * - products whose counter price is below their newest batch's MRP, with the reason;
 * - batch search: who supplied a batch, when and how much, and what went back; with no such
 *   batch, the matching products' purchases by supplier and date;
 * - a product's movements.
 */
final class StockOverview
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly ShelfEstimate $shelf,
    ) {}

    /** @return list<object> */
    public function rows(User $by): array
    {
        return $this->build($by, '', null, 0);
    }

    /** One page of rows(), of the medicines whose name contains the search, by name. */
    public function page(User $by, string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $branchId = $this->access->authorize($by, 'see stock')->branch_id;
        $total = $this->db->connection()->selectOne(
            'select count(*) as n from tenant_products t join products p on p.id = t.product_id where t.branch_id = ? and p.brand_name ilike ?',
            [$branchId, self::contains($search)],
        )->n;

        return new LengthAwarePaginator($this->build($by, $search, $perPage, ($page - 1) * $perPage), (int) $total, $perPage, $page);
    }

    private static function contains(string $search): string
    {
        return '%'.addcslashes(trim($search), '%_\\').'%';
    }

    /** @return list<object> */
    private function build(User $by, string $search, ?int $limit, int $offset): array
    {
        $branchId = $this->access->authorize($by, 'see stock')->branch_id;
        $db = $this->db->connection();

        $rows = $db->select(
            "select t.product_id, p.brand_name as name, coalesce(c.counted, false) as counted,
                    coalesce(sum(s.quantity_base_units) filter (where s.stock_state = 'saleable'), 0) as on_hand,
                    coalesce(sum(s.quantity_base_units) filter (where s.stock_state = 'quarantine'), 0) as quarantine,
                    coalesce(sum(s.quantity_base_units) filter (where s.stock_state = 'with_supplier'), 0) as with_supplier,
                    (select max(k.pack_units) from packs k where k.product_id = t.product_id) as largest
             from tenant_products t
             join products p on p.id = t.product_id
             left join product_costs c on c.tenant_id = t.tenant_id and c.branch_id = t.branch_id and c.product_id = t.product_id
             left join stock_balances s on s.tenant_id = t.tenant_id and s.branch_id = t.branch_id and s.product_id = t.product_id
             where t.branch_id = ? and p.brand_name ilike ?
             group by t.product_id, p.brand_name, c.counted
             order by p.brand_name, t.product_id
             limit ? offset ?",
            [$branchId, self::contains($search), $limit, $offset],
        );

        $estimate = $this->shelf->forProducts($branchId, $limit === null ? null : array_map(fn (object $r) => (int) $r->product_id, $rows));
        $live = [];
        foreach ($estimate as $productId => $e) {
            foreach ($e['batches'] as $batchId => $gone) {
                if (! $gone) {
                    $live[] = $batchId;
                }
            }
        }
        $expiries = $live === [] ? collect() : collect($db->select(
            "select product_id, to_char(min(expiry), 'YYYY-MM-DD') as expiry from batches where id = any(?::bigint[]) group by product_id",
            ['{'.implode(',', $live).'}'],
        ))->mapWithKeys(fn ($r) => [(int) $r->product_id => $r->expiry]);
        // Within the store's expiry margin (SAF-1, Q-200).
        $soon = $db->selectOne(
            "select to_char((now() at time zone 'Asia/Karachi')::date + t.expiry_margin_days, 'YYYY-MM-DD') as d from tenants t where t.id = ?",
            [(int) $by->tenant_id],
        )->d;

        return array_map(function (object $r) use ($expiries, $soon) {
            $onHand = (int) $r->on_hand;
            $largest = max((int) $r->largest, 1);
            $expiry = $expiries[(int) $r->product_id] ?? null;

            return (object) [
                'product_id' => (int) $r->product_id,
                'name' => $r->name,
                'on_hand' => $onHand,
                'in_packs' => $onHand > 0 ? intdiv($onHand, $largest) : 0,
                'loose_units' => $onHand > 0 ? $onHand % $largest : 0,
                'pack_units' => $largest,
                'quarantine' => (int) $r->quarantine,
                'with_supplier' => (int) $r->with_supplier,
                'nearest_expiry' => $expiry,
                'status' => match (true) {
                    ! $r->counted => 'uncounted',
                    $onHand < 0 => 'negative',
                    $onHand === 0 => 'out',
                    $expiry !== null && $expiry <= $soon => 'expiring',
                    default => null,
                },
            ];
        }, $rows);
    }

    /** The date of the branch's first receipt lot (Y-m-d), or null before batches at receiving. */
    public function expiryKnownFrom(User $by): ?string
    {
        $branchId = $this->access->authorize($by, 'see stock')->branch_id;

        return $this->db->connection()->selectOne(
            "select to_char(min(received_at) at time zone 'Asia/Karachi', 'YYYY-MM-DD') as d from receipt_lots where branch_id = ?",
            [$branchId],
        )->d;
    }

    /**
     * Products whose counter price for the largest pack (the lowest shelf MRP, or the reference
     * MRP while it counts) is below their newest live lot's MRP (Q-176 point 5), by name.
     *
     * @return list<object> product_id, name, price_paisa, newest_mrp_paisa, reason
     */
    public function pricedBelowNewest(User $by): array
    {
        $branchId = $this->access->authorize($by, 'see stock')->branch_id;
        $db = $this->db->connection();

        $newest = $db->select(
            'select distinct on (l.product_id) l.product_id, p.brand_name as name, coalesce(b.printed_mrp_paisa, l.printed_mrp_paisa) as mrp,
                    (select k.reference_mrp_paisa from packs k where k.product_id = l.product_id order by k.pack_units desc, k.id limit 1) as reference,
                    coalesce((select c.counted from product_costs c where c.tenant_id = l.tenant_id and c.branch_id = l.branch_id and c.product_id = l.product_id), false) as counted
             from receipt_lots l
             join products p on p.id = l.product_id
             left join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             where l.branch_id = ? and l.replaced_by_correction_id is null and not l.not_printed
             order by l.product_id, l.received_at desc, l.id desc',
            [$branchId],
        );
        $estimate = $this->shelf->forProducts($branchId, array_map(fn ($r) => (int) $r->product_id, $newest));

        $list = [];
        foreach ($newest as $r) {
            $e = $estimate[(int) $r->product_id] ?? null;
            if ($e === null) {
                continue;
            }
            $reference = (int) $r->reference;
            $usesReference = $e['lowest_mrp_paisa'] === null || ($e['reference_counts'] && $reference <= $e['lowest_mrp_paisa']);
            $price = $usesReference ? $reference : (int) $e['lowest_mrp_paisa'];
            if ($price >= (int) $r->mrp) {
                continue;
            }
            $list[] = (object) [
                'product_id' => (int) $r->product_id,
                'name' => $r->name,
                'price_paisa' => $price,
                'newest_mrp_paisa' => (int) $r->mrp,
                'reason' => match (true) {
                    ! $usesReference => 'older_batch',
                    ! $r->counted => 'uncounted',
                    $e['old_stock'] => 'old_stock',
                    default => 'not_printed',
                },
            ];
        }
        usort($list, fn ($a, $b) => [$a->name, $a->product_id] <=> [$b->name, $b->product_id]);

        return $list;
    }

    /**
     * Batch search (Q-173, Q-175): lots of batches with this number, newest first, with what went
     * back to distributors; with no such batch, purchases of products whose name contains the
     * query, newest first.
     */
    public function batchSearch(string $query, User $by): object
    {
        $branchId = $this->access->authorize($by, 'search batches')->branch_id;
        $db = $this->db->connection();
        $query = trim($query);

        $lots = $query === '' ? [] : $db->select(
            "select p.brand_name as product_name, b.number, to_char(b.expiry, 'YYYY-MM-DD') as expiry, b.printed_mrp_paisa as mrp_paisa,
                    s.name as supplier_name, to_char(l.received_at at time zone 'Asia/Karachi', 'YYYY-MM-DD') as received_on, l.units_base_units as units
             from receipt_lots l
             join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             join products p on p.id = l.product_id
             join suppliers s on s.tenant_id = l.tenant_id and s.id = l.supplier_id
             where l.branch_id = ? and l.replaced_by_correction_id is null and lower(b.number) = lower(?)
             order by l.received_at desc, l.id desc",
            [$branchId, $query],
        );

        $returns = $lots === [] ? [] : $db->select(
            "select s.name as supplier_name, to_char(r.returned_at at time zone 'Asia/Karachi', 'YYYY-MM-DD') as returned_on,
                    l.units_base_units - coalesce((select sum(x.units_base_units) from supplier_return_settlements x
                        where x.tenant_id = l.tenant_id and x.supplier_return_line_id = l.id and x.kind = 'cancel'), 0) as units,
                    l.reason, p.brand_name as product_name
             from supplier_return_lines l
             join supplier_returns r on r.tenant_id = l.tenant_id and r.id = l.supplier_return_id
             join suppliers s on s.tenant_id = r.tenant_id and s.id = r.supplier_id
             join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             join products p on p.id = l.product_id
             where l.branch_id = ? and lower(b.number) = lower(?)
             order by r.returned_at desc, l.id desc",
            [$branchId, $query],
        );
        $returns = array_values(array_filter($returns, fn ($r) => (int) $r->units > 0));

        $purchases = ($lots !== [] || $query === '') ? [] : $db->select(
            "select * from (
                select p.brand_name as product_name, s.name as supplier_name, to_char(i.invoice_date, 'YYYY-MM-DD') as date,
                       (l.billed_packs + l.bonus_packs) * k.pack_units as units, i.document_id
                from supplier_invoice_lines l
                join supplier_invoices i on i.tenant_id = l.tenant_id and i.id = l.supplier_invoice_id
                join suppliers s on s.tenant_id = i.tenant_id and s.id = i.supplier_id
                join products p on p.id = l.product_id
                join packs k on k.id = l.pack_id
                where i.branch_id = ? and p.brand_name ilike ?
                union all
                select p.brand_name, s.name, to_char(q.received_at at time zone 'Asia/Karachi', 'YYYY-MM-DD'), ql.packs * k.pack_units, q.document_id
                from quick_receive_lines ql
                join quick_receives q on q.tenant_id = ql.tenant_id and q.id = ql.quick_receive_id
                join suppliers s on s.tenant_id = q.tenant_id and s.id = q.supplier_id
                join products p on p.id = ql.product_id
                join packs k on k.id = ql.pack_id
                where q.branch_id = ? and p.brand_name ilike ?
                  and not exists (select 1 from supplier_invoice_lines x where x.tenant_id = ql.tenant_id and x.quick_receive_line_id = ql.id)
             ) u order by date desc, document_id desc limit 200",
            [$branchId, '%'.$query.'%', $branchId, '%'.$query.'%'],
        );

        return (object) [
            'records_begin' => $this->expiryKnownFrom($by),
            'lots' => $lots,
            'returns' => $returns,
            'purchases' => $purchases,
        ];
    }

    /**
     * The product's latest movements in the branch (STK-1), newest first.
     *
     * @return list<object> occurred_at, doc_type, stock_state, quantity_base_units, batch_number
     */
    public function movements(int $productId, User $by, int $limit = 100): array
    {
        $branchId = $this->access->authorize($by, 'see stock')->branch_id;

        return $this->db->connection()->select(
            'select v.occurred_at, d.doc_type, v.stock_state, v.quantity_base_units, b.number as batch_number
             from stock_movements v
             join documents d on d.tenant_id = v.tenant_id and d.id = v.document_id
             left join batches b on b.tenant_id = v.tenant_id and b.id = v.batch_id
             where v.branch_id = ? and v.product_id = ?
             order by v.posted_at desc, v.id desc limit ?',
            [$branchId, $productId, $limit],
        );
    }
}

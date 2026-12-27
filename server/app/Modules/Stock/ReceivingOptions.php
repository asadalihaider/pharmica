<?php

namespace App\Modules\Stock;

use App\Modules\Ledger\Rupees;
use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Read-only choices for the back-office receiving screens (STK-6, Q-093), for the tenant and the
 * user's branch in context. Row-level security limits every tenant table to the tenant.
 */
final class ReceivingOptions
{
    public function __construct(private readonly ReceiptLots $lots) {}

    /** @return array<int, string> supplier id => name */
    public function suppliers(): array
    {
        return DB::table('suppliers')->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> product id => brand name, at most 50 */
    public function searchProducts(string $search): array
    {
        return DB::table('products')
            ->where('is_suspense', false)
            ->where('brand_name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
            ->orderBy('brand_name')
            ->limit(50)
            ->pluck('brand_name', 'id')
            ->all();
    }

    public function productName(int $productId): ?string
    {
        return DB::table('products')->where('id', $productId)->where('is_suspense', false)->value('brand_name');
    }

    /** What a count is typed in: single units, with the product's full pack once it is chosen. */
    public function unitsHint(?int $productId): string
    {
        $pack = $productId === null ? 0 : (int) DB::table('packs')->where('product_id', $productId)->max('pack_units');

        return $pack < 2 ? 'Single units, not packs.' : "Single units, not packs: a full pack is {$pack} units.";
    }

    /** @return array<int, string> pack id => "N units" for the product */
    public function packs(?int $productId): array
    {
        if ($productId === null) {
            return [];
        }

        return DB::table('packs')->where('product_id', $productId)->orderBy('pack_units')->orderBy('id')
            ->get(['id', 'pack_units', 'gtin'])
            ->mapWithKeys(fn ($p) => [(int) $p->id => trim("{$p->pack_units} units ".($p->gtin ?? ''))])
            ->all();
    }

    /**
     * What to say when a price typed in rupees is above the pack's MRP, at the product's last printed
     * or catalog MRP (Q-264): probably a slip, so it is pointed out and not refused. Null otherwise.
     */
    public function aboveMrp(?int $productId, ?int $packId, ?string $rupees, User $by): ?string
    {
        $paisa = Rupees::toPaisa((string) $rupees);
        $pack = $productId === null || $packId === null || $paisa === null ? null : DB::selectOne(
            'select pack_units, (select max(l.pack_units) from packs l where l.product_id = k.product_id) as largest
             from packs k where k.id = ? and k.product_id = ?',
            [$packId, $productId],
        );
        if ($pack === null) {
            return null;
        }

        $largestMrp = $this->lots->suggestedMrp($productId, $by);
        if ($largestMrp <= 0 || $paisa * $pack->largest <= $largestMrp * $pack->pack_units) {
            return null;
        }

        return "This is above the pack's MRP of ".Rupees::show(intdiv($largestMrp * $pack->pack_units, $pack->largest)).'. Check it.';
    }

    /**
     * Quick-receive lines of the product in the branch that no invoice line settles yet (Q-095).
     *
     * @return array<int, string> quick-receive line id => description
     */
    public function openQuickReceiveLines(?int $productId, int $branchId): array
    {
        if ($productId === null) {
            return [];
        }

        return collect(DB::select(
            'select l.id, l.packs, p.pack_units, q.received_at
             from quick_receive_lines l
             join quick_receives q on q.tenant_id = l.tenant_id and q.id = l.quick_receive_id
             join packs p on p.id = l.pack_id
             where l.branch_id = ? and l.product_id = ?
               and not exists (select 1 from supplier_invoice_lines s where s.tenant_id = l.tenant_id and s.quick_receive_line_id = l.id)
             order by l.id',
            [$branchId, $productId],
        ))->mapWithKeys(fn ($l) => [(int) $l->id => "#{$l->id}: {$l->packs} x {$l->pack_units} units, received {$l->received_at}"])->all();
    }
}

<?php

namespace App\Modules\Stock\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A line of a return to a distributor, read in the back office (RET-4; core-tables.md section
 * 19d). Insert-only; written only by App\Modules\Stock\SupplierReturns.
 *
 * @property int $id
 */
class SupplierReturnLine extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_return_lines';

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'product_id' => 'integer',
            'units_base_units' => 'integer',
            'cost_paisa' => 'integer',
        ];
    }

    /**
     * Lines with open units (the open claims), oldest first, with supplier, product, batch,
     * open units and cost, pack size and age in days.
     *
     * @param  Builder<SupplierReturnLine>  $query
     * @return Builder<SupplierReturnLine>
     */
    public function scopeOpenClaims(Builder $query): Builder
    {
        $settled = fn (string $column) => "coalesce((select sum(x.{$column}) from supplier_return_settlements x
            where x.tenant_id = supplier_return_lines.tenant_id and x.supplier_return_line_id = supplier_return_lines.id), 0)";

        return $query
            ->join('supplier_returns as r', fn ($j) => $j->on('r.tenant_id', '=', 'supplier_return_lines.tenant_id')->on('r.id', '=', 'supplier_return_lines.supplier_return_id'))
            ->whereRaw('supplier_return_lines.units_base_units > '.$settled('units_base_units'))
            ->select('supplier_return_lines.*', 'r.returned_at')
            ->selectRaw('supplier_return_lines.units_base_units - '.$settled('units_base_units').' as open_units')
            ->selectRaw('supplier_return_lines.cost_paisa - '.$settled('cost_paisa').' as open_cost_paisa')
            ->selectRaw("(now() at time zone 'Asia/Karachi')::date - (r.returned_at at time zone 'Asia/Karachi')::date as age_days")
            ->selectSub('select s.name from suppliers s where s.tenant_id = r.tenant_id and s.id = r.supplier_id', 'supplier_name')
            ->selectSub('select p.brand_name from products p where p.id = supplier_return_lines.product_id', 'product_name')
            ->selectSub('select k.pack_units from packs k where k.id = supplier_return_lines.pack_id', 'pack_units')
            ->selectSub('select b.number from batches b where b.tenant_id = supplier_return_lines.tenant_id and b.id = supplier_return_lines.batch_id', 'batch_number');
    }
}

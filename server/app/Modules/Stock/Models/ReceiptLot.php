<?php

namespace App\Modules\Stock\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A receipt lot, read in the back office (STK-2, Q-175; core-tables.md section 19c). Written only
 * by App\Modules\Stock\ReceiptLots and the receiving posters.
 *
 * @property int $id
 * @property ?int $batch_id
 */
class ReceiptLot extends Model
{
    use BelongsToTenant;

    protected $table = 'receipt_lots';

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'product_id' => 'integer',
            'batch_id' => 'integer',
            'not_printed' => 'boolean',
            'units_base_units' => 'integer',
            'margin_pack_units' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    /**
     * Live lots with the product's name, the batch's number, expiry and current MRP, and the supplier's name.
     *
     * @param  Builder<ReceiptLot>  $query
     * @return Builder<ReceiptLot>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query
            ->whereNull('receipt_lots.replaced_by_correction_id')
            ->select('receipt_lots.*')
            ->selectSub('select p.brand_name from products p where p.id = receipt_lots.product_id', 'product_name')
            ->selectSub('select b.number from batches b where b.tenant_id = receipt_lots.tenant_id and b.id = receipt_lots.batch_id', 'batch_number')
            ->selectSub('select b.expiry from batches b where b.tenant_id = receipt_lots.tenant_id and b.id = receipt_lots.batch_id', 'batch_expiry')
            ->selectSub('select coalesce(b.printed_mrp_paisa, receipt_lots.printed_mrp_paisa) from (select 1) x
                         left join batches b on b.tenant_id = receipt_lots.tenant_id and b.id = receipt_lots.batch_id', 'mrp_paisa')
            ->selectSub('select s.name from suppliers s where s.tenant_id = receipt_lots.tenant_id and s.id = receipt_lots.supplier_id', 'supplier_name');
    }
}

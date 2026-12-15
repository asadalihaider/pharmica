<?php

namespace App\Modules\Returns\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A returned line in quarantine (RET-1, STK-4; Q-162; core-tables.md section 19b `return_lines`),
 * read by the back office's Quarantine screen. Released or written off only through
 * App\Modules\Returns\Quarantine.
 *
 * @property int $id
 * @property int $product_id
 * @property int $quantity_base_units
 * @property int $cost_paisa
 * @property string $state
 */
class QuarantineLot extends Model
{
    use BelongsToTenant;

    protected $table = 'return_lines';

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'product_id' => 'integer',
            'quantity_base_units' => 'integer',
            'cost_paisa' => 'integer',
        ];
    }

    /**
     * Lots still in quarantine, with the product's name and the return's receipt number and date.
     *
     * @param  Builder<QuarantineLot>  $query
     * @return Builder<QuarantineLot>
     */
    public function scopeInQuarantine(Builder $query): Builder
    {
        return $query
            ->where('return_lines.state', 'quarantine')
            ->select('return_lines.*')
            ->selectSub('select p.brand_name from products p where p.id = return_lines.product_id', 'product_name')
            ->selectSub("select convert_from(i.raw_bytes, 'UTF8')::jsonb ->> 'receipt_number' from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
                         where d.tenant_id = return_lines.tenant_id and d.id = return_lines.document_id", 'receipt_number')
            ->selectSub('select d.occurred_at from documents d where d.tenant_id = return_lines.tenant_id and d.id = return_lines.document_id', 'returned_at');
    }
}

<?php

namespace App\Modules\Stock\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A pack of a global catalog product (core-tables.md section 3; CAT-1, STK-1), read-only to the
 * application role.
 *
 * @property int $id
 * @property int $product_id
 * @property ?string $gtin
 * @property int $pack_units
 */
class Pack extends Model
{
    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'product_id' => 'integer',
            'pack_units' => 'integer',
            'conversion_version' => 'integer',
            'reference_mrp_paisa' => 'integer',
            'catalog_trade_price_paisa' => 'integer',
        ];
    }
}

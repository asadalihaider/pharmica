<?php

namespace App\Modules\Stock\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A posted supplier invoice, read in the back office. Insert-only: written only by
 * App\Modules\Stock\PurchasePoster (STK-6, Q-093).
 *
 * @property int $id
 * @property int $document_id
 * @property int $supplier_id
 * @property string $invoice_number
 * @property string $invoice_date
 * @property ?int $reissue_confirmed_by_user_id
 * @property string $tax_profile
 */
class SupplierInvoice extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'document_id' => 'integer',
            'supplier_id' => 'integer',
            'reissue_confirmed_by_user_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}

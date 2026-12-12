<?php

namespace App\Modules\Stock\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A posted quick-receive, read in the back office. Insert-only except unmatched_flagged_at:
 * written only by App\Modules\Stock\QuickReceivePoster and UnmatchedQuickReceives (STK-6, Q-095).
 *
 * @property int $id
 * @property int $document_id
 * @property int $supplier_id
 * @property string $received_at
 * @property ?string $unmatched_flagged_at
 */
class QuickReceive extends Model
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
            'received_at' => 'datetime',
            'unmatched_flagged_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}

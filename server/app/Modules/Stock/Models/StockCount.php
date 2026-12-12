<?php

namespace App\Modules\Stock\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A posted opening stock or stock count, read in the back office. Insert-only: written only by
 * App\Modules\Stock\CountPoster (STK-7, STK-10, Q-093).
 *
 * @property int $id
 * @property int $document_id
 * @property string $started_at
 * @property string $counted_at
 */
class StockCount extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'document_id' => 'integer',
            'started_at' => 'datetime',
            'counted_at' => 'datetime',
        ];
    }

    /**
     * Counts posted by documents of one doc_type: `opening_stock` or `stock_count`.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfKind(Builder $query, string $kind): Builder
    {
        return $query->whereIn('document_id', fn ($documents) => $documents->select('id')->from('documents')->where('doc_type', $kind));
    }
}

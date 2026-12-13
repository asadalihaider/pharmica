<?php

namespace App\Modules\Stock\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A product of the global catalog (core-tables.md section 3; CAT-1), read-only to the application
 * role. Listed on the products screen for activation (STK-7, Q-114).
 *
 * @property int $id
 * @property ?int $concept_id
 * @property string $brand_name
 * @property string $manufacturer
 * @property ?string $registration_number
 * @property bool $is_suspense
 */
class Product extends Model
{
    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'concept_id' => 'integer',
            'is_suspense' => 'boolean',
        ];
    }

    /** @return HasMany<Pack, $this> */
    public function packs(): HasMany
    {
        return $this->hasMany(Pack::class);
    }

    /** The catalog without the suspense product. @param Builder<Product> $query */
    public function scopeCatalog(Builder $query): void
    {
        $query->where('is_suspense', false);
    }
}

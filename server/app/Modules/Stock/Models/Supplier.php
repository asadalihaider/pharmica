<?php

namespace App\Modules\Stock\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * A supplier of the tenant (STK-6, core-tables.md section 17), kept by an owner or manager in the
 * back office.
 *
 * @property int $id
 * @property string $name
 */
class Supplier extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['name'];

    protected function casts(): array
    {
        return ['id' => 'integer'];
    }
}

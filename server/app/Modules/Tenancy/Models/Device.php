<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A counter device (core-tables.md section 2). */
class Device extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'tenant_id' => 'integer',
            'legal_entity_id' => 'integer',
            'branch_id' => 'integer',
            'current_install_epoch' => 'integer',
        ];
    }
}

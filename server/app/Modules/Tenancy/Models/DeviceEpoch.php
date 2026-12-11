<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One registration of a device; insert-only (core-tables.md section 2). */
class DeviceEpoch extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = ['device_id', 'install_epoch', 'public_key'];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'legal_entity_id' => 'integer',
            'branch_id' => 'integer',
            'device_id' => 'integer',
            'install_epoch' => 'integer',
        ];
    }
}

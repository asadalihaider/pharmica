<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A device's bearer token, stored as its SHA-256 only (Q-030). */
class DeviceToken extends Model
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
            'device_id' => 'integer',
            'install_epoch' => 'integer',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}

<?php

namespace App\Modules\Promotions\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * A promo code of the tenant (PRM-2, core-tables.md section 19), read by the back-office screen.
 * Codes are created and changed only through App\Modules\Promotions\PromoCodes.
 *
 * @property int $id
 * @property string $code
 * @property int $percent_off
 * @property int $cap_paisa
 * @property string $valid_from
 * @property string $valid_to
 * @property bool $active
 */
class PromoCode extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'percent_off' => 'integer',
            'cap_paisa' => 'integer',
            'active' => 'boolean',
        ];
    }
}

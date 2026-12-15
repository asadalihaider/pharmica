<?php

namespace App\Modules\Customers\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A customer of the tenant (ACC-1; core-tables.md `customers`, section 19a), read by the back
 * office's Customers screens. Customers are changed only through App\Modules\Customers\CustomerAdmin.
 *
 * @property int $id
 * @property string $name
 * @property ?string $phone
 * @property int $credit_limit_paisa
 * @property bool $is_suspense
 */
class Customer extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'credit_limit_paisa' => 'integer',
            'is_suspense' => 'boolean',
        ];
    }

    /**
     * The customers the back office lists: every one but the suspense customer, with the khata
     * balance as posted and the time of the latest sale (Q-158).
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public function scopeListed(Builder $query): Builder
    {
        return $query
            ->where('is_suspense', false)
            ->select('customers.*')
            ->selectSub('select coalesce((select b.balance_paisa from khata_balances b where b.customer_id = customers.id), 0)', 'balance_paisa')
            ->selectSub("select max(d.occurred_at) from documents d where d.customer_id = customers.id and d.doc_type = 'sale'", 'last_bill_at');
    }
}

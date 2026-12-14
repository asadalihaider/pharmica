<?php

namespace App\Modules\Stock;

use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * "Show on counter" per product for the acting user's branch (CAT-1; core-tables.md
 * tenant_products.pinned_at; Q-136). Owner or manager, inside the back-office request's tenant
 * transaction; tenant, legal entity and branch come from the user (TEN-3). A product with no row
 * in the branch gets one, not activated; activation and the trade price are never touched.
 */
final class CounterProducts
{
    public function __construct(private readonly ReceivingAccess $access) {}

    /** @throws AuthorizationException not an owner or manager */
    public function pin(int $productId, User $by): void
    {
        $scope = $this->access->authorize($by, 'change what shows on the counter');

        // Turned on again while pinned keeps the first pinned_at (first come, first served).
        $updated = DB::update(
            'update tenant_products set pinned_at = now() where branch_id = ? and product_id = ? and pinned_at is null',
            [$scope->branch_id, $productId],
        );
        if ($updated > 0 || DB::selectOne('select 1 from tenant_products where branch_id = ? and product_id = ?', [$scope->branch_id, $productId]) !== null) {
            return;
        }

        try {
            // A savepoint: if another request inserted the row meanwhile, it is updated instead.
            DB::transaction(fn () => DB::insert(
                'insert into tenant_products (tenant_id, legal_entity_id, branch_id, product_id, pinned_at) values (?, ?, ?, ?, now())',
                [$scope->tenant_id, $scope->legal_entity_id, $scope->branch_id, $productId],
            ));
        } catch (UniqueConstraintViolationException) {
            DB::update(
                'update tenant_products set pinned_at = coalesce(pinned_at, now()) where branch_id = ? and product_id = ?',
                [$scope->branch_id, $productId],
            );
        }
    }

    /** @throws AuthorizationException not an owner or manager */
    public function unpin(int $productId, User $by): void
    {
        $scope = $this->access->authorize($by, 'change what shows on the counter');

        DB::update(
            'update tenant_products set pinned_at = null where branch_id = ? and product_id = ? and pinned_at is not null',
            [$scope->branch_id, $productId],
        );
    }
}

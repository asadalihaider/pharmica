<?php

namespace App\Modules\Stock;

use Illuminate\Database\Connection;
use InvalidArgumentException;

/** Catalog checks shared by purchases and quick-receives (STK-1, STK-2). */
final class ReceivingCatalog
{
    /** The pack's base units; the pack must be one of the product's (STK-1). */
    public function packUnits(Connection $db, int $productId, int $packId): int
    {
        $pack = $db->selectOne('select pack_units from packs where id = ? and product_id = ?', [$packId, $productId]);

        if ($pack === null) {
            throw new InvalidArgumentException("Pack {$packId} is not a pack of product {$productId}.");
        }

        return (int) $pack->pack_units;
    }

    /**
     * A named batch must be this branch's batch of the same product (STK-2).
     *
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id
     */
    public function checkBatch(Connection $db, object $tenancy, int $productId, ?int $batchId): void
    {
        if ($batchId === null) {
            return;
        }

        $batch = $db->selectOne(
            'select id from batches where tenant_id = ? and branch_id = ? and id = ? and product_id = ?',
            [$tenancy->tenant_id, $tenancy->branch_id, $batchId, $productId],
        );

        if ($batch === null) {
            throw new InvalidArgumentException("Batch {$batchId} is not this branch's batch of product {$productId}.");
        }
    }
}

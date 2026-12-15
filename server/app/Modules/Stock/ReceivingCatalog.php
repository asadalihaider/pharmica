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
}

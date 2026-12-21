<?php

namespace App\Modules\Catalog;

use RuntimeException;

/** A new product's GTIN already belongs to a catalog pack: pick that product instead (Q-212). */
final class GtinInCatalog extends RuntimeException
{
    public function __construct(public readonly string $brandName)
    {
        parent::__construct("This GTIN is already {$brandName} in the catalog: pick it on the line.");
    }
}

<?php

namespace App\Modules\Stock\Data;

/** What a catalog import added (new products, and packs new or joined to existing products, Q-120), skipped (GTIN already in the catalog) and rejected (Q-113). */
final class CatalogImportResult
{
    /**
     * @param  array<int, string>  $rejected  line number in the file (header = 1) => why it is bad
     */
    public function __construct(
        public readonly int $products,
        public readonly int $packs,
        public readonly int $skipped,
        public readonly array $rejected,
    ) {}
}

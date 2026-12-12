<?php

namespace App\Modules\Stock\Data;

/** One counted product: saleable base units on the shelf (STK-7, STK-10). */
final readonly class StockCountLineData
{
    public function __construct(
        public int $productId,
        public int $countedUnits,
    ) {}
}

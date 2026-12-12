<?php

namespace App\Modules\Stock\Data;

use DateTimeInterface;

/**
 * An opening stock or stock count document as keyed (STK-7, STK-10, Q-093): its kind
 * (`opening_stock` or `stock_count`), when the count screen was opened, and its lines.
 */
final readonly class StockCountData
{
    public const KINDS = ['opening_stock', 'stock_count'];

    /** @param list<StockCountLineData> $lines */
    public function __construct(
        public string $kind,
        public DateTimeInterface $startedAt,
        public array $lines,
    ) {}
}

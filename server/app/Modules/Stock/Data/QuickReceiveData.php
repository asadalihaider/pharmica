<?php

namespace App\Modules\Stock\Data;

/** Stock put on the shelf before its invoice is keyed (STK-6). */
final readonly class QuickReceiveData
{
    /** @param list<QuickReceiveLineData> $lines */
    public function __construct(
        public int $supplierId,
        public array $lines,
    ) {}
}

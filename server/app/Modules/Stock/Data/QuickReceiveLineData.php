<?php

namespace App\Modules\Stock\Data;

/** One quick-receive line; the rate is chosen by the poster (STK-6). */
final readonly class QuickReceiveLineData
{
    public function __construct(
        public int $productId,
        public int $packId,
        public int $packs,
        public ?int $batchId = null,
    ) {}
}

<?php

namespace App\Modules\Stock\Data;

/**
 * One quick-receive line; the rate is chosen by the poster (STK-6). While the store records
 * batches at receiving, the MRP (for the product's largest pack) is required and the batch number
 * and expiry month (YYYY-MM) are optional, both or neither (Q-175).
 */
final readonly class QuickReceiveLineData
{
    public function __construct(
        public int $productId,
        public int $packId,
        public int $packs,
        public ?int $mrpPaisa = null,
        public ?string $batchNumber = null,
        public ?string $expiryMonth = null,
    ) {}
}

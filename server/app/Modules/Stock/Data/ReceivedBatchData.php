<?php

namespace App\Modules\Stock\Data;

/**
 * One batch row of a receiving line or a lot correction (STK-2, Q-175): packs of the line's pack,
 * and either "not printed" or a batch number, expiry month (YYYY-MM, meaning the end of that
 * month) and printed MRP for the product's largest pack (Q-061). $updateBatchMrp lets an existing
 * batch's MRP be changed to this one, recorded as a correction.
 */
final readonly class ReceivedBatchData
{
    public function __construct(
        public int $packs,
        public bool $notPrinted = false,
        public ?string $number = null,
        public ?string $expiryMonth = null,
        public ?int $mrpPaisa = null,
        public bool $updateBatchMrp = false,
    ) {}
}

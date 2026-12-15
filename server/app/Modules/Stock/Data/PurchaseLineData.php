<?php

namespace App\Modules\Stock\Data;

/**
 * One invoice line, the columns of supplier_invoice_lines (core-tables.md section 17). Amounts in
 * paisa; ratePaisa is the billed rate per pack. A line may name the quick-receive line it settles
 * (Q-095). While the store records batches at receiving, $batches splits billed plus bonus packs
 * over batch rows (Q-175); otherwise it is ignored.
 */
final readonly class PurchaseLineData
{
    /** @param list<ReceivedBatchData> $batches */
    public function __construct(
        public int $productId,
        public int $packId,
        public int $billedPacks,
        public int $bonusPacks,
        public int $ratePaisa,
        public int $discountPaisa,
        public int $taxPaisa,
        public ?int $quickReceiveLineId = null,
        public array $batches = [],
    ) {}
}

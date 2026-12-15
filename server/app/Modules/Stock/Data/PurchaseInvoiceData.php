<?php

namespace App\Modules\Stock\Data;

/** A supplier invoice as keyed in the back office (STK-6, Q-093, Q-096). */
final readonly class PurchaseInvoiceData
{
    /**
     * @param  string  $invoiceDate  Y-m-d
     * @param  list<PurchaseLineData>  $lines
     * @param  bool  $reissueConfirmed  the acting owner or manager confirms a re-issue of an invoice already posted (Q-096)
     * @param  bool  $warningsChecked  the user has checked the receiving warnings (Q-175)
     */
    public function __construct(
        public int $supplierId,
        public string $invoiceNumber,
        public string $invoiceDate,
        public array $lines,
        public bool $reissueConfirmed = false,
        public bool $warningsChecked = false,
    ) {}
}

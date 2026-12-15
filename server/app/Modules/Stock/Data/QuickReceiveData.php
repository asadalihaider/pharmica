<?php

namespace App\Modules\Stock\Data;

/** Stock put on the shelf before its invoice is keyed (STK-6). */
final readonly class QuickReceiveData
{
    /**
     * @param  list<QuickReceiveLineData>  $lines
     * @param  bool  $warningsChecked  the user has checked the receiving warnings (Q-175)
     */
    public function __construct(
        public int $supplierId,
        public array $lines,
        public bool $warningsChecked = false,
    ) {}
}

<?php

namespace App\Modules\Stock\Data;

/**
 * A return to a distributor (RET-4, Q-171): the supplier and one or more lines.
 */
final readonly class SupplierReturnData
{
    /** @param list<SupplierReturnLineData> $lines */
    public function __construct(
        public int $supplierId,
        public array $lines,
    ) {}
}

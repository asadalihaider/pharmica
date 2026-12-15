<?php

namespace App\Modules\Stock\Data;

/**
 * One line of a return to a distributor (RET-4, Q-171, Q-179): a reason (saleable, expired,
 * damaged or recalled), an optional batch, and either packs of a pack from saleable stock or a
 * whole quarantine lot (then pack and packs may be left out).
 */
final readonly class SupplierReturnLineData
{
    public function __construct(
        public int $productId,
        public string $reason,
        public ?int $packId = null,
        public ?int $packs = null,
        public ?int $batchId = null,
        public ?int $quarantineLotId = null,
    ) {}
}

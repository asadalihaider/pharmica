<?php

namespace App\Modules\Stock;

/**
 * The cost state of one product in one branch while a document posts (STK-3, STK-7, Q-092):
 * Q (the saleable balance), V (stock value, kept 0 while uncounted) and the rate pair used when
 * Q <= 0, and always for an uncounted product. Loaded and locked by CostLedger::lock. Only a
 * first count makes an uncounted product counted (STK-7); nothing makes it uncounted again.
 */
final class CostState
{
    public bool $changed = false;

    public function __construct(
        public readonly int $productId,
        public bool $counted,
        public int $quantity,
        public int $value,
        public ?int $rateAmount,
        public ?int $rateUnits,
    ) {}

    public function hasRate(): bool
    {
        return $this->rateAmount !== null && $this->rateUnits !== null;
    }
}

<?php

namespace App\Modules\Stock\Exceptions;

use RuntimeException;

/**
 * A product activation that is refused; nothing is written (STK-7, Q-114). Reasons:
 * unknown_product, pack_not_of_product, trade_price_required (null or negative), unknown_gtin (store
 * CSV).
 */
final class ActivationRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Activation refused: {$reason}.");
    }
}

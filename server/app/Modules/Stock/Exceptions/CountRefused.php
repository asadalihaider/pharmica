<?php

namespace App\Modules\Stock\Exceptions;

use RuntimeException;

/**
 * An opening stock or stock count document that is refused; nothing is written (STK-7, Q-104).
 * Reasons: product_already_counted (an opening stock line for a counted product).
 */
final class CountRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Count refused: {$reason}.");
    }
}

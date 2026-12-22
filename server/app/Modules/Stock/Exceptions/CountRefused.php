<?php

namespace App\Modules\Stock\Exceptions;

use RuntimeException;

/**
 * An opening stock or stock count document that is refused; nothing is written (STK-7, Q-104).
 * Reasons: product_already_counted (an opening stock line for a counted product),
 * product_without_cost (a first count of products with no trade price or receipt to value it at).
 */
final class CountRefused extends RuntimeException
{
    /** @param list<int> $productIds the products refused, for product_without_cost */
    public function __construct(public readonly string $reason, public readonly array $productIds = [])
    {
        parent::__construct("Count refused: {$reason}.");
    }
}

<?php

namespace App\Modules\Stock\Exceptions;

use RuntimeException;

/**
 * A purchase or quick-receive that is refused; nothing is written (STK-6, Q-095, Q-096).
 * Reasons: duplicate_invoice, short_of_quick_receive, quick_receive_line_settled, and
 * no_trade_price (a quick-receive of a product with no trade price and no catalog TP).
 */
final class ReceivingRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Receiving refused: {$reason}.");
    }
}

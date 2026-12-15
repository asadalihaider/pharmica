<?php

namespace App\Modules\Stock\Exceptions;

use RuntimeException;

/**
 * A purchase, quick-receive or lot correction that is refused; nothing is written (STK-6, Q-095,
 * Q-096, Q-175). Reasons: duplicate_invoice, short_of_quick_receive, quick_receive_line_settled,
 * no_trade_price (a quick-receive of a product with no trade price and no catalog TP), and from
 * slice 13a batches_missing, batch_split_mismatch, batch_incomplete, mrp_missing,
 * batch_mrp_differs, lot_replaced and warnings_unchecked ($details: the warning codes).
 */
final class ReceivingRefused extends RuntimeException
{
    /** @param list<string> $details */
    public function __construct(public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct("Receiving refused: {$reason}.".($details === [] ? '' : ' '.implode(', ', $details)));
    }
}

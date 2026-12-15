<?php

namespace App\Modules\Stock\Exceptions;

use RuntimeException;

/**
 * A return to a distributor, credit or cancel that is refused; nothing is written (RET-4, Q-179).
 * Reasons: over_on_hand, over_batch_delivered, lot_not_in_quarantine, line_closed,
 * over_open_units, part_of_lot, tax_unregistered, tax_over_credit.
 */
final class ReturnRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Return to distributor refused: {$reason}.");
    }
}

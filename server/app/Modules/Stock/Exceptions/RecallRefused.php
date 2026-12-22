<?php

namespace App\Modules\Stock\Exceptions;

use RuntimeException;

/**
 * A recall, pull, withdrawal or release that is refused; nothing is written (RX-5, Q-222 to Q-227).
 * Reasons: number_already_recalled (details: the numbers), over_on_hand, withdrawn, and
 * recall_stands (a quarantine lot is not released while its batch is recalled).
 */
final class RecallRefused extends RuntimeException
{
    /** @param list<string> $details */
    public function __construct(public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct("Recall refused: {$reason}.");
    }
}

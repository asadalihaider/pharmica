<?php

namespace App\Modules\Promotions\Exceptions;

use RuntimeException;

/**
 * A promo code change that is refused; nothing is written (PRM-2, Q-129). `field` names the input
 * at fault: code (bad_code, code_taken), percent_off, cap_paisa, valid_to (dates out of order) or
 * id (unknown_code).
 */
final class PromoCodeRefused extends RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}

<?php

namespace App\Modules\Customers\Exceptions;

use RuntimeException;

/**
 * A customer change that is refused; nothing is written (ACC-1, Q-158). `field` names the input at
 * fault: name, phone, credit_limit_paisa or id (no such customer).
 */
final class CustomerRefused extends RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}

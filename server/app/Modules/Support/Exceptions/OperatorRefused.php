<?php

namespace App\Modules\Support\Exceptions;

use RuntimeException;

/** An operator command refused for its `--staff` (Q-193, Q-197): unknown_staff, disabled_staff or not_super_admin. */
final class OperatorRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

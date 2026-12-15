<?php

namespace App\Modules\Users\Exceptions;

use RuntimeException;

/**
 * An approval that is refused; nothing is recorded (PRM-2, Q-162; sync-api.yaml POST /approvals):
 * 403 wrong_pin or not_permitted, 429 too_many_attempts.
 */
final class ApprovalRefused extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $error, string $message)
    {
        parent::__construct($message);
    }
}

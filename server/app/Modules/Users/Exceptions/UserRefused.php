<?php

namespace App\Modules\Users\Exceptions;

use RuntimeException;

/**
 * A user change that is refused; nothing is written (Q-111). Reasons: unknown_user (no such user
 * in the tenant), email_taken, bad_role, bad_pin, disabled_user (a PIN for a disabled user), own_account (a user disabling themselves or changing
 * their own role) and last_owner (the last enabled owner disabled or given another role) (Q-122).
 */
final class UserRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("User change refused: {$reason}.");
    }
}

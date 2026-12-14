<?php

namespace App\Modules\Users\Exceptions;

use RuntimeException;

/**
 * A change to a user's own name and photo that is refused; nothing is written (PRM-1, Q-131;
 * sync-api.yaml POST /users/profile): 403 wrong_pin, 422 photo_too_large, photo_not_square,
 * photo_not_image or name_invalid, 429 too_many_attempts.
 */
final class ProfileRefused extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $error, string $message)
    {
        parent::__construct($message);
    }
}

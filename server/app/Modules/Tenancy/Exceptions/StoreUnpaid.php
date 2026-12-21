<?php

namespace App\Modules\Tenancy\Exceptions;

use RuntimeException;

/** A new document refused because the store is unpaid (PRM-6, Q-219). */
final class StoreUnpaid extends RuntimeException
{
    public const MESSAGE = 'This store is unpaid: new entries are blocked. Viewing and export still work.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}

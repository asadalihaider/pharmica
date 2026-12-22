<?php

namespace App\Modules\Catalog\Exceptions;

use RuntimeException;

/** A classification worksheet with bad rows; nothing of it was imported (CAT-2; Q-228). */
final class WorksheetRefused extends RuntimeException
{
    /** @param array<int, string> $lines file line number => why it is refused */
    public function __construct(public readonly array $lines)
    {
        parent::__construct('The worksheet has bad rows; nothing was imported.');
    }
}

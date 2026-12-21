<?php

namespace App\Modules\Stock;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * How long a posting waits for a stock or cost row another transaction holds (STK-9, Q-196):
 * 2 seconds, for this transaction only. Stage 2 treats a timeout as temporary and retries the
 * same document later without counting it; the back office says "Busy, try again".
 */
final class LockTimeout
{
    public const SECONDS = 2;

    /** SQLSTATE lock_not_available. */
    public const SQLSTATE = '55P03';

    public static function set(Connection $db): void
    {
        $db->statement("set local lock_timeout = '".self::SECONDS."s'");
    }

    public static function caused(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if (($e instanceof QueryException || $e instanceof PDOException) && (string) ($e->errorInfo[0] ?? $e->getCode()) === self::SQLSTATE) {
                return true;
            }
        }

        return false;
    }
}

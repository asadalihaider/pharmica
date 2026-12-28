<?php

namespace App\Modules\Monitoring;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * A database error as it may be logged (SAF-5): its SQLSTATE, the statement with its placeholders
 * and where it happened. The message is left out, because PostgreSQL and Laravel put the row's
 * values in it, and those can be a patient's name or a whole signed sale.
 */
final class DatabaseErrors
{
    /** The database error in the exception or its causes, if any. */
    public static function in(Throwable $e): ?PDOException
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                return $cause;
            }
        }

        return null;
    }

    /** Whether it is a change refused under a read-only support grant (PRM-4, Q-187): not a fault. */
    public static function isReadOnly(Throwable $e): bool
    {
        return (self::in($e)?->errorInfo[0] ?? null) === '25006';
    }

    /** @return array{sqlstate: string, sql: ?string, at: list<string>} */
    public static function context(PDOException $e): array
    {
        $at = [$e->getFile().':'.$e->getLine()];
        foreach ($e->getTrace() as $frame) {
            if (isset($frame['file'], $frame['line']) && ! str_contains($frame['file'], '/vendor/')) {
                $at[] = $frame['file'].':'.$frame['line'];
            }
        }

        return [
            'sqlstate' => (string) ($e->errorInfo[0] ?? $e->getCode()),
            'sql' => $e instanceof QueryException ? $e->getSql() : null,
            'at' => array_slice($at, 0, 15),
        ];
    }
}

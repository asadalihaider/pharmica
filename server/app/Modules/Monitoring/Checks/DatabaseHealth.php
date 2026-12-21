<?php

namespace App\Modules\Monitoring\Checks;

use Illuminate\Support\Facades\DB;
use Throwable;

/** The app and owner roles each connect and answer `select 1` (REC-5, Q-207). */
final class DatabaseHealth implements Check
{
    private const CONNECTIONS = ['pgsql', 'pgsql_owner'];

    public function failures(): array
    {
        $failures = [];

        foreach (self::CONNECTIONS as $name) {
            try {
                DB::connection($name)->selectOne('select 1 as ok');
            } catch (Throwable $e) {
                $failures["database:{$name}"] = "Database: the {$name} connection fails: ".strtok($e->getMessage(), "\n");
            }
        }

        return $failures;
    }
}

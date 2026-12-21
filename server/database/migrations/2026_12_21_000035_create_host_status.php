<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 16a (core-tables.md 19g): `host_status`, one row per server with its disk use and the
 * latest backup and dump results (REC-1, REC-2, REC-5; Q-210). Global and without row-level
 * security: it holds no store data. The owner role writes it from `ops/report-host.sh` and the
 * backup scripts; the application role only reads it, for `monitor:check`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE host_status (
                host text PRIMARY KEY CHECK (host <> ''),
                reported_at timestamptz NOT NULL,
                disk_used_percent smallint CHECK (disk_used_percent BETWEEN 0 AND 100),
                last_backup_ok_at timestamptz,
                last_backup_failed_at timestamptz,
                last_dump_ok_at timestamptz,
                last_dump_failed_at timestamptz
            );

            REVOKE ALL ON host_status FROM PUBLIC;
            GRANT SELECT ON host_status TO pharmica_app;
        SQL);
    }
};

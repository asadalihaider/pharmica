<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner testing slice 12 (Q-163, Q-164; core-tables.md `tenants`, `branches`): the store's return
 * window, 1 to 90 days, default 90 (RET-1), and the branch code the owner may rename, 1 to 6
 * capital letters or digits (SYN-3). The application role may update only those two columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants ADD COLUMN return_window_days smallint NOT NULL DEFAULT 90
                CONSTRAINT tenants_return_window_days_range CHECK (return_window_days BETWEEN 1 AND 90);
            GRANT UPDATE (return_window_days) ON tenants TO pharmica_app;

            ALTER TABLE branches ADD CONSTRAINT branches_code_format CHECK (code ~ '^[A-Z0-9]{1,6}$');
            GRANT UPDATE (code) ON branches TO pharmica_app;
        SQL);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 21 (core-tables.md tenants, approvals, audit_events):
 * - `tenants.sell_through`, the owner's switch on the store screen (STK-5, Q-194);
 * - the `stock_override` approval action (STK-5, Q-194, Q-198);
 * - `audit_events.server_login`, the operating-system user that ran an operator command
 *   (PRM-4, AUD-1, Q-193, Q-197).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants ADD COLUMN sell_through boolean NOT NULL DEFAULT false;
            GRANT UPDATE (sell_through) ON tenants TO pharmica_app;

            ALTER TABLE approvals DROP CONSTRAINT approvals_action_check;
            ALTER TABLE approvals ADD CONSTRAINT approvals_action_check
                CHECK (action IN ('return_without_bill', 'void_bill', 'stock_override'));

            ALTER TABLE audit_events ADD COLUMN server_login text;
        SQL);
    }
};

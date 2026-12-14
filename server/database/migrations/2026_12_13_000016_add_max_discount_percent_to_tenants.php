<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 9, bill discount limit (PRM-2, Q-127, Q-132): tenants.max_discount_percent, a whole percent
 * from 0 to 100, default 0 (no discount at the counter until the owner sets a limit). The
 * application role changes it, with tax_profile, for the owner's store screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants
                ADD COLUMN max_discount_percent integer NOT NULL DEFAULT 0
                CONSTRAINT tenants_max_discount_percent_range CHECK (max_discount_percent BETWEEN 0 AND 100);

            GRANT UPDATE (max_discount_percent) ON tenants TO pharmica_app;
        SQL);
    }
};

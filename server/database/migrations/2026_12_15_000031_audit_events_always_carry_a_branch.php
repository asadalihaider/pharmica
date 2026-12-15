<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 15 (TEN-3, AUD-1; core-tables.md section 19f): every audit event carries a legal entity and
 * branch, the actor's or, with no user or device, the tenant's first branch. Forward repair of
 * 000030, which left them nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE audit_events ALTER COLUMN legal_entity_id SET NOT NULL;
            ALTER TABLE audit_events ALTER COLUMN branch_id SET NOT NULL;
        SQL);
    }
};

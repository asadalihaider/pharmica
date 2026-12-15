<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 15, Q-188 (AUD-1; core-tables.md section 19f `tenants.activity_summary`): the owner's
 * digest setting becomes Netrex's premium activity summary, off by default and set only by an
 * operator command. Every owner still gets the fingerprints weekly, whatever this is.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE UPDATE (audit_digest) ON tenants FROM pharmica_app;
            ALTER TABLE tenants RENAME COLUMN audit_digest TO activity_summary;
            ALTER TABLE tenants DROP CONSTRAINT tenants_audit_digest_check;
            UPDATE tenants SET activity_summary = 'off';
            ALTER TABLE tenants ALTER COLUMN activity_summary SET DEFAULT 'off';
            ALTER TABLE tenants ADD CONSTRAINT tenants_activity_summary_check
                CHECK (activity_summary IN ('off', 'daily', 'weekly'));
        SQL);
    }
};

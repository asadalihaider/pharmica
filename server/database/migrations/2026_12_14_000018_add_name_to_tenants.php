<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 9, store name (Q-146): tenants.name, the store's name as the POS shows it (top bar and
 * lock screen) and devices get it as `store_name` on every /sync/state response. Set by
 * tenants:create and changed by the owner on the store screen, so the application role may
 * update it. Existing stores start with their slug.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants ADD COLUMN name text;

            -- FORCE row-level security hides every row from the owner without a tenant set; lift
            -- it for the backfill only, in this same transaction.
            ALTER TABLE tenants NO FORCE ROW LEVEL SECURITY;
            UPDATE tenants SET name = slug;
            ALTER TABLE tenants FORCE ROW LEVEL SECURITY;

            ALTER TABLE tenants ALTER COLUMN name SET NOT NULL;
            ALTER TABLE tenants ADD CONSTRAINT tenants_name_not_blank CHECK (btrim(name) <> '');

            GRANT UPDATE (name) ON tenants TO pharmica_app;
        SQL);
    }
};

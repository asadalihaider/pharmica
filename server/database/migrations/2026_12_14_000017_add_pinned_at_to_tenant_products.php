<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 9, products shown on the counter (CAT-1; core-tables.md tenant_products; Q-136):
 * tenant_products.pinned_at, and change_xid set by the same trigger as on products (Q-054), so a
 * pin change is re-sent in an incremental /sync/state. The application role may insert a row and
 * update pinned_at; row-level security keeps both to the tenant in context.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenant_products ADD COLUMN pinned_at timestamptz;

            -- Existing rows take the migration's transaction ID; afterwards only the trigger sets it.
            ALTER TABLE tenant_products ADD COLUMN change_xid xid8 NOT NULL DEFAULT pg_current_xact_id();
            ALTER TABLE tenant_products ALTER COLUMN change_xid DROP DEFAULT;

            CREATE INDEX tenant_products_change_xid ON tenant_products (tenant_id, change_xid);

            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON tenant_products
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            GRANT INSERT ON tenant_products TO pharmica_app;
            GRANT UPDATE (pinned_at) ON tenant_products TO pharmica_app;
        SQL);
    }
};

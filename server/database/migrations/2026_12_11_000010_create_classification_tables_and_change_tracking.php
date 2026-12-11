<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * /sync/state change tracking (SYN-5; core-tables.md "Change tracking for /sync/state"; Q-054, Q-055):
 * rule_versions and concept_classifications as contracted (global, read-only to the application
 * role), and change_xid xid8, set by a trigger to pg_current_xact_id() on insert and update,
 * on every table /sync/state serves.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION set_change_xid() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp
                AS $$
                BEGIN
                    NEW.change_xid := pg_current_xact_id();
                    RETURN NEW;
                END
                $$;

            CREATE TABLE rule_versions (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                code text NOT NULL,
                name text NOT NULL,
                verified boolean NOT NULL,
                in_force_from date,
                change_xid xid8 NOT NULL,
                CONSTRAINT rule_versions_code_unique UNIQUE (code)
            );

            -- Exactly one rule version is in force at a time (Q-027).
            CREATE UNIQUE INDEX rule_versions_one_in_force ON rule_versions ((true)) WHERE in_force_from IS NOT NULL;

            CREATE TABLE concept_classifications (
                concept_id bigint NOT NULL REFERENCES concepts (id),
                rule_version_id bigint NOT NULL REFERENCES rule_versions (id),
                capture_level text NOT NULL CHECK (capture_level IN ('none', 'acknowledgement', 'prescription_reference', 'full_record')),
                controlled boolean NOT NULL,
                verified_by text NOT NULL,
                verified_at timestamptz NOT NULL,
                change_xid xid8 NOT NULL,
                PRIMARY KEY (concept_id, rule_version_id)
            );

            GRANT SELECT ON rule_versions, concept_classifications TO pharmica_app;

            -- Existing rows take the migration's transaction ID; afterwards only the trigger sets it.
            ALTER TABLE products ADD COLUMN change_xid xid8 NOT NULL DEFAULT pg_current_xact_id();
            ALTER TABLE products ALTER COLUMN change_xid DROP DEFAULT;
            ALTER TABLE packs ADD COLUMN change_xid xid8 NOT NULL DEFAULT pg_current_xact_id();
            ALTER TABLE packs ALTER COLUMN change_xid DROP DEFAULT;
            ALTER TABLE batches ADD COLUMN change_xid xid8 NOT NULL DEFAULT pg_current_xact_id();
            ALTER TABLE batches ALTER COLUMN change_xid DROP DEFAULT;
            ALTER TABLE stock_balances ADD COLUMN change_xid xid8 NOT NULL DEFAULT pg_current_xact_id();
            ALTER TABLE stock_balances ALTER COLUMN change_xid DROP DEFAULT;

            CREATE INDEX products_change_xid ON products (change_xid);
            CREATE INDEX packs_change_xid ON packs (change_xid);
            CREATE INDEX rule_versions_change_xid ON rule_versions (change_xid);
            CREATE INDEX concept_classifications_change_xid ON concept_classifications (change_xid);
            CREATE INDEX batches_change_xid ON batches (tenant_id, change_xid);
            CREATE INDEX stock_balances_change_xid ON stock_balances (tenant_id, change_xid);

            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON products
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON packs
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON batches
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON stock_balances
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON rule_versions
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON concept_classifications
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
        SQL);
    }
};

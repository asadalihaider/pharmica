<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 10, promo codes (PRM-2, Q-129, Q-150; core-tables.md section 19): created and changed by
 * an owner or manager in the back office, sent to devices in /sync/state `promo_codes` (change
 * tracking, SYN-5) and applied offline. The code text never changes and a code is never deleted:
 * the application role has no UPDATE on `code` and no DELETE; a code is retired by setting
 * `active` false.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE promo_codes (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                code text NOT NULL CONSTRAINT promo_codes_code_format CHECK (code ~ '^[A-Z0-9]{1,20}$'),
                percent_off integer NOT NULL CONSTRAINT promo_codes_percent_off_range CHECK (percent_off BETWEEN 1 AND 100),
                cap_paisa bigint NOT NULL CONSTRAINT promo_codes_cap_positive CHECK (cap_paisa > 0),
                valid_from date NOT NULL,
                valid_to date NOT NULL,
                active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT promo_codes_code_unique UNIQUE (tenant_id, code),
                CONSTRAINT promo_codes_dates CHECK (valid_to >= valid_from),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            CREATE INDEX promo_codes_change_xid ON promo_codes (tenant_id, change_xid);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON promo_codes
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            ALTER TABLE promo_codes ENABLE ROW LEVEL SECURITY;
            ALTER TABLE promo_codes FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON promo_codes
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            GRANT SELECT, INSERT ON promo_codes TO pharmica_app;
            GRANT UPDATE (percent_off, cap_paisa, valid_from, valid_to, active, updated_at) ON promo_codes TO pharmica_app;
        SQL);
    }
};

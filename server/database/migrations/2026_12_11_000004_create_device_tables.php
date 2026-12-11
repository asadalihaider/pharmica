<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * devices, device_epochs (core-tables.md section 2) and device_tokens (Q-030).
 * Enrolment and /devices/register are not part of this slice.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE devices (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                code text NOT NULL,
                current_install_epoch integer NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT devices_tenant_branch_code_unique UNIQUE (tenant_id, branch_id, code),
                CONSTRAINT devices_tenant_branch_id_unique UNIQUE (tenant_id, branch_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            -- One row per registration; insert-only for the application role.
            CREATE TABLE device_epochs (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                device_id bigint NOT NULL,
                install_epoch integer NOT NULL,
                public_key bytea NOT NULL CHECK (length(public_key) = 32),
                registered_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (tenant_id, device_id, install_epoch),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id)
            );

            -- Token format {tenant_id}.{32 random bytes, base64url}; only its SHA-256 is stored.
            -- The tenant prefix lets the key stay tenant_id-first (TEN-3, Q-030).
            CREATE TABLE device_tokens (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                device_id bigint NOT NULL,
                install_epoch integer NOT NULL,
                token_hash bytea NOT NULL CHECK (length(token_hash) = 32),
                created_at timestamptz NOT NULL DEFAULT now(),
                revoked_at timestamptz,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT device_tokens_tenant_hash_unique UNIQUE (tenant_id, token_hash),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, device_id, install_epoch) REFERENCES device_epochs (tenant_id, device_id, install_epoch)
            );

            ALTER TABLE devices ENABLE ROW LEVEL SECURITY;
            ALTER TABLE devices FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON devices
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE device_epochs ENABLE ROW LEVEL SECURITY;
            ALTER TABLE device_epochs FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON device_epochs
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE device_tokens ENABLE ROW LEVEL SECURITY;
            ALTER TABLE device_tokens FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON device_tokens
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            GRANT SELECT ON devices, device_tokens TO pharmica_app;
            GRANT SELECT, INSERT ON device_epochs TO pharmica_app;
        SQL);
    }
};

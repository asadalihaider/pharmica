<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 15 (AUD-1, PRM-1, PRM-4; Q-184 to Q-187; core-tables.md section 19f): the insert-only audit
 * log and its daily hash-chain windows, the owner's digest setting, permissions per role, Netrex
 * staff accounts (global) and the support grants owners give them, and the `support` role.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE audit_events (
                tenant_id bigint NOT NULL REFERENCES tenants (id),
                legal_entity_id bigint,
                branch_id bigint,
                id bigint GENERATED ALWAYS AS IDENTITY,
                occurred_at timestamptz NOT NULL DEFAULT now(),
                actor_user_id bigint,
                staff_user_id bigint,
                device_id bigint,
                action text NOT NULL,
                outcome text NOT NULL CHECK (outcome IN ('done', 'refused')),
                reason text,
                subject_type text,
                subject_id text,
                before jsonb,
                after jsonb,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );
            CREATE INDEX audit_events_occurred ON audit_events (tenant_id, occurred_at);

            CREATE TABLE audit_windows (
                tenant_id bigint NOT NULL REFERENCES tenants (id),
                window_date date NOT NULL,
                audit_count integer NOT NULL CHECK (audit_count >= 0),
                inbox_count integer NOT NULL CHECK (inbox_count >= 0),
                previous_sha256 bytea NOT NULL CHECK (length(previous_sha256) = 32),
                sha256 bytea NOT NULL CHECK (length(sha256) = 32),
                closed_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, window_date)
            );

            CREATE INDEX inbox_received ON inbox (tenant_id, received_at);

            ALTER TABLE tenants ADD COLUMN audit_digest text NOT NULL DEFAULT 'daily'
                CHECK (audit_digest IN ('daily', 'weekly', 'off'));
            GRANT UPDATE (audit_digest) ON tenants TO pharmica_app;

            CREATE TABLE role_permissions (
                tenant_id bigint NOT NULL REFERENCES tenants (id),
                role text NOT NULL CHECK (role IN ('manager', 'qp', 'cashier')),
                permission text NOT NULL,
                allowed boolean NOT NULL,
                updated_at timestamptz NOT NULL,
                updated_by_user_id bigint NOT NULL,
                PRIMARY KEY (tenant_id, role, permission),
                FOREIGN KEY (tenant_id, updated_by_user_id) REFERENCES users (tenant_id, id)
            );

            CREATE TABLE staff_users (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                email text NOT NULL UNIQUE,
                name text NOT NULL,
                password_hash text NOT NULL,
                role text NOT NULL CHECK (role IN ('support', 'super_admin')),
                disabled_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            GRANT SELECT ON staff_users TO pharmica_app;

            CREATE TABLE support_grants (
                tenant_id bigint NOT NULL REFERENCES tenants (id),
                id bigint GENERATED ALWAYS AS IDENTITY,
                granted_by_user_id bigint NOT NULL,
                granted_at timestamptz NOT NULL,
                ends_at timestamptz NOT NULL,
                allow_changes boolean NOT NULL,
                reason text,
                ended_at timestamptz,
                ended_by_user_id bigint,
                PRIMARY KEY (tenant_id, id),
                CHECK (ends_at > granted_at AND ends_at <= granted_at + interval '7 days'),
                CHECK ((ended_at IS NULL) = (ended_by_user_id IS NULL)),
                FOREIGN KEY (tenant_id, granted_by_user_id) REFERENCES users (tenant_id, id),
                FOREIGN KEY (tenant_id, ended_by_user_id) REFERENCES users (tenant_id, id)
            );

            -- The end of a grant is set once, from null; nothing else changes (Q-187).
            CREATE FUNCTION support_grants_end_once() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.ended_at IS NOT NULL THEN
                    RAISE EXCEPTION 'support grant % has already ended', OLD.id;
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER support_grants_end_once BEFORE UPDATE ON support_grants
                FOR EACH ROW EXECUTE FUNCTION support_grants_end_once();

            ALTER TABLE users DROP CONSTRAINT users_role_check;
            ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('owner', 'manager', 'qp', 'cashier', 'support'));
        SQL);

        $grants = [
            'audit_events' => 'SELECT, INSERT',
            'audit_windows' => 'SELECT, INSERT',
            'role_permissions' => 'SELECT, INSERT',
            'support_grants' => 'SELECT, INSERT',
        ];
        foreach ($grants as $table => $grant) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table}
                    USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                    WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));
                GRANT {$grant} ON {$table} TO pharmica_app;
            SQL);
        }

        DB::unprepared(<<<'SQL'
            GRANT UPDATE (allowed, updated_at, updated_by_user_id) ON role_permissions TO pharmica_app;
            GRANT UPDATE (ended_at, ended_by_user_id) ON support_grants TO pharmica_app;
        SQL);
    }
};

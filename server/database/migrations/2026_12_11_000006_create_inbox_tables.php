<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 1 and stage 2 status: inbox, document_postings, sync_conflicts
 * (core-tables.md sections 4-6; TXN-1, TXN-2; Q-011, Q-012), and list_tenant_ids()
 * for the scheduled sweeper and recompute (Q-036).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Insert-only: the exact bytes first sent (TXN-1, TXN-2).
            CREATE TABLE inbox (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                device_id bigint NOT NULL,
                doc_id uuid NOT NULL,
                doc_type text NOT NULL CHECK (doc_type IN ('sale')),
                schema_version integer NOT NULL,
                install_epoch integer NOT NULL,
                device_sequence bigint NOT NULL,
                raw_bytes bytea NOT NULL,
                signature bytea NOT NULL CHECK (length(signature) = 64),
                sha256 bytea NOT NULL CHECK (length(sha256) = 32),
                received_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT inbox_device_doc_unique UNIQUE (tenant_id, device_id, doc_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id)
            );

            -- Not unique: a fork can produce two rows for one sequence (SYN-7).
            CREATE INDEX inbox_device_sequence ON inbox (tenant_id, device_id, install_epoch, device_sequence);

            -- Stage 2 status, one row per inbox row; the inbox stays insert-only (Q-011).
            CREATE TABLE document_postings (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                inbox_id bigint NOT NULL,
                status text NOT NULL CHECK (status IN ('pending', 'posted', 'posted_flagged', 'review', 'held')),
                review_reason text CHECK (review_reason IN ('UNDECODABLE', 'ENVELOPE_MISMATCH', 'HELD_DEPENDENT', 'POSTING_FAILED')),
                attempts integer NOT NULL DEFAULT 0,
                posted_at timestamptz,
                PRIMARY KEY (tenant_id, inbox_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, inbox_id) REFERENCES inbox (tenant_id, id)
            );

            CREATE INDEX document_postings_pending ON document_postings (tenant_id, inbox_id) WHERE status = 'pending';

            -- Insert-only: same doc_id, different hash (TXN-2, Q-012).
            CREATE TABLE sync_conflicts (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                device_id bigint NOT NULL,
                doc_id uuid NOT NULL,
                existing_sha256 bytea NOT NULL CHECK (length(existing_sha256) = 32),
                new_sha256 bytea NOT NULL CHECK (length(new_sha256) = 32),
                new_raw_bytes bytea NOT NULL,
                received_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id)
            );

            ALTER TABLE inbox ENABLE ROW LEVEL SECURITY;
            ALTER TABLE inbox FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON inbox
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE document_postings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE document_postings FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON document_postings
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE sync_conflicts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sync_conflicts FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON sync_conflicts
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            GRANT SELECT, INSERT ON inbox, sync_conflicts TO pharmica_app;
            GRANT SELECT, INSERT, UPDATE ON document_postings TO pharmica_app;

            -- Scheduled jobs (sweeper, nightly recompute) list tenants before any tenant
            -- context exists, then run one tenant transaction each (TEN-2, Q-036).
            -- The owner's read policy on tenants comes from the tenants migration.
            CREATE FUNCTION list_tenant_ids() RETURNS SETOF bigint
                LANGUAGE sql STABLE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                AS $$ SELECT id FROM public.tenants ORDER BY id $$;

            REVOKE ALL ON FUNCTION list_tenant_ids() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION list_tenant_ids() TO pharmica_app;
        SQL);
    }
};

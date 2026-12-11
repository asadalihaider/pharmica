<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Device registration (SYN-3, SYN-7; core-tables.md enrolment_codes, find_enrolment,
 * lock_branch_for_device_code; Q-023, Q-024, Q-026, Q-050, Q-051, Q-056):
 * enrolment_codes, the two SECURITY DEFINER functions, and the grants the contracted
 * registration flow needs (new device, next epoch, new token, revoke the old epoch's token).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE enrolment_codes (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                code_hash bytea NOT NULL CHECK (length(code_hash) = 32),
                device_id bigint,
                created_by_user_id bigint NOT NULL,
                expires_at timestamptz NOT NULL,
                used_at timestamptz,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                -- A bound code always enrols into its device's own branch (SYN-3, Q-023).
                FOREIGN KEY (tenant_id, branch_id, device_id) REFERENCES devices (tenant_id, branch_id, id),
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );

            -- The single stated exception to tenant_id-first keys: the code is the lookup key
            -- used before the tenant is known (TEN-3, Q-026).
            CREATE UNIQUE INDEX enrolment_codes_code_hash_unique ON enrolment_codes (code_hash);

            ALTER TABLE enrolment_codes ENABLE ROW LEVEL SECURITY;
            ALTER TABLE enrolment_codes FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON enrolment_codes
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            -- find_enrolment runs as its owner (SECURITY DEFINER) before a tenant is known.
            -- FORCE applies row-level security to the owner too, so the owner gets a read-only
            -- policy on this table, as on tenants. The application role never runs as the owner.
            CREATE POLICY enrolment_lookup ON enrolment_codes FOR SELECT TO pharmica_owner USING (true);

            GRANT SELECT, INSERT ON enrolment_codes TO pharmica_app;
            GRANT UPDATE (used_at) ON enrolment_codes TO pharmica_app;

            -- Returns only (tenant_id, enrolment_code_id) for an unused, unexpired code (Q-024).
            CREATE FUNCTION find_enrolment(code_hash bytea)
                RETURNS TABLE (tenant_id bigint, enrolment_code_id bigint)
                LANGUAGE sql STABLE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                AS $$
                    SELECT e.tenant_id, e.id
                    FROM public.enrolment_codes e
                    WHERE e.code_hash = $1 AND e.used_at IS NULL AND e.expires_at > now()
                $$;

            REVOKE ALL ON FUNCTION find_enrolment(bytea) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION find_enrolment(bytea) TO pharmica_app;

            -- Locks the current tenant's branch row while a new device code is assigned,
            -- without an UPDATE grant on branches (Q-051, Q-056). Another tenant's branch,
            -- or one that does not exist, raises an error.
            CREATE FUNCTION lock_branch_for_device_code(p_branch_id bigint)
                RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                AS $$
                BEGIN
                    PERFORM 1 FROM public.branches b
                    WHERE b.tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint)
                      AND b.id = p_branch_id
                    FOR UPDATE;

                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'branch % not found for the current tenant', p_branch_id
                            USING ERRCODE = 'no_data_found';
                    END IF;
                END
                $$;

            REVOKE ALL ON FUNCTION lock_branch_for_device_code(bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION lock_branch_for_device_code(bigint) TO pharmica_app;

            -- Registration: an unbound code creates a device; a bound code moves it to the next
            -- epoch and revokes the previous epoch's token (Q-023, Q-024).
            GRANT INSERT ON devices TO pharmica_app;
            GRANT UPDATE (current_install_epoch) ON devices TO pharmica_app;
            GRANT INSERT ON device_tokens TO pharmica_app;
            GRANT UPDATE (revoked_at) ON device_tokens TO pharmica_app;
        SQL);
    }
};

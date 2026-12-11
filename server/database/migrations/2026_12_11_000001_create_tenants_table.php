<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * tenants and the slug lookup used before any tenant context exists
 * (TEN-1, TEN-2, TEN-4; core-tables.md section 2; Q-028).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE tenants (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                slug text NOT NULL CHECK (slug ~ '^[a-z0-9-]{3,30}$'),
                CONSTRAINT tenants_slug_unique UNIQUE (slug)
            );

            ALTER TABLE tenants ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tenants FORCE ROW LEVEL SECURITY;

            -- The application reads only its own tenant row (TEN-2: missing context fails closed).
            CREATE POLICY tenant_isolation ON tenants
                USING (id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            -- find_tenant_by_slug runs as its owner (SECURITY DEFINER) before a tenant is known.
            -- FORCE applies row-level security to the owner too, so the owner gets a read-only
            -- policy on this table alone. The application role never runs as the owner.
            CREATE POLICY slug_lookup ON tenants FOR SELECT TO pharmica_owner USING (true);

            GRANT SELECT ON tenants TO pharmica_app;

            -- Returns only the tenant ID for a slug, or null (Q-028).
            CREATE FUNCTION find_tenant_by_slug(p_slug text) RETURNS bigint
                LANGUAGE sql STABLE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                AS $$ SELECT id FROM public.tenants WHERE slug = p_slug $$;

            REVOKE ALL ON FUNCTION find_tenant_by_slug(text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION find_tenant_by_slug(text) TO pharmica_app;
        SQL);
    }
};

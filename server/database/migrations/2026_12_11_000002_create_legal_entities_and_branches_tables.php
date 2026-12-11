<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * legal_entities and branches (TEN-3, D8; core-tables.md section 2).
 * D8: one legal entity and one branch per pilot store; the columns exist from day one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE legal_entities (
                tenant_id bigint NOT NULL REFERENCES tenants (id),
                id bigint GENERATED ALWAYS AS IDENTITY,
                PRIMARY KEY (tenant_id, id)
            );

            CREATE TABLE branches (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                code text NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT branches_tenant_code_unique UNIQUE (tenant_id, code),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id)
            );

            ALTER TABLE legal_entities ENABLE ROW LEVEL SECURITY;
            ALTER TABLE legal_entities FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON legal_entities
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE branches ENABLE ROW LEVEL SECURITY;
            ALTER TABLE branches FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON branches
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            GRANT SELECT ON legal_entities, branches TO pharmica_app;
        SQL);
    }
};

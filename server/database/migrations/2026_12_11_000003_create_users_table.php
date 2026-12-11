<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Back-office users (TEN-2, TEN-3, TEN-4; Q-029).
 * branch_id is the user's home branch. Super admin and support wait for PRM-4.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE users (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                email text NOT NULL,
                password_hash text NOT NULL,
                role text NOT NULL CHECK (role IN ('owner', 'manager', 'qp', 'cashier')),
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT users_tenant_email_unique UNIQUE (tenant_id, email),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            ALTER TABLE users ENABLE ROW LEVEL SECURITY;
            ALTER TABLE users FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON users
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            GRANT SELECT ON users TO pharmica_app;
        SQL);
    }
};

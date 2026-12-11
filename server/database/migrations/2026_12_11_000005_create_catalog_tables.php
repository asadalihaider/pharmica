<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Minimal catalog for posting sales (core-tables.md section 3; Q-025).
 * Global tables (concepts, products, packs) are read-only to the application role.
 * rule_versions, concept_classifications and tenant_products wait for the slices that read them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE concepts (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                ingredients text NOT NULL,
                strength text NOT NULL,
                form text NOT NULL
            );

            CREATE TABLE products (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                concept_id bigint REFERENCES concepts (id),
                brand_name text NOT NULL,
                manufacturer text NOT NULL,
                registration_number text,
                is_suspense boolean NOT NULL DEFAULT false
            );

            -- Exactly one global suspense product for unknown product references (TXN-1).
            CREATE UNIQUE INDEX products_one_suspense ON products (is_suspense) WHERE is_suspense;
            INSERT INTO products (brand_name, manufacturer, is_suspense) VALUES ('Suspense product', 'Suspense', true);

            CREATE TABLE packs (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                product_id bigint NOT NULL REFERENCES products (id),
                gtin text,
                pack_units integer NOT NULL CHECK (pack_units > 0),
                conversion_version integer NOT NULL CHECK (conversion_version > 0),
                reference_mrp_paisa bigint NOT NULL,
                catalog_trade_price_paisa bigint
            );

            -- A conversion is never changed once used; a new conversion is a new row (STK-1).
            -- Stock movements do not record the pack, so no conversion may change at all.
            CREATE FUNCTION packs_conversion_immutable() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp
                AS $$
                BEGIN
                    IF NEW.pack_units IS DISTINCT FROM OLD.pack_units
                       OR NEW.conversion_version IS DISTINCT FROM OLD.conversion_version
                       OR NEW.product_id IS DISTINCT FROM OLD.product_id THEN
                        RAISE EXCEPTION 'pack conversions are never changed; add a pack row with the next conversion_version (STK-1)';
                    END IF;
                    RETURN NEW;
                END
                $$;

            CREATE TRIGGER packs_conversion_immutable BEFORE UPDATE ON packs
                FOR EACH ROW EXECUTE FUNCTION packs_conversion_immutable();

            GRANT SELECT ON concepts, products, packs TO pharmica_app;

            CREATE TABLE batches (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                product_id bigint NOT NULL REFERENCES products (id),
                number text NOT NULL,
                expiry date NOT NULL,
                printed_mrp_paisa bigint NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT batches_identity_unique UNIQUE (tenant_id, branch_id, product_id, number, expiry),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            CREATE TABLE customers (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                client_uuid uuid,
                name text NOT NULL,
                phone text,
                credit_limit_paisa bigint NOT NULL CHECK (credit_limit_paisa >= 0),
                is_suspense boolean NOT NULL DEFAULT false,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            CREATE UNIQUE INDEX customers_client_uuid_unique ON customers (tenant_id, client_uuid) WHERE client_uuid IS NOT NULL;
            -- One suspense customer per tenant, created with the tenant (TXN-1).
            CREATE UNIQUE INDEX customers_one_suspense ON customers (tenant_id) WHERE is_suspense;

            ALTER TABLE batches ENABLE ROW LEVEL SECURITY;
            ALTER TABLE batches FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON batches
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE customers ENABLE ROW LEVEL SECURITY;
            ALTER TABLE customers FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON customers
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            GRANT SELECT ON batches, customers TO pharmica_app;
        SQL);
    }
};

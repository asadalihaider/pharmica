<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 18 (core-tables.md 19h): the catalog linking queue and its functions (CAT-3; Q-211 to
 * Q-215). Global and without row-level security, with no grant to the application role: Netrex
 * works it through operator commands as the owner role, and the application reaches it only
 * through the SECURITY DEFINER functions, which read the tenant from `app.tenant_id` as the
 * policies do. The catalog's unlinked products already imported are queued as `import` rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE catalog_link_queue (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                kind text NOT NULL CHECK (kind IN ('product', 'provisional')),
                source text NOT NULL CHECK (source IN ('import', 'purchase_entry', 'sale')),
                product_id bigint REFERENCES products (id),
                scan_code text CHECK (scan_code <> ''),
                name text CHECK (name <> ''),
                client_uuid uuid,
                requested_tenant_id bigint,
                requested_branch_id bigint,
                requested_user_id bigint,
                requested_at timestamptz NOT NULL,
                due_at timestamptz NOT NULL,
                linked_at timestamptz,
                linked_by_staff_user_id bigint REFERENCES staff_users (id),
                CHECK (kind = 'provisional' OR (product_id IS NOT NULL AND scan_code IS NULL AND name IS NULL)),
                CHECK (kind = 'product' OR scan_code IS NOT NULL OR name IS NOT NULL)
            );

            CREATE UNIQUE INDEX catalog_link_queue_product ON catalog_link_queue (product_id) WHERE kind = 'product';
            CREATE UNIQUE INDEX catalog_link_queue_open_scan ON catalog_link_queue (scan_code)
                WHERE kind = 'provisional' AND linked_at IS NULL AND scan_code IS NOT NULL;
            CREATE UNIQUE INDEX catalog_link_queue_open_name ON catalog_link_queue (requested_tenant_id, lower(name))
                WHERE kind = 'provisional' AND linked_at IS NULL AND scan_code IS NULL;
            CREATE INDEX catalog_link_queue_open_due ON catalog_link_queue (due_at) WHERE linked_at IS NULL;

            REVOKE ALL ON catalog_link_queue FROM PUBLIC;

            -- Same day by 23:59 Asia/Karachi, or noon the next day for a request from 18:00 (Q-213).
            CREATE FUNCTION link_due_at(p_requested timestamptz)
                RETURNS timestamptz
                LANGUAGE sql STABLE
                SET search_path = pg_catalog, pg_temp
                AS $$
                    SELECT CASE
                        WHEN (p_requested AT TIME ZONE 'Asia/Karachi')::time >= time '18:00'
                            THEN (((p_requested AT TIME ZONE 'Asia/Karachi')::date + 1) + time '12:00') AT TIME ZONE 'Asia/Karachi'
                        ELSE ((p_requested AT TIME ZONE 'Asia/Karachi')::date + time '23:59') AT TIME ZONE 'Asia/Karachi'
                    END
                $$;
            REVOKE ALL ON FUNCTION link_due_at(timestamptz) FROM PUBLIC;

            -- A new product at purchase entry (Q-212).
            CREATE FUNCTION add_store_product(
                p_branch_id bigint, p_user_id bigint, p_brand_name text, p_manufacturer text,
                p_pack_units integer, p_pack_name text, p_gtin text, p_reference_mrp_paisa bigint
            )
                RETURNS TABLE (product_id bigint, pack_id bigint)
                LANGUAGE plpgsql SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                AS $$
                DECLARE
                    v_tenant bigint := NULLIF(current_setting('app.tenant_id', true), '')::bigint;
                    v_product bigint;
                    v_pack bigint;
                BEGIN
                    PERFORM 1 FROM public.branches b WHERE b.tenant_id = v_tenant AND b.id = p_branch_id;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'branch % not found for the current tenant', p_branch_id USING ERRCODE = 'no_data_found';
                    END IF;
                    PERFORM 1 FROM public.users u
                    WHERE u.tenant_id = v_tenant AND u.id = p_user_id AND u.role IN ('owner', 'manager') AND u.disabled_at IS NULL;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'user % is not an enabled owner or manager of the current tenant', p_user_id USING ERRCODE = 'no_data_found';
                    END IF;
                    IF p_gtin IS NOT NULL AND EXISTS (SELECT 1 FROM public.packs k WHERE k.gtin = p_gtin) THEN
                        RAISE EXCEPTION 'GTIN % is already in the catalog', p_gtin USING ERRCODE = 'unique_violation';
                    END IF;

                    INSERT INTO public.products (brand_name, manufacturer, is_suspense)
                    VALUES (p_brand_name, p_manufacturer, false) RETURNING id INTO v_product;
                    INSERT INTO public.packs (product_id, gtin, pack_units, conversion_version, reference_mrp_paisa, pack_name)
                    VALUES (v_product, p_gtin, p_pack_units, 1, p_reference_mrp_paisa, p_pack_name) RETURNING id INTO v_pack;
                    INSERT INTO public.catalog_link_queue (kind, source, product_id, requested_tenant_id, requested_branch_id, requested_user_id, requested_at, due_at)
                    VALUES ('product', 'purchase_entry', v_product, v_tenant, p_branch_id, p_user_id, now(), public.link_due_at(now()));

                    RETURN QUERY SELECT v_product, v_pack;
                END
                $$;
            REVOKE ALL ON FUNCTION add_store_product(bigint, bigint, text, text, integer, text, text, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION add_store_product(bigint, bigint, text, text, integer, text, text, bigint) TO pharmica_app;

            -- A provisional item sold, queued for linking (Q-215).
            CREATE FUNCTION queue_provisional_item(p_branch_id bigint, p_user_id bigint, p_client_uuid uuid, p_scan_code text, p_name text)
                RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                AS $$
                DECLARE
                    v_tenant bigint := NULLIF(current_setting('app.tenant_id', true), '')::bigint;
                BEGIN
                    PERFORM 1 FROM public.branches b WHERE b.tenant_id = v_tenant AND b.id = p_branch_id;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'branch % not found for the current tenant', p_branch_id USING ERRCODE = 'no_data_found';
                    END IF;

                    IF p_scan_code IS NOT NULL THEN
                        INSERT INTO public.catalog_link_queue (kind, source, scan_code, name, client_uuid, requested_tenant_id, requested_branch_id, requested_user_id, requested_at, due_at)
                        VALUES ('provisional', 'sale', p_scan_code, p_name, p_client_uuid, v_tenant, p_branch_id, p_user_id, now(), public.link_due_at(now()))
                        ON CONFLICT (scan_code) WHERE kind = 'provisional' AND linked_at IS NULL AND scan_code IS NOT NULL DO NOTHING;
                    ELSE
                        INSERT INTO public.catalog_link_queue (kind, source, name, client_uuid, requested_tenant_id, requested_branch_id, requested_user_id, requested_at, due_at)
                        VALUES ('provisional', 'sale', p_name, p_client_uuid, v_tenant, p_branch_id, p_user_id, now(), public.link_due_at(now()))
                        ON CONFLICT (requested_tenant_id, lower(name)) WHERE kind = 'provisional' AND linked_at IS NULL AND scan_code IS NULL DO NOTHING;
                    END IF;
                END
                $$;
            REVOKE ALL ON FUNCTION queue_provisional_item(bigint, bigint, uuid, text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION queue_provisional_item(bigint, bigint, uuid, text, text) TO pharmica_app;

            -- For monitor:check (Q-213).
            CREATE FUNCTION overdue_link_queue()
                RETURNS TABLE (overdue bigint, oldest_due_at timestamptz)
                LANGUAGE sql STABLE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                AS $$
                    SELECT count(*), min(q.due_at) FROM public.catalog_link_queue q
                    WHERE q.linked_at IS NULL AND q.due_at < now()
                $$;
            REVOKE ALL ON FUNCTION overdue_link_queue() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION overdue_link_queue() TO pharmica_app;

            -- The catalog's unlinked products already imported.
            INSERT INTO catalog_link_queue (kind, source, product_id, requested_at, due_at)
            SELECT 'product', 'import', p.id, now(), link_due_at(now())
            FROM products p WHERE p.concept_id IS NULL AND NOT p.is_suspense;
        SQL);
    }
};

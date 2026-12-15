<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 13a (STK-2, SAF-2; Q-174 to Q-176; core-tables.md section 19c, `tenants`, `devices`):
 * receipt lots and lot corrections, the store switch for batches at receiving, the devices' shell
 * version and price-fix mark, and the application role's INSERT and MRP UPDATE on `batches`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants ADD COLUMN batches_at_receiving boolean NOT NULL DEFAULT false;
            GRANT UPDATE (batches_at_receiving) ON tenants TO pharmica_app;

            ALTER TABLE devices ADD COLUMN shell_version text;
            ALTER TABLE devices ADD COLUMN shelf_mrp_since_xid xid8;
            GRANT UPDATE (shell_version, shelf_mrp_since_xid) ON devices TO pharmica_app;

            GRANT INSERT ON batches TO pharmica_app;
            GRANT UPDATE (printed_mrp_paisa) ON batches TO pharmica_app;

            CREATE TABLE lot_corrections (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                kind text NOT NULL CHECK (kind IN ('lot', 'batch_mrp', 'quick_receive_settled')),
                batch_id bigint,
                old_mrp_paisa bigint,
                new_mrp_paisa bigint,
                document_id bigint,
                user_id bigint NOT NULL,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );

            CREATE TABLE receipt_lots (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                batch_id bigint,
                not_printed boolean NOT NULL,
                printed_mrp_paisa bigint CHECK (printed_mrp_paisa >= 0),
                units_base_units bigint NOT NULL CHECK (units_base_units > 0),
                margin_pack_units integer NOT NULL CHECK (margin_pack_units > 0),
                received_at timestamptz NOT NULL,
                supplier_id bigint NOT NULL,
                quick_receive_line_id bigint,
                replaced_by_correction_id bigint,
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_id) REFERENCES suppliers (tenant_id, id),
                FOREIGN KEY (tenant_id, quick_receive_line_id) REFERENCES quick_receive_lines (tenant_id, id),
                FOREIGN KEY (tenant_id, replaced_by_correction_id) REFERENCES lot_corrections (tenant_id, id),
                CONSTRAINT receipt_lots_printed CHECK (
                    (not_printed AND batch_id IS NULL AND printed_mrp_paisa IS NULL)
                    OR (NOT not_printed AND printed_mrp_paisa IS NOT NULL)
                )
            );
            CREATE INDEX receipt_lots_product ON receipt_lots (tenant_id, branch_id, product_id, received_at);
            CREATE INDEX receipt_lots_batch ON receipt_lots (tenant_id, batch_id);
            CREATE INDEX receipt_lots_change_xid ON receipt_lots (tenant_id, change_xid);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON receipt_lots
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            -- A lot is replaced once, and nothing else about it ever changes (Q-175, TXN-3).
            CREATE FUNCTION receipt_lots_replace_once() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.replaced_by_correction_id IS NOT NULL OR NEW.replaced_by_correction_id IS NULL
                   OR (NEW.tenant_id, NEW.legal_entity_id, NEW.branch_id, NEW.id, NEW.document_id, NEW.product_id, NEW.batch_id,
                       NEW.not_printed, NEW.printed_mrp_paisa, NEW.units_base_units, NEW.margin_pack_units, NEW.received_at, NEW.supplier_id, NEW.quick_receive_line_id)
                      IS DISTINCT FROM
                      (OLD.tenant_id, OLD.legal_entity_id, OLD.branch_id, OLD.id, OLD.document_id, OLD.product_id, OLD.batch_id,
                       OLD.not_printed, OLD.printed_mrp_paisa, OLD.units_base_units, OLD.margin_pack_units, OLD.received_at, OLD.supplier_id, OLD.quick_receive_line_id) THEN
                    RAISE EXCEPTION 'a receipt lot is replaced once, and nothing else changes';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER receipt_lots_replace_once BEFORE UPDATE ON receipt_lots
                FOR EACH ROW EXECUTE FUNCTION receipt_lots_replace_once();
        SQL);

        foreach (['lot_corrections', 'receipt_lots'] as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table}
                    USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                    WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));
                GRANT SELECT, INSERT ON {$table} TO pharmica_app;
            SQL);
        }

        DB::unprepared('GRANT UPDATE (replaced_by_correction_id) ON receipt_lots TO pharmica_app;');
    }
};

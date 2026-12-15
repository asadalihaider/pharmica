<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 13b (RET-4, STK-2, STK-4; Q-171, Q-172, Q-174, Q-176 to Q-180; core-tables.md section
 * 19d): returns to a distributor with their credits and cancels, quarantine lots sent to a
 * distributor and back, and shelf-check marks.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE documents DROP CONSTRAINT documents_doc_type_check;
            ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check
                CHECK (doc_type IN ('sale', 'payout', 'shift_close', 'khata_payment', 'return', 'sale_void', 'sale_cancel',
                    'purchase', 'quick_receive', 'opening_stock', 'stock_count', 'quarantine_release', 'quarantine_write_off',
                    'supplier_return', 'supplier_return_credit', 'supplier_return_cancel'));

            -- A quarantine lot sent whole to a distributor, and back when the return is cancelled (Q-179).
            ALTER TABLE return_lines DROP CONSTRAINT return_lines_state_check;
            ALTER TABLE return_lines ADD CONSTRAINT return_lines_state_check
                CHECK (state IN ('quarantine', 'released', 'written_off', 'with_supplier'));
            CREATE OR REPLACE FUNCTION return_lines_resolve_once() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT ((OLD.state = 'quarantine' AND NEW.state <> 'quarantine')
                        OR (OLD.state = 'with_supplier' AND NEW.state = 'quarantine'))
                   OR (NEW.tenant_id, NEW.legal_entity_id, NEW.branch_id, NEW.id, NEW.document_id, NEW.line_id,
                       NEW.original_line_id, NEW.product_id, NEW.batch_id, NEW.quantity_base_units, NEW.cost_paisa)
                      IS DISTINCT FROM
                      (OLD.tenant_id, OLD.legal_entity_id, OLD.branch_id, OLD.id, OLD.document_id, OLD.line_id,
                       OLD.original_line_id, OLD.product_id, OLD.batch_id, OLD.quantity_base_units, OLD.cost_paisa) THEN
                    RAISE EXCEPTION 'a quarantine lot leaves quarantine once, or comes back from a distributor, and nothing else changes';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TABLE supplier_returns (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                supplier_id bigint NOT NULL,
                returned_at timestamptz NOT NULL,
                created_by_user_id bigint NOT NULL,
                PRIMARY KEY (tenant_id, id),
                UNIQUE (tenant_id, document_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_id) REFERENCES suppliers (tenant_id, id),
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );

            CREATE TABLE supplier_return_lines (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                supplier_return_id bigint NOT NULL,
                line_id uuid NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                pack_id bigint NOT NULL REFERENCES packs (id),
                units_base_units bigint NOT NULL CHECK (units_base_units > 0),
                reason text NOT NULL CHECK (reason IN ('saleable', 'expired', 'damaged', 'recalled')),
                batch_id bigint,
                from_state text NOT NULL CHECK (from_state IN ('saleable', 'quarantine')),
                quarantine_lot_id bigint,
                cost_paisa bigint NOT NULL CHECK (cost_paisa >= 0),
                PRIMARY KEY (tenant_id, id),
                UNIQUE (tenant_id, line_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_return_id) REFERENCES supplier_returns (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id),
                FOREIGN KEY (tenant_id, quarantine_lot_id) REFERENCES return_lines (tenant_id, id),
                CONSTRAINT supplier_return_lines_lot CHECK ((from_state = 'quarantine') = (quarantine_lot_id IS NOT NULL))
            );
            CREATE INDEX supplier_return_lines_return ON supplier_return_lines (tenant_id, supplier_return_id);
            CREATE INDEX supplier_return_lines_batch ON supplier_return_lines (tenant_id, batch_id) WHERE batch_id IS NOT NULL;

            CREATE TABLE supplier_return_settlements (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                supplier_return_line_id bigint NOT NULL,
                document_id bigint NOT NULL,
                kind text NOT NULL CHECK (kind IN ('credit', 'cancel')),
                units_base_units bigint NOT NULL CHECK (units_base_units > 0),
                cost_paisa bigint NOT NULL CHECK (cost_paisa >= 0),
                credit_paisa bigint CHECK (credit_paisa >= 0),
                tax_paisa bigint CHECK (tax_paisa >= 0),
                credit_note_number text,
                credit_note_date date,
                created_by_user_id bigint NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_return_line_id) REFERENCES supplier_return_lines (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id),
                CONSTRAINT supplier_return_settlements_credit CHECK (
                    (kind = 'credit' AND credit_paisa IS NOT NULL AND tax_paisa IS NOT NULL AND credit_note_number IS NOT NULL AND credit_note_date IS NOT NULL)
                    OR (kind = 'cancel' AND credit_paisa IS NULL AND tax_paisa IS NULL AND credit_note_number IS NULL AND credit_note_date IS NULL)
                )
            );
            CREATE INDEX supplier_return_settlements_line ON supplier_return_settlements (tenant_id, supplier_return_line_id);

            CREATE TABLE stock_marks (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                product_id bigint NOT NULL REFERENCES products (id),
                kind text NOT NULL CHECK (kind IN ('batch_gone', 'old_stock_gone', 'batch_seen')),
                batch_id bigint,
                units_seen bigint CHECK (units_seen > 0),
                margin_pack_units integer CHECK (margin_pack_units > 0),
                marked_at timestamptz NOT NULL,
                created_by_user_id bigint NOT NULL,
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id),
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id),
                CONSTRAINT stock_marks_kind CHECK (
                    (kind = 'old_stock_gone' AND batch_id IS NULL AND units_seen IS NULL AND margin_pack_units IS NULL)
                    OR (kind = 'batch_gone' AND batch_id IS NOT NULL AND units_seen IS NULL AND margin_pack_units IS NULL)
                    OR (kind = 'batch_seen' AND batch_id IS NOT NULL AND units_seen IS NOT NULL AND margin_pack_units IS NOT NULL)
                )
            );
            CREATE INDEX stock_marks_product ON stock_marks (tenant_id, branch_id, product_id, marked_at);
            CREATE INDEX stock_marks_change_xid ON stock_marks (tenant_id, change_xid);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON stock_marks
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
        SQL);

        foreach (['supplier_returns', 'supplier_return_lines', 'supplier_return_settlements', 'stock_marks'] as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table}
                    USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                    WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));
                GRANT SELECT, INSERT ON {$table} TO pharmica_app;
            SQL);
        }
    }
};

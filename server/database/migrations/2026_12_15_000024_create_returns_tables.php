<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 12, returns, exchanges, voids and cancellations (RET-1, RET-2, RET-3, PRM-2, SYN-6;
 * Q-162; core-tables.md sections 2, 4, 7, 15 and 19b; flags.md): the `return`, `sale_void` and
 * `sale_cancel` device documents and the quarantine back-office documents; `sale_bills` and
 * `sale_lines` (the store's bills for any counter, with returned quantities); `return_lines`
 * (quarantine lots); `approvals`; the offline refund cap; shift closing version 4; the flag
 * APPROVAL_MISSING and the posting fact WRITE_OFF.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE inbox DROP CONSTRAINT inbox_doc_type_check;
            ALTER TABLE inbox ADD CONSTRAINT inbox_doc_type_check
                CHECK (doc_type IN ('sale', 'payout', 'shift_close', 'khata_payment', 'return', 'sale_void', 'sale_cancel'));
            ALTER TABLE documents DROP CONSTRAINT documents_doc_type_check;
            ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check
                CHECK (doc_type IN ('sale', 'payout', 'shift_close', 'khata_payment', 'return', 'sale_void', 'sale_cancel',
                    'purchase', 'quick_receive', 'opening_stock', 'stock_count', 'quarantine_release', 'quarantine_write_off'));

            ALTER TABLE document_flags DROP CONSTRAINT document_flags_code_check;
            ALTER TABLE document_flags ADD CONSTRAINT document_flags_code_check CHECK (code IN (
                'SEQUENCE_GAP', 'UNKNOWN_PRODUCT', 'UNKNOWN_CUSTOMER', 'DUPLICATE_RECEIPT_NUMBER',
                'SEQUENCE_FORK', 'NEGATIVE_STOCK', 'STOCK_OVERRIDE', 'SELL_THROUGH',
                'EXPIRED_BATCH_SOLD_OFFLINE', 'RECALLED_BATCH_SOLD_OFFLINE', 'MRP_TOLERANCE_EXCEEDED',
                'MRP_EXCEEDED', 'CAPTURE_INCOMPLETE', 'TENDER_MISMATCH', 'CREDIT_LIMIT_EXCEEDED', 'NO_COST',
                'UNLINKED_PRODUCT', 'PROVISIONAL_ITEM', 'PROVISIONAL_NAME_ONLY', 'QUICK_RECEIVE_UNMATCHED',
                'LICENCE_RESTRICTION', 'DOUBLE_REFUND', 'WEAK_APPROVAL', 'SELF_APPROVAL', 'APPROVAL_MISSING',
                'LATE_SHIFT_CLOSE', 'LATE_DOCUMENT', 'LATE_REGISTER_ENTRY', 'REGISTER_DISCREPANCY', 'REGISTER_REISSUED'
            ));

            ALTER TABLE posting_facts DROP CONSTRAINT posting_facts_category_check;
            ALTER TABLE posting_facts ADD CONSTRAINT posting_facts_category_check CHECK (category IN (
                'COGS', 'COGS_REVERSAL', 'COST_VARIANCE', 'QUICK_RECEIVE_TRUE_UP', 'PURCHASE_RETURN_VARIANCE',
                'COUNT_VARIANCE', 'OPENING_BALANCE', 'INPUT_TAX', 'CASH_ROUNDING', 'WRITE_OFF'
            ));

            ALTER TABLE tenants ADD COLUMN offline_refund_cap_paisa bigint NOT NULL DEFAULT 500000
                CONSTRAINT tenants_offline_refund_cap_nonnegative CHECK (offline_refund_cap_paisa >= 0);
            GRANT UPDATE (offline_refund_cap_paisa) ON tenants TO pharmica_app;

            ALTER TABLE shift_closings ADD COLUMN return_count integer;
            ALTER TABLE shift_closings ADD COLUMN void_count integer;
            ALTER TABLE shift_closings ADD COLUMN cancel_count integer;
            ALTER TABLE shift_closings ADD COLUMN khata_refund_total_paisa bigint;

            CREATE TABLE sale_bills (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                doc_id uuid NOT NULL,
                device_id bigint NOT NULL,
                receipt_number text NOT NULL,
                occurred_at timestamptz NOT NULL,
                customer_id bigint,
                total_paisa bigint NOT NULL,
                udhaar_paisa bigint NOT NULL CHECK (udhaar_paisa >= 0),
                voided boolean NOT NULL DEFAULT false,
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT sale_bills_doc_id_unique UNIQUE (tenant_id, device_id, doc_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id)
            );
            CREATE INDEX sale_bills_doc_id ON sale_bills (tenant_id, doc_id);
            CREATE INDEX sale_bills_branch_occurred ON sale_bills (tenant_id, branch_id, occurred_at);
            CREATE INDEX sale_bills_change_xid ON sale_bills (tenant_id, change_xid);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON sale_bills
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            CREATE TABLE sale_lines (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                line_id uuid NOT NULL,
                sale_bill_id bigint NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                batch_id bigint,
                pack_units integer NOT NULL CHECK (pack_units >= 1),
                quantity_base_units bigint NOT NULL CHECK (quantity_base_units >= 1),
                paid_paisa bigint NOT NULL,
                cost_paisa bigint NOT NULL,
                returned_base_units bigint NOT NULL DEFAULT 0 CHECK (returned_base_units >= 0),
                returned_cost_paisa bigint NOT NULL DEFAULT 0,
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, sale_bill_id, line_id),
                FOREIGN KEY (tenant_id, sale_bill_id) REFERENCES sale_bills (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id)
            );
            CREATE INDEX sale_lines_change_xid ON sale_lines (tenant_id, change_xid);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON sale_lines
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            CREATE TABLE return_lines (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                line_id uuid NOT NULL,
                original_line_id uuid,
                product_id bigint NOT NULL REFERENCES products (id),
                batch_id bigint,
                quantity_base_units bigint NOT NULL CHECK (quantity_base_units >= 1),
                cost_paisa bigint NOT NULL,
                state text NOT NULL DEFAULT 'quarantine' CHECK (state IN ('quarantine', 'released', 'written_off')),
                resolved_document_id bigint,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, resolved_document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id),
                CONSTRAINT return_lines_resolved CHECK ((state = 'quarantine') = (resolved_document_id IS NULL))
            );
            CREATE INDEX return_lines_document ON return_lines (tenant_id, document_id);
            CREATE INDEX return_lines_quarantine ON return_lines (tenant_id, branch_id) WHERE state = 'quarantine';

            -- A lot leaves quarantine once, and nothing else about it ever changes (RET-1, TXN-3).
            CREATE FUNCTION return_lines_resolve_once() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.state <> 'quarantine' OR NEW.state = 'quarantine'
                   OR (NEW.tenant_id, NEW.legal_entity_id, NEW.branch_id, NEW.id, NEW.document_id, NEW.line_id,
                       NEW.original_line_id, NEW.product_id, NEW.batch_id, NEW.quantity_base_units, NEW.cost_paisa)
                      IS DISTINCT FROM
                      (OLD.tenant_id, OLD.legal_entity_id, OLD.branch_id, OLD.id, OLD.document_id, OLD.line_id,
                       OLD.original_line_id, OLD.product_id, OLD.batch_id, OLD.quantity_base_units, OLD.cost_paisa) THEN
                    RAISE EXCEPTION 'a quarantine lot is released or written off once, and nothing else changes';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER return_lines_resolve_once BEFORE UPDATE ON return_lines
                FOR EACH ROW EXECUTE FUNCTION return_lines_resolve_once();

            CREATE TABLE approvals (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id uuid NOT NULL,
                action text NOT NULL CHECK (action IN ('return_without_bill', 'void_bill')),
                device_id bigint NOT NULL,
                approver_user_id bigint NOT NULL,
                started_by_user_id bigint NOT NULL,
                created_at timestamptz NOT NULL,
                used_by_document_id bigint,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id),
                FOREIGN KEY (tenant_id, approver_user_id) REFERENCES users (tenant_id, id),
                FOREIGN KEY (tenant_id, used_by_document_id) REFERENCES documents (tenant_id, id)
            );
        SQL);

        foreach (['sale_bills', 'sale_lines', 'return_lines', 'approvals'] as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table}
                    USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                    WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));
                GRANT SELECT, INSERT ON {$table} TO pharmica_app;
            SQL);
        }

        DB::unprepared(<<<'SQL'
            GRANT UPDATE (voided) ON sale_bills TO pharmica_app;
            GRANT UPDATE (returned_base_units, returned_cost_paisa) ON sale_lines TO pharmica_app;
            GRANT UPDATE (state, resolved_document_id) ON return_lines TO pharmica_app;
            GRANT UPDATE (used_by_document_id) ON approvals TO pharmica_app;
        SQL);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 5a, costing and purchases (STK-3, STK-6, STK-7 uncounted costing, D10; Q-092 to Q-097, Q-101, Q-102;
 * core-tables.md sections 2, 3, 7, 16 and 17; flags.md): the tenant's tax profile;
 * tenant_products with the trade price as a pair (paisa for units); the cost state per product
 * and branch; suppliers, supplier invoices and quick-receives with their lines; the purchase and
 * quick_receive doc types; the INPUT_TAX posting-fact category; and the NO_COST flag (Q-101).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- D10, Q-094: purchase tax is cost (unregistered, the default) or input tax (registered).
            ALTER TABLE tenants ADD COLUMN tax_profile text NOT NULL DEFAULT 'unregistered'
                CHECK (tax_profile IN ('unregistered', 'registered'));

            -- flags.md amended by Q-101: NO_COST, a sale line whose product has no cost at all.
            ALTER TABLE document_flags DROP CONSTRAINT document_flags_code_check;
            ALTER TABLE document_flags ADD CONSTRAINT document_flags_code_check CHECK (code IN (
                'SEQUENCE_GAP', 'UNKNOWN_PRODUCT', 'UNKNOWN_CUSTOMER', 'DUPLICATE_RECEIPT_NUMBER',
                'SEQUENCE_FORK', 'NEGATIVE_STOCK', 'STOCK_OVERRIDE', 'SELL_THROUGH',
                'EXPIRED_BATCH_SOLD_OFFLINE', 'RECALLED_BATCH_SOLD_OFFLINE', 'MRP_TOLERANCE_EXCEEDED',
                'MRP_EXCEEDED', 'CAPTURE_INCOMPLETE', 'TENDER_MISMATCH', 'CREDIT_LIMIT_EXCEEDED', 'NO_COST',
                'UNLINKED_PRODUCT', 'PROVISIONAL_ITEM', 'PROVISIONAL_NAME_ONLY', 'QUICK_RECEIVE_UNMATCHED',
                'LICENCE_RESTRICTION', 'DOUBLE_REFUND', 'WEAK_APPROVAL', 'SELF_APPROVAL', 'LATE_SHIFT_CLOSE',
                'LATE_DOCUMENT', 'LATE_REGISTER_ENTRY', 'REGISTER_DISCREPANCY', 'REGISTER_REISSUED'
            ));

            -- Q-093: purchases and quick-receives are back-office documents.
            ALTER TABLE documents DROP CONSTRAINT documents_doc_type_check;
            ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check
                CHECK (doc_type IN ('sale', 'payout', 'shift_close', 'purchase', 'quick_receive'));

            -- flags.md amended by Q-094: INPUT_TAX.
            ALTER TABLE posting_facts DROP CONSTRAINT posting_facts_category_check;
            ALTER TABLE posting_facts ADD CONSTRAINT posting_facts_category_check CHECK (category IN (
                'COGS', 'COGS_REVERSAL', 'COST_VARIANCE', 'QUICK_RECEIVE_TRUE_UP', 'PURCHASE_RETURN_VARIANCE',
                'COUNT_VARIANCE', 'OPENING_BALANCE', 'INPUT_TAX', 'CASH_ROUNDING'
            ));

            -- A product in a branch: activation and the last trade price for one pack (STK-6, STK-7, Q-093).
            CREATE TABLE tenant_products (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                activated_at timestamptz,
                trade_price_paisa bigint,
                trade_price_units integer CHECK (trade_price_units > 0),
                PRIMARY KEY (tenant_id, branch_id, product_id),
                CHECK (activated_at IS NULL OR trade_price_paisa IS NOT NULL),
                CHECK ((trade_price_paisa IS NULL) = (trade_price_units IS NULL)),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            -- The cost state per product and branch; the quantity is the saleable stock_balances row
            -- (STK-3, STK-7, Q-092). No row: uncounted, at the activation trade price.
            CREATE TABLE product_costs (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                counted boolean NOT NULL DEFAULT false,
                value_paisa bigint NOT NULL,
                rate_amount_paisa bigint,
                rate_units bigint CHECK (rate_units > 0),
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, branch_id, product_id),
                CHECK ((rate_amount_paisa IS NULL) = (rate_units IS NULL)),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            CREATE INDEX product_costs_change_xid ON product_costs (tenant_id, change_xid);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON product_costs
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            CREATE TABLE suppliers (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                name text NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT suppliers_name_unique UNIQUE (tenant_id, name),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            CREATE TABLE quick_receives (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                supplier_id bigint NOT NULL,
                received_at timestamptz NOT NULL,
                unmatched_flagged_at timestamptz,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT quick_receives_document_unique UNIQUE (tenant_id, document_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_id) REFERENCES suppliers (tenant_id, id)
            );

            CREATE TABLE quick_receive_lines (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                quick_receive_id bigint NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                pack_id bigint NOT NULL REFERENCES packs (id),
                packs integer NOT NULL CHECK (packs > 0),
                rate_paisa bigint NOT NULL,
                batch_id bigint,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, quick_receive_id) REFERENCES quick_receives (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id)
            );

            CREATE TABLE supplier_invoices (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                supplier_id bigint NOT NULL,
                invoice_number text NOT NULL,
                invoice_date date NOT NULL,
                reissue_confirmed_by_user_id bigint,
                tax_profile text NOT NULL CHECK (tax_profile IN ('unregistered', 'registered')),
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT supplier_invoices_document_unique UNIQUE (tenant_id, document_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_id) REFERENCES suppliers (tenant_id, id),
                FOREIGN KEY (tenant_id, reissue_confirmed_by_user_id) REFERENCES users (tenant_id, id)
            );

            -- A duplicate (same supplier, number and date) is refused unless confirmed as a re-issue (Q-096).
            CREATE UNIQUE INDEX supplier_invoices_not_duplicate
                ON supplier_invoices (tenant_id, supplier_id, invoice_number, invoice_date)
                WHERE reissue_confirmed_by_user_id IS NULL;

            CREATE TABLE supplier_invoice_lines (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                supplier_invoice_id bigint NOT NULL,
                line_no integer NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                pack_id bigint NOT NULL REFERENCES packs (id),
                billed_packs integer NOT NULL CHECK (billed_packs > 0),
                bonus_packs integer NOT NULL CHECK (bonus_packs >= 0),
                rate_paisa bigint NOT NULL CHECK (rate_paisa >= 0),
                discount_paisa bigint NOT NULL CHECK (discount_paisa >= 0),
                tax_paisa bigint NOT NULL CHECK (tax_paisa >= 0),
                quick_receive_line_id bigint,
                batch_id bigint,
                PRIMARY KEY (tenant_id, supplier_invoice_id, line_no),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_invoice_id) REFERENCES supplier_invoices (tenant_id, id),
                FOREIGN KEY (tenant_id, quick_receive_line_id) REFERENCES quick_receive_lines (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id)
            );

            -- A quick-receive line is settled at most once (Q-095).
            CREATE UNIQUE INDEX supplier_invoice_lines_settles_once
                ON supplier_invoice_lines (tenant_id, quick_receive_line_id)
                WHERE quick_receive_line_id IS NOT NULL;

            ALTER TABLE tenant_products ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tenant_products FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON tenant_products
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE product_costs ENABLE ROW LEVEL SECURITY;
            ALTER TABLE product_costs FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON product_costs
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE suppliers ENABLE ROW LEVEL SECURITY;
            ALTER TABLE suppliers FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON suppliers
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE quick_receives ENABLE ROW LEVEL SECURITY;
            ALTER TABLE quick_receives FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON quick_receives
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE quick_receive_lines ENABLE ROW LEVEL SECURITY;
            ALTER TABLE quick_receive_lines FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON quick_receive_lines
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE supplier_invoices ENABLE ROW LEVEL SECURITY;
            ALTER TABLE supplier_invoices FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON supplier_invoices
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE supplier_invoice_lines ENABLE ROW LEVEL SECURITY;
            ALTER TABLE supplier_invoice_lines FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON supplier_invoice_lines
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            -- Each invoice line updates the trade price; a product first received on an invoice
            -- gets its row, not activated (Q-093).
            GRANT SELECT, INSERT ON tenant_products TO pharmica_app;
            GRANT UPDATE (trade_price_paisa, trade_price_units) ON tenant_products TO pharmica_app;
            -- The cost state is updated in place by posting, never deleted (Q-092).
            GRANT SELECT, INSERT, UPDATE ON product_costs TO pharmica_app;
            GRANT SELECT, INSERT ON suppliers TO pharmica_app;
            GRANT UPDATE (name) ON suppliers TO pharmica_app;
            -- Posted purchases and quick-receives are insert-only (TXN-3), except the 48-hour flag mark (Q-095).
            GRANT SELECT, INSERT ON supplier_invoices, supplier_invoice_lines, quick_receives, quick_receive_lines TO pharmica_app;
            GRANT UPDATE (unmatched_flagged_at) ON quick_receives TO pharmica_app;
        SQL);
    }
};

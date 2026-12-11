<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 6 (ACC-1, ACC-4, SYN-6; Q-063 to Q-069): the payout and shift_close doc types on
 * inbox and documents; the khata, cash and tender sub-ledgers and shift closings
 * (core-tables.md sections 12-15); posting_facts (section 11), first written for CASH_ROUNDING
 * (Q-068); and change_xid on customers and khata_balances for credit_limits in /sync/state
 * (Q-054, Q-066).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE inbox DROP CONSTRAINT inbox_doc_type_check;
            ALTER TABLE inbox ADD CONSTRAINT inbox_doc_type_check CHECK (doc_type IN ('sale', 'payout', 'shift_close'));
            ALTER TABLE documents DROP CONSTRAINT documents_doc_type_check;
            ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check CHECK (doc_type IN ('sale', 'payout', 'shift_close'));

            -- Insert-only: every amount derived at posting (STK-3, Q-006, Q-018).
            CREATE TABLE posting_facts (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                line_id uuid,
                product_id bigint REFERENCES products (id),
                category text NOT NULL CHECK (category IN (
                    'COGS', 'COGS_REVERSAL', 'COST_VARIANCE', 'QUICK_RECEIVE_TRUE_UP', 'PURCHASE_RETURN_VARIANCE',
                    'COUNT_VARIANCE', 'OPENING_BALANCE', 'CASH_ROUNDING'
                )),
                amount_paisa bigint NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id)
            );

            -- Insert-only khata sub-ledger. Signed: positive owed, negative paid (ACC-1, Q-065).
            CREATE TABLE khata_entries (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                customer_id bigint NOT NULL,
                document_id bigint NOT NULL,
                amount_paisa bigint NOT NULL CHECK (amount_paisa <> 0),
                occurred_at timestamptz NOT NULL,
                business_date date NOT NULL,
                posted_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id)
            );

            -- Projection of khata_entries per customer, updated in the same transaction (Q-065).
            -- Tenancy columns are those of the customer.
            CREATE TABLE khata_balances (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                customer_id bigint NOT NULL,
                balance_paisa bigint NOT NULL,
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, customer_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id)
            );

            -- Insert-only cash and tender sub-ledger; cash is method cash (ACC-1, ACC-4, Q-065).
            CREATE TABLE tender_entries (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                device_id bigint NOT NULL,
                shift_id uuid NOT NULL,
                method text NOT NULL CHECK (method IN ('cash', 'card', 'jazzcash', 'easypaisa', 'raast')),
                amount_paisa bigint NOT NULL CHECK (amount_paisa <> 0),
                reference text,
                occurred_at timestamptz NOT NULL,
                business_date date NOT NULL,
                posted_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id)
            );

            CREATE INDEX tender_entries_device_shift ON tender_entries (tenant_id, device_id, shift_id);

            -- Insert-only: the device's closing as sent; not recomputed until ACC-2 (SYN-6, Q-064).
            CREATE TABLE shift_closings (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                device_id bigint NOT NULL,
                shift_id uuid NOT NULL,
                cashier_user_id bigint NOT NULL,
                opened_at timestamptz NOT NULL,
                opening_float_paisa bigint NOT NULL,
                expected_cash_paisa bigint NOT NULL,
                counted_cash_paisa bigint NOT NULL,
                variance_paisa bigint NOT NULL,
                tender_totals jsonb NOT NULL,
                sale_count integer NOT NULL,
                payout_total_paisa bigint NOT NULL,
                refund_total_paisa bigint NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT shift_closings_document_unique UNIQUE (tenant_id, document_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id)
            );

            CREATE INDEX shift_closings_device_shift ON shift_closings (tenant_id, device_id, shift_id);

            ALTER TABLE posting_facts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE posting_facts FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON posting_facts
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE khata_entries ENABLE ROW LEVEL SECURITY;
            ALTER TABLE khata_entries FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON khata_entries
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE khata_balances ENABLE ROW LEVEL SECURITY;
            ALTER TABLE khata_balances FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON khata_balances
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE tender_entries ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tender_entries FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON tender_entries
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE shift_closings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE shift_closings FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON shift_closings
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            -- Posted sub-ledger rows are insert-only (TXN-3, ACC-1).
            GRANT SELECT, INSERT ON posting_facts, khata_entries, tender_entries, shift_closings TO pharmica_app;
            -- The balance projection is updated in place by posting, like stock_balances (Q-065).
            GRANT SELECT, INSERT, UPDATE ON khata_balances TO pharmica_app;

            -- credit_limits change tracking (SYN-5, Q-054, Q-066). Existing customers take the
            -- migration's transaction ID; afterwards only the trigger sets it.
            ALTER TABLE customers ADD COLUMN change_xid xid8 NOT NULL DEFAULT pg_current_xact_id();
            ALTER TABLE customers ALTER COLUMN change_xid DROP DEFAULT;

            CREATE INDEX customers_change_xid ON customers (tenant_id, change_xid);
            CREATE INDEX khata_balances_change_xid ON khata_balances (tenant_id, change_xid);

            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON customers
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON khata_balances
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
        SQL);
    }
};

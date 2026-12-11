<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Posted documents and what stage 2 writes with them in one transaction (TXN-5):
 * documents, stock_movements, stock_balances, document_flags
 * (core-tables.md sections 7-10; STK-1; Q-013, Q-018, Q-025).
 * posting_facts waits for slice 5, the first slice that derives an amount (STK-3).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE documents (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                doc_type text NOT NULL CHECK (doc_type IN ('sale')),
                source text NOT NULL CHECK (source IN ('device', 'back_office')),
                inbox_id bigint,
                created_by_user_id bigint,
                occurred_at timestamptz NOT NULL,
                business_date date NOT NULL,
                posted_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CHECK ((source = 'device') = (inbox_id IS NOT NULL)),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, inbox_id) REFERENCES inbox (tenant_id, id),
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );

            CREATE UNIQUE INDEX documents_inbox_unique ON documents (tenant_id, inbox_id) WHERE inbox_id IS NOT NULL;

            -- The source of truth for stock (STK-1). Signed: positive in, negative out.
            CREATE TABLE stock_movements (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                product_id bigint NOT NULL REFERENCES products (id),
                batch_id bigint,
                stock_state text NOT NULL CHECK (stock_state IN ('saleable', 'quarantine', 'with_supplier', 'written_off')),
                quantity_base_units bigint NOT NULL CHECK (quantity_base_units <> 0),
                document_id bigint NOT NULL,
                source_line_id uuid,
                occurred_at timestamptz NOT NULL,
                business_date date NOT NULL,
                posted_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id)
            );

            -- Projection of stock_movements, updated in the same transaction (STK-1, Q-013).
            CREATE TABLE stock_balances (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                stock_state text NOT NULL CHECK (stock_state IN ('saleable', 'quarantine', 'with_supplier', 'written_off')),
                quantity_base_units bigint NOT NULL,
                PRIMARY KEY (tenant_id, branch_id, product_id, stock_state),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            CREATE TABLE document_flags (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                line_id uuid,
                code text NOT NULL CHECK (code IN (
                    'SEQUENCE_GAP', 'UNKNOWN_PRODUCT', 'UNKNOWN_CUSTOMER', 'DUPLICATE_RECEIPT_NUMBER',
                    'SEQUENCE_FORK', 'NEGATIVE_STOCK', 'STOCK_OVERRIDE', 'SELL_THROUGH',
                    'EXPIRED_BATCH_SOLD_OFFLINE', 'RECALLED_BATCH_SOLD_OFFLINE', 'MRP_TOLERANCE_EXCEEDED',
                    'MRP_EXCEEDED', 'CAPTURE_INCOMPLETE', 'TENDER_MISMATCH', 'CREDIT_LIMIT_EXCEEDED',
                    'UNLINKED_PRODUCT', 'PROVISIONAL_ITEM', 'PROVISIONAL_NAME_ONLY', 'QUICK_RECEIVE_UNMATCHED',
                    'LICENCE_RESTRICTION', 'DOUBLE_REFUND', 'WEAK_APPROVAL', 'SELF_APPROVAL', 'LATE_DOCUMENT',
                    'LATE_REGISTER_ENTRY', 'REGISTER_DISCREPANCY', 'REGISTER_REISSUED'
                )),
                details jsonb,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id)
            );

            ALTER TABLE documents ENABLE ROW LEVEL SECURITY;
            ALTER TABLE documents FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON documents
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE stock_movements ENABLE ROW LEVEL SECURITY;
            ALTER TABLE stock_movements FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON stock_movements
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE stock_balances ENABLE ROW LEVEL SECURITY;
            ALTER TABLE stock_balances FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON stock_balances
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE document_flags ENABLE ROW LEVEL SECURITY;
            ALTER TABLE document_flags FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON document_flags
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            -- Posted documents, movements and flags are insert-only (TXN-3, STK-1).
            GRANT SELECT, INSERT ON documents, stock_movements, document_flags TO pharmica_app;
            -- The balance projection is updated in place by posting (STK-1).
            GRANT SELECT, INSERT, UPDATE ON stock_balances TO pharmica_app;
        SQL);
    }
};

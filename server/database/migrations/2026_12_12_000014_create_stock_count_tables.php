<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 5b, opening stock, progressive onboarding and counts (STK-7, STK-10; Q-093, Q-098, Q-104
 * to Q-107; core-tables.md sections 2, 7 and 18): the opening_stock and stock_count doc types,
 * devices.last_synced_at, and the insert-only count tables (counts, their lines, every device's
 * posted-through mark and the late-bill adjustments).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Q-093: opening stock and counts are back-office documents.
            ALTER TABLE documents DROP CONSTRAINT documents_doc_type_check;
            ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check
                CHECK (doc_type IN ('sale', 'payout', 'shift_close', 'purchase', 'quick_receive', 'opening_stock', 'stock_count'));

            -- STK-10, Q-106: server time of the device's latest push or /sync/state call.
            ALTER TABLE devices ADD COLUMN last_synced_at timestamptz;

            CREATE TABLE stock_counts (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                started_at timestamptz NOT NULL,
                counted_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, id),
                CONSTRAINT stock_counts_document_unique UNIQUE (tenant_id, document_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id)
            );

            CREATE TABLE stock_count_lines (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                stock_count_id bigint NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                counted_units bigint NOT NULL CHECK (counted_units >= 0),
                ledger_units bigint NOT NULL,
                first_count boolean NOT NULL,
                PRIMARY KEY (tenant_id, stock_count_id, product_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, stock_count_id) REFERENCES stock_counts (tenant_id, id)
            );

            -- A late bill looks up the counts of its product (Q-098).
            CREATE INDEX stock_count_lines_product ON stock_count_lines (tenant_id, branch_id, product_id);

            CREATE TABLE stock_count_marks (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                stock_count_id bigint NOT NULL,
                device_id bigint NOT NULL,
                install_epoch integer NOT NULL,
                posted_through_sequence bigint NOT NULL CHECK (posted_through_sequence >= 0),
                PRIMARY KEY (tenant_id, stock_count_id, device_id, install_epoch),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, stock_count_id) REFERENCES stock_counts (tenant_id, id),
                FOREIGN KEY (tenant_id, device_id, install_epoch) REFERENCES device_epochs (tenant_id, device_id, install_epoch)
            );

            CREATE TABLE stock_count_adjustments (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                stock_count_id bigint NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                sale_document_id bigint NOT NULL,
                line_id uuid NOT NULL,
                units bigint NOT NULL,
                amount_paisa bigint NOT NULL,
                PRIMARY KEY (tenant_id, sale_document_id, line_id, stock_count_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, stock_count_id) REFERENCES stock_counts (tenant_id, id),
                FOREIGN KEY (tenant_id, sale_document_id) REFERENCES documents (tenant_id, id)
            );

            ALTER TABLE stock_counts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE stock_counts FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON stock_counts
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE stock_count_lines ENABLE ROW LEVEL SECURITY;
            ALTER TABLE stock_count_lines FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON stock_count_lines
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE stock_count_marks ENABLE ROW LEVEL SECURITY;
            ALTER TABLE stock_count_marks FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON stock_count_marks
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE stock_count_adjustments ENABLE ROW LEVEL SECURITY;
            ALTER TABLE stock_count_adjustments FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON stock_count_adjustments
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            -- Posted counts are insert-only (TXN-3, Q-093).
            GRANT SELECT, INSERT ON stock_counts, stock_count_lines, stock_count_marks, stock_count_adjustments TO pharmica_app;
            GRANT UPDATE (last_synced_at) ON devices TO pharmica_app;
        SQL);
    }
};

<?php

use App\Modules\Ledger\SupplierLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 14 (ACC-1, ACC-2, ACC-5, D9; Q-177, Q-181 to Q-183; core-tables.md section 19e): closed
 * business days, payments to distributors, the distributor sub-ledger with its balances (back-filled
 * for purchases and credits posted before it), and reconciliation runs with their differences.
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
                    'supplier_return', 'supplier_return_credit', 'supplier_return_cancel', 'supplier_payment'));

            -- Daily reports and day closing read documents by branch and business date (ACC-5).
            CREATE INDEX documents_business_date ON documents (tenant_id, branch_id, business_date);

            CREATE TABLE business_days (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                business_date date NOT NULL,
                closed_at timestamptz NOT NULL,
                closed_by text NOT NULL CHECK (closed_by IN ('all_shifts_closed', 'timeout')),
                open_shifts jsonb NOT NULL,
                PRIMARY KEY (tenant_id, branch_id, business_date),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );

            CREATE TABLE supplier_payments (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                document_id bigint NOT NULL,
                supplier_id bigint NOT NULL,
                amount_paisa bigint NOT NULL CHECK (amount_paisa > 0),
                paid_on date NOT NULL,
                method text NOT NULL CHECK (method IN ('cash', 'bank', 'cheque')),
                reference text,
                created_by_user_id bigint NOT NULL,
                PRIMARY KEY (tenant_id, id),
                UNIQUE (tenant_id, document_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_id) REFERENCES suppliers (tenant_id, id),
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );

            CREATE TABLE supplier_entries (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                supplier_id bigint NOT NULL,
                document_id bigint NOT NULL,
                amount_paisa bigint NOT NULL CHECK (amount_paisa <> 0),
                occurred_at timestamptz NOT NULL,
                business_date date NOT NULL,
                posted_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_id) REFERENCES suppliers (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id)
            );
            CREATE INDEX supplier_entries_supplier ON supplier_entries (tenant_id, supplier_id, posted_at);
            CREATE INDEX supplier_entries_document ON supplier_entries (tenant_id, document_id);

            -- Projection of supplier_entries per supplier; tenancy columns are the supplier's.
            CREATE TABLE supplier_balances (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                supplier_id bigint NOT NULL,
                balance_paisa bigint NOT NULL,
                PRIMARY KEY (tenant_id, supplier_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, supplier_id) REFERENCES suppliers (tenant_id, id)
            );

            CREATE TABLE reconciliation_runs (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                started_at timestamptz NOT NULL,
                finished_at timestamptz NOT NULL,
                trigger text NOT NULL CHECK (trigger IN ('nightly', 'manual')),
                started_by_user_id bigint,
                difference_count integer NOT NULL CHECK (difference_count >= 0),
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, started_by_user_id) REFERENCES users (tenant_id, id),
                CONSTRAINT reconciliation_runs_started_by CHECK ((trigger = 'manual') = (started_by_user_id IS NOT NULL))
            );

            CREATE TABLE reconciliation_differences (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                run_id bigint NOT NULL,
                check_name text NOT NULL CHECK (check_name IN ('stock_quantity', 'stock_value', 'lots', 'khata', 'distributor', 'shift_closing')),
                subject text NOT NULL,
                expected text NOT NULL,
                found text NOT NULL,
                details jsonb NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, run_id) REFERENCES reconciliation_runs (tenant_id, id)
            );
            CREATE INDEX reconciliation_differences_run ON reconciliation_differences (tenant_id, run_id);
        SQL);

        $grants = [
            'business_days' => 'SELECT, INSERT',
            'supplier_payments' => 'SELECT, INSERT',
            'supplier_entries' => 'SELECT, INSERT',
            'supplier_balances' => 'SELECT, INSERT, UPDATE',
            'reconciliation_runs' => 'SELECT, INSERT',
            'reconciliation_differences' => 'SELECT, INSERT',
        ];
        foreach ($grants as $table => $grant) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table}
                    USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                    WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));
                GRANT {$grant} ON {$table} TO pharmica_app;
            SQL);
        }

        // Purchases and credits posted before this slice (Q-182).
        DB::unprepared(SupplierLedger::BACKFILL_SQL);
    }
};

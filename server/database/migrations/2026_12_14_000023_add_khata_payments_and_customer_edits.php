<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 11 (ACC-1, ACC-4, SYN-6; Q-158; core-tables.md sections 4, 7, 15 and 19a): the
 * `khata_payment` device document, the customer of a sale or khata payment on its documents row
 * (for the web Customers list's last bill), the khata payments of a version 3 shift closing, and
 * the back office's edits of a customer's name, phone and credit limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE inbox DROP CONSTRAINT inbox_doc_type_check;
            ALTER TABLE inbox ADD CONSTRAINT inbox_doc_type_check
                CHECK (doc_type IN ('sale', 'payout', 'shift_close', 'khata_payment'));
            ALTER TABLE documents DROP CONSTRAINT documents_doc_type_check;
            ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check
                CHECK (doc_type IN ('sale', 'payout', 'shift_close', 'khata_payment', 'purchase', 'quick_receive', 'opening_stock', 'stock_count'));

            ALTER TABLE documents ADD COLUMN customer_id bigint;
            ALTER TABLE documents ADD CONSTRAINT documents_customer_fk
                FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id);
            CREATE INDEX documents_customer_occurred ON documents (tenant_id, customer_id, occurred_at)
                WHERE customer_id IS NOT NULL;

            ALTER TABLE shift_closings ADD COLUMN khata_payment_count integer;
            ALTER TABLE shift_closings ADD COLUMN khata_payment_totals jsonb;

            GRANT UPDATE (name, phone, credit_limit_paisa) ON customers TO pharmica_app;
        SQL);
    }
};

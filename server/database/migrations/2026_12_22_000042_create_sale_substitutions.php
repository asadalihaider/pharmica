<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 24 (SAF-3, PRM-3; Q-252; core-tables.md section 19l): the substitutions a qualified person
 * confirmed at the counter, and the flag `SUBSTITUTE_NOT_CONFIRMED` (flags.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE sale_substitutions (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                document_id bigint NOT NULL,
                line_id uuid NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                requested_product_id bigint NOT NULL,
                confirmed_by_user_id bigint NOT NULL,
                dispensed_by_user_id bigint NOT NULL,
                PRIMARY KEY (tenant_id, document_id, line_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id)
            );
            ALTER TABLE sale_substitutions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sale_substitutions FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON sale_substitutions
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));
            GRANT SELECT, INSERT ON sale_substitutions TO pharmica_app;

            ALTER TABLE document_flags DROP CONSTRAINT document_flags_code_check;
            ALTER TABLE document_flags ADD CONSTRAINT document_flags_code_check CHECK (code IN (
                'SEQUENCE_GAP', 'UNKNOWN_PRODUCT', 'UNKNOWN_CUSTOMER', 'DUPLICATE_RECEIPT_NUMBER',
                'SEQUENCE_FORK', 'NEGATIVE_STOCK', 'STOCK_OVERRIDE', 'SELL_THROUGH',
                'EXPIRED_BATCH_SOLD_OFFLINE', 'RECALLED_BATCH_SOLD_OFFLINE', 'BATCH_NOT_CONFIRMED', 'MRP_TOLERANCE_EXCEEDED',
                'MRP_EXCEEDED', 'CAPTURE_INCOMPLETE', 'TENDER_MISMATCH', 'CREDIT_LIMIT_EXCEEDED', 'NO_COST',
                'UNLINKED_PRODUCT', 'PROVISIONAL_ITEM', 'PROVISIONAL_NAME_ONLY', 'QUICK_RECEIVE_UNMATCHED',
                'LICENCE_RESTRICTION', 'DOUBLE_REFUND', 'WEAK_APPROVAL', 'SELF_APPROVAL', 'APPROVAL_MISSING',
                'LATE_SHIFT_CLOSE', 'LATE_DOCUMENT', 'LATE_REGISTER_ENTRY', 'REGISTER_DISCREPANCY', 'REGISTER_REISSUED',
                'SUBSTITUTE_NOT_CONFIRMED'
            ));
        SQL);
    }
};

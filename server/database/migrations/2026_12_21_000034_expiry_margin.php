<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 22a (core-tables.md tenants): `tenants.expiry_margin_days`, the store's expiry margin, set
 * by the owner on the store screen and sent to counters (SAF-1, Q-190, Q-200); and the flag
 * `BATCH_NOT_CONFIRMED` (flags.md, Q-202).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants ADD COLUMN expiry_margin_days smallint NOT NULL DEFAULT 90
                CHECK (expiry_margin_days BETWEEN 0 AND 365);
            GRANT UPDATE (expiry_margin_days) ON tenants TO pharmica_app;

            ALTER TABLE document_flags DROP CONSTRAINT document_flags_code_check;
            ALTER TABLE document_flags ADD CONSTRAINT document_flags_code_check CHECK (code IN (
                'SEQUENCE_GAP', 'UNKNOWN_PRODUCT', 'UNKNOWN_CUSTOMER', 'DUPLICATE_RECEIPT_NUMBER',
                'SEQUENCE_FORK', 'NEGATIVE_STOCK', 'STOCK_OVERRIDE', 'SELL_THROUGH',
                'EXPIRED_BATCH_SOLD_OFFLINE', 'RECALLED_BATCH_SOLD_OFFLINE', 'BATCH_NOT_CONFIRMED', 'MRP_TOLERANCE_EXCEEDED',
                'MRP_EXCEEDED', 'CAPTURE_INCOMPLETE', 'TENDER_MISMATCH', 'CREDIT_LIMIT_EXCEEDED', 'NO_COST',
                'UNLINKED_PRODUCT', 'PROVISIONAL_ITEM', 'PROVISIONAL_NAME_ONLY', 'QUICK_RECEIVE_UNMATCHED',
                'LICENCE_RESTRICTION', 'DOUBLE_REFUND', 'WEAK_APPROVAL', 'SELF_APPROVAL', 'APPROVAL_MISSING',
                'LATE_SHIFT_CLOSE', 'LATE_DOCUMENT', 'LATE_REGISTER_ENTRY', 'REGISTER_DISCREPANCY', 'REGISTER_REISSUED'
            ));
        SQL);
    }
};

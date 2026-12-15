<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 12 (RET-1, Q-162; owner testing 2026-12-15): sales posted before the returns tables
 * existed get their `sale_bills` and `sale_lines` rows as SalePoster writes them, so any counter
 * can return against them. A bill: the sale document's receipt number, device, customer, total
 * and udhaar tenders. A line: its product and batch from the sale's saleable stock movement,
 * paid = line amount - discount, cost from its COGS fact. Sales that already have a bill are
 * left alone, so running it again adds nothing.
 */
return new class extends Migration
{
    private const TABLES = ['inbox', 'documents', 'stock_movements', 'posting_facts', 'sale_bills', 'sale_lines'];

    public function up(): void
    {
        // FORCE row-level security hides every row from the owner without a tenant set; lift it
        // for this migration only, in this same transaction, and put back what was there.
        $forced = array_map(
            fn (object $t) => $t->relname,
            DB::select('select relname from pg_class where relname = any (?::text[]) and relforcerowsecurity', ['{'.implode(',', self::TABLES).'}']),
        );
        foreach ($forced as $table) {
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        }

        DB::unprepared(<<<'SQL'
            CREATE TEMP TABLE backfill_sales ON COMMIT DROP AS
            SELECT d.tenant_id, d.legal_entity_id, d.branch_id, d.id AS document_id, i.doc_id, i.device_id,
                   d.occurred_at, d.customer_id, convert_from(i.raw_bytes, 'UTF8')::jsonb AS doc
              FROM documents d
              JOIN inbox i ON i.tenant_id = d.tenant_id AND i.id = d.inbox_id
             WHERE d.doc_type = 'sale'
               AND NOT EXISTS (SELECT 1 FROM sale_bills b WHERE b.tenant_id = d.tenant_id AND b.document_id = d.id);

            INSERT INTO sale_bills (tenant_id, legal_entity_id, branch_id, document_id, doc_id, device_id, receipt_number,
                                    occurred_at, customer_id, total_paisa, udhaar_paisa)
            SELECT s.tenant_id, s.legal_entity_id, s.branch_id, s.document_id, s.doc_id, s.device_id, s.doc ->> 'receipt_number',
                   s.occurred_at, s.customer_id, (s.doc -> 'body' ->> 'total_paisa')::bigint,
                   greatest(0, coalesce((SELECT sum((t ->> 'amount_paisa')::bigint)
                                           FROM jsonb_array_elements(s.doc -> 'body' -> 'tenders') t
                                          WHERE t ->> 'method' = 'udhaar'), 0))
              FROM backfill_sales s;

            INSERT INTO sale_lines (tenant_id, legal_entity_id, branch_id, line_id, sale_bill_id, product_id, batch_id,
                                    pack_units, quantity_base_units, paid_paisa, cost_paisa)
            SELECT s.tenant_id, s.legal_entity_id, s.branch_id, (l ->> 'line_id')::uuid, b.id, m.product_id, m.batch_id,
                   (l ->> 'pack_units')::integer, (l ->> 'quantity_base_units')::bigint,
                   (l ->> 'line_amount_paisa')::bigint - coalesce((l ->> 'discount_paisa')::bigint, 0),
                   coalesce((SELECT f.amount_paisa FROM posting_facts f
                              WHERE f.tenant_id = s.tenant_id AND f.document_id = s.document_id
                                AND f.line_id = (l ->> 'line_id')::uuid AND f.category = 'COGS'
                              ORDER BY f.id LIMIT 1), 0)
              FROM backfill_sales s
              JOIN sale_bills b ON b.tenant_id = s.tenant_id AND b.document_id = s.document_id
              CROSS JOIN LATERAL jsonb_array_elements(s.doc -> 'body' -> 'lines') l
              JOIN LATERAL (SELECT sm.product_id, sm.batch_id FROM stock_movements sm
                             WHERE sm.tenant_id = s.tenant_id AND sm.document_id = s.document_id
                               AND sm.source_line_id = (l ->> 'line_id')::uuid
                               AND sm.stock_state = 'saleable' AND sm.quantity_base_units < 0
                             ORDER BY sm.id LIMIT 1) m ON true;
        SQL);

        foreach ($forced as $table) {
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        }
    }
};

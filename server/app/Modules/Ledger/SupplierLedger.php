<?php

namespace App\Modules\Ledger;

use Illuminate\Database\Connection;

/**
 * The distributor sub-ledger (ACC-1, D9; Q-177, Q-182; core-tables.md section 19e): insert-only
 * supplier_entries, signed (positive owed to the distributor, negative paid or credited), and the
 * supplier_balances projection per supplier, updated in the posting transaction. The balance row
 * is locked by INSERT ... ON CONFLICT ... DO UPDATE and carries the tenancy columns of the supplier.
 *
 * A purchase adds what it bills, a distributor's credit takes off its credit note amount and a
 * payment takes off what was paid. A quick-receive writes nothing (its invoice does).
 */
final class SupplierLedger
{
    /**
     * Entries for purchases and distributor credits that have none, with their documents' dates,
     * then every balance recomputed from its entries. Run by the slice 14 migration as the owner,
     * tenant by tenant under row-level security; running it again adds nothing.
     */
    public const BACKFILL_SQL = <<<'SQL'
        DO $$
        DECLARE t record;
        BEGIN
            FOR t IN SELECT id FROM tenants LOOP
                PERFORM set_config('app.tenant_id', t.id::text, true);

                INSERT INTO supplier_entries (tenant_id, legal_entity_id, branch_id, supplier_id, document_id, amount_paisa, occurred_at, business_date, posted_at)
                SELECT d.tenant_id, d.legal_entity_id, d.branch_id, i.supplier_id, d.id, billed.amount, d.occurred_at, d.business_date, d.posted_at
                FROM supplier_invoices i
                JOIN documents d ON d.tenant_id = i.tenant_id AND d.id = i.document_id
                JOIN LATERAL (
                    SELECT sum(l.billed_packs::bigint * l.rate_paisa - l.discount_paisa + l.tax_paisa)::bigint AS amount
                    FROM supplier_invoice_lines l WHERE l.tenant_id = i.tenant_id AND l.supplier_invoice_id = i.id
                ) billed ON billed.amount <> 0
                WHERE i.tenant_id = t.id
                  AND NOT EXISTS (SELECT 1 FROM supplier_entries e WHERE e.tenant_id = d.tenant_id AND e.document_id = d.id)
                ORDER BY d.id;

                INSERT INTO supplier_entries (tenant_id, legal_entity_id, branch_id, supplier_id, document_id, amount_paisa, occurred_at, business_date, posted_at)
                SELECT d.tenant_id, d.legal_entity_id, d.branch_id, c.supplier_id, d.id, -c.amount, d.occurred_at, d.business_date, d.posted_at
                FROM (
                    SELECT s.tenant_id, s.document_id, min(r.supplier_id) AS supplier_id, sum(s.credit_paisa)::bigint AS amount
                    FROM supplier_return_settlements s
                    JOIN supplier_return_lines l ON l.tenant_id = s.tenant_id AND l.id = s.supplier_return_line_id
                    JOIN supplier_returns r ON r.tenant_id = l.tenant_id AND r.id = l.supplier_return_id
                    WHERE s.tenant_id = t.id AND s.kind = 'credit'
                    GROUP BY s.tenant_id, s.document_id
                ) c
                JOIN documents d ON d.tenant_id = c.tenant_id AND d.id = c.document_id
                WHERE c.amount <> 0
                  AND NOT EXISTS (SELECT 1 FROM supplier_entries e WHERE e.tenant_id = d.tenant_id AND e.document_id = d.id)
                ORDER BY d.id;

                INSERT INTO supplier_balances (tenant_id, legal_entity_id, branch_id, supplier_id, balance_paisa)
                SELECT s.tenant_id, s.legal_entity_id, s.branch_id, s.id, sum(e.amount_paisa)::bigint
                FROM supplier_entries e JOIN suppliers s ON s.tenant_id = e.tenant_id AND s.id = e.supplier_id
                WHERE e.tenant_id = t.id
                GROUP BY s.tenant_id, s.legal_entity_id, s.branch_id, s.id
                ON CONFLICT (tenant_id, supplier_id) DO UPDATE SET balance_paisa = excluded.balance_paisa;
            END LOOP;
        END
        $$;
        SQL;

    /**
     * Writes one entry and moves the supplier's balance. An amount of 0 writes nothing.
     *
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id of the document
     * @param  object  $document  id, occurred_at, business_date, posted_at
     */
    public function record(Connection $db, object $tenancy, object $document, int $supplierId, int $amount): void
    {
        if ($amount === 0) {
            return;
        }

        $db->insert(
            'insert into supplier_entries (tenant_id, legal_entity_id, branch_id, supplier_id, document_id, amount_paisa, occurred_at, business_date, posted_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $supplierId, $document->id, $amount,
                $document->occurred_at, $document->business_date, $document->posted_at,
            ],
        );

        $db->insert(
            'insert into supplier_balances (tenant_id, legal_entity_id, branch_id, supplier_id, balance_paisa)
             select tenant_id, legal_entity_id, branch_id, id, ? from suppliers where tenant_id = ? and id = ?
             on conflict (tenant_id, supplier_id) do update set balance_paisa = supplier_balances.balance_paisa + excluded.balance_paisa',
            [$amount, $tenancy->tenant_id, $supplierId],
        );
    }
}

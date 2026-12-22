<?php

namespace App\Modules\Returns;

use App\Modules\Posting\Jobs\PostDeviceDocuments;
use Illuminate\Database\Connection;

/**
 * The store's posted bills and their lines, for returns from any counter within 90 days (RET-1;
 * Q-162; core-tables.md section 19b `sale_bills`, `sale_lines`). Written in the posting
 * transaction of every sale and exchange; read and updated, under a row lock, by the posting of
 * returns, voids and cancellations.
 */
final class SaleBills
{
    /** doc_types that depend on their original sale (envelope.md, Q-162). */
    public const DEPENDENT_TYPES = ['return', 'sale_void', 'sale_cancel'];

    /**
     * Records a bill and its lines, then lets documents held on it post (TXN-1, Q-162).
     *
     * @param  object  $row  the inbox row (tenancy columns, device_id, doc_id, receipt number via $document)
     * @param  object  $documentRow  id, occurred_at
     * @param  list<array{line_id: string, product_id: int, batch_id: ?int, pack_units: int, quantity_base_units: int, paid_paisa: int, cost_paisa: int}>  $lines
     */
    public function record(Connection $db, object $row, object $document, object $documentRow, ?int $customerId, int $totalPaisa, int $udhaarPaisa, array $lines): void
    {
        $bill = $db->selectOne(
            'insert into sale_bills (tenant_id, legal_entity_id, branch_id, document_id, doc_id, device_id, receipt_number, occurred_at, customer_id, total_paisa, udhaar_paisa)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
            [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $document->doc_id, $row->device_id,
                $document->receipt_number, $documentRow->occurred_at, $customerId, $totalPaisa, max(0, $udhaarPaisa)],
        );

        foreach ($lines as $line) {
            $db->insert(
                'insert into sale_lines (tenant_id, legal_entity_id, branch_id, line_id, sale_bill_id, product_id, batch_id, pack_units, quantity_base_units, paid_paisa, cost_paisa)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $line['line_id'], $bill->id, $line['product_id'], $line['batch_id'],
                    $line['pack_units'], $line['quantity_base_units'], $line['paid_paisa'], $line['cost_paisa']],
            );
        }

        $this->releaseHeld($db, (int) $row->tenant_id, $document->doc_id);
    }

    /**
     * The bill of a posted sale or exchange, locked; null while it is not posted. A doc_id is
     * unique per device only (TXN-2): two bills with it resolve by receipt number, else the first.
     */
    public function lock(Connection $db, object $original): ?object
    {
        return $db->selectOne(
            'select * from sale_bills where doc_id = ? order by (receipt_number = ?) desc, id limit 1 for update',
            [$original->sale_doc_id, $original->receipt_number],
        );
    }

    /** A line of the bill, locked; null when the bill has no such line. */
    public function line(Connection $db, object $bill, string $lineId): ?object
    {
        return $db->selectOne('select * from sale_lines where sale_bill_id = ? and line_id = ? for update', [$bill->id, $lineId]);
    }

    /** @return list<object> the bill's lines, locked, in line_id order */
    public function lines(Connection $db, object $bill): array
    {
        return $db->select('select * from sale_lines where sale_bill_id = ? order by line_id for update', [$bill->id]);
    }

    /**
     * Takes $units off a line: its cost share is floor(cost x units / quantity), or the rest of the
     * line's cost when the line is now fully returned (RET-1). Over the sold quantity the units
     * still count and the caller flags DOUBLE_REFUND.
     *
     * @return array{cost: int, over: bool}
     */
    public function take(Connection $db, object $line, int $units): array
    {
        $returned = (int) $line->returned_base_units + $units;
        $quantity = (int) $line->quantity_base_units;
        $remaining = (int) $line->cost_paisa - (int) $line->returned_cost_paisa;

        $cost = $returned >= $quantity
            ? max(0, $remaining)
            : min(max(0, $remaining), intdiv((int) $line->cost_paisa * $units, $quantity));

        $db->update(
            'update sale_lines set returned_base_units = ?, returned_cost_paisa = returned_cost_paisa + ? where tenant_id = ? and sale_bill_id = ? and line_id = ?',
            [$returned, $cost, $line->tenant_id, $line->sale_bill_id, $line->line_id],
        );
        $line->returned_base_units = $returned;
        $line->returned_cost_paisa = (int) $line->returned_cost_paisa + $cost;

        return ['cost' => $cost, 'over' => $returned > $quantity];
    }

    public function markVoided(Connection $db, object $bill): void
    {
        $db->update('update sale_bills set voided = true where tenant_id = ? and id = ?', [$bill->tenant_id, $bill->id]);
    }

    /**
     * Whether the sale is under review: a document depending on it is held with HELD_DEPENDENT
     * rather than plainly held (flags.md, TXN-1).
     */
    public function underReview(Connection $db, string $saleDocId): bool
    {
        return $db->selectOne(
            "select exists (select 1 from inbox i join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
             where i.doc_id = ? and p.status = 'review') as e",
            [$saleDocId],
        )->e;
    }

    /**
     * Held documents of the tenant that name this sale go back to pending and their device's
     * stream is queued (after commit) to post them, out of order (Q-162).
     */
    private function releaseHeld(Connection $db, int $tenantId, string $saleDocId): void
    {
        $held = $db->select(
            "select i.id, i.device_id, i.install_epoch, signed_document(i.id)::text as raw
             from inbox i join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
             where p.status = 'held' and i.doc_type in ('return', 'sale_void', 'sale_cancel')",
        );

        foreach ($held as $row) {
            $document = json_decode((string) $row->raw, false);
            if (($document->body->original->sale_doc_id ?? null) !== $saleDocId) {
                continue;
            }

            $db->update(
                "update document_postings set status = 'pending', review_reason = null where inbox_id = ? and status = 'held'",
                [$row->id],
            );
            PostDeviceDocuments::dispatch($tenantId, (int) $row->device_id, (int) $row->install_epoch);
        }
    }
}

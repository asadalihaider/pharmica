<?php

namespace App\Modules\Ledger;

use Illuminate\Database\Connection;

/**
 * The cash and tender sub-ledger (ACC-1, ACC-4; core-tables.md section 14; Q-065): insert-only
 * tender_entries, cash being method cash. Signed: positive into the till or account, negative
 * out. Written in the posting transaction of its document (TXN-5).
 */
final class TenderLedger
{
    /**
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id
     * @param  object  $document  id, occurred_at, business_date, posted_at
     * @param  list<array{method: string, amount_paisa: int, reference: ?string}>  $entries
     */
    public function record(Connection $db, object $tenancy, object $document, int $deviceId, string $shiftId, array $entries): void
    {
        foreach ($entries as $e) {
            $db->insert(
                'insert into tender_entries (tenant_id, legal_entity_id, branch_id, document_id, device_id, shift_id, method,
                                             amount_paisa, reference, occurred_at, business_date, posted_at)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $document->id, $deviceId, $shiftId,
                    $e['method'], $e['amount_paisa'], $e['reference'], $document->occurred_at, $document->business_date, $document->posted_at,
                ],
            );
        }
    }
}

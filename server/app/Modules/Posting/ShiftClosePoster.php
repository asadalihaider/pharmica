<?php

namespace App\Modules\Posting;

use Illuminate\Database\Connection;

/**
 * Posts one decoded shift closing inside the caller's transaction (SYN-6; shift_close.schema.json;
 * core-tables.md section 15; Q-064, Q-067): its documents row and one shift_closings row exactly
 * as the device computed it. The server does not recompute or check the figures; reconciliation
 * against the sub-ledgers is ACC-2's job. A closing moves no money and no stock.
 */
final class ShiftClosePoster
{
    public function __construct(private readonly PostingRecorder $recorder) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, id, device_id, clear-text fields)
     * @param  object  $document  the decoded shift closing
     * @param  array{missing_from: int, missing_to: int}|null  $gap  a sequence gap posted past (Q-035)
     * @return string the new document_postings status
     */
    public function post(Connection $db, object $row, object $document, ?array $gap): string
    {
        $documentRow = $this->recorder->createDocument($db, $row, $document);
        $body = $document->body;

        $db->insert(
            'insert into shift_closings (tenant_id, legal_entity_id, branch_id, document_id, device_id, shift_id, cashier_user_id,
                                         opened_at, opening_float_paisa, expected_cash_paisa, counted_cash_paisa, variance_paisa,
                                         tender_totals, sale_count, payout_total_paisa, refund_total_paisa)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?)',
            [
                $row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $row->device_id, $document->shift_id,
                $body->cashier_user_id, PostingRecorder::utc($body->opened_at), $body->opening_float_paisa, $body->expected_cash_paisa,
                $body->counted_cash_paisa, $body->variance_paisa, json_encode($body->tender_totals, JSON_THROW_ON_ERROR),
                $body->sale_count, $body->payout_total_paisa, $body->refund_total_paisa,
            ],
        );

        return $this->recorder->finish($db, $row, $documentRow, $this->recorder->gapFlags($gap));
    }
}

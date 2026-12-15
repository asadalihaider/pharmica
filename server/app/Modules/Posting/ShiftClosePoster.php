<?php

namespace App\Modules\Posting;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;

/**
 * Posts one decoded shift closing inside the caller's transaction (SYN-6; shift_close.schema.json;
 * core-tables.md section 15; Q-064, Q-067): its documents row and one shift_closings row exactly
 * as the device computed it. The server does not recompute or check the figures; reconciliation
 * against the sub-ledgers is ACC-2's job. A closing moves no money and no stock.
 *
 * Schema version 2 adds closed_at and clock_confirmation (SYN-8, Q-081). A closing whose closed_at,
 * as an Asia/Karachi date, is later than the shift's business date is flagged LATE_SHIFT_CLOSE and
 * still posts (Q-071, Q-081). Version 1 has no closed_at and is never late. Version 3 adds the
 * shift's khata payment count and totals per method, stored as sent (Q-158).
 */
final class ShiftClosePoster
{
    public function __construct(private readonly PostingRecorder $recorder) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, id, device_id, clear-text fields)
     * @param  object  $document  the decoded shift closing
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $streamFlags  SEQUENCE_GAP and SEQUENCE_FORK from the device stream (Q-035, Q-080)
     * @return string the new document_postings status
     */
    public function post(Connection $db, object $row, object $document, array $streamFlags): string
    {
        $documentRow = $this->recorder->createDocument($db, $row, $document);
        $body = $document->body;

        $db->insert(
            'insert into shift_closings (tenant_id, legal_entity_id, branch_id, document_id, device_id, shift_id, cashier_user_id,
                                         opened_at, opening_float_paisa, expected_cash_paisa, counted_cash_paisa, variance_paisa,
                                         tender_totals, sale_count, payout_total_paisa, refund_total_paisa,
                                         khata_payment_count, khata_payment_totals,
                                         return_count, void_count, cancel_count, khata_refund_total_paisa)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?)',
            [
                $row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $row->device_id, $document->shift_id,
                $body->cashier_user_id, PostingRecorder::utc($body->opened_at), $body->opening_float_paisa, $body->expected_cash_paisa,
                $body->counted_cash_paisa, $body->variance_paisa, json_encode($body->tender_totals, JSON_THROW_ON_ERROR),
                $body->sale_count, $body->payout_total_paisa, $body->refund_total_paisa,
                // Version 3 adds the shift's khata payments; null for versions 1 and 2 (Q-158).
                $body->khata_payment_count ?? null,
                isset($body->khata_payment_totals) ? json_encode($body->khata_payment_totals, JSON_THROW_ON_ERROR) : null,
                // Version 4 adds the shift's returns, voids, cancellations and khata refunds; null before (Q-162).
                $body->return_count ?? null, $body->void_count ?? null, $body->cancel_count ?? null, $body->khata_refund_total_paisa ?? null,
            ],
        );

        $flags = $streamFlags;

        if (isset($body->closed_at) && self::karachiDate($body->closed_at) > $document->business_date) {
            $flags[] = [null, 'LATE_SHIFT_CLOSE', null];
        }

        return $this->recorder->finish($db, $row, $documentRow, $flags);
    }

    /** The Asia/Karachi date (YYYY-MM-DD) of an RFC 3339 date-time. */
    private static function karachiDate(string $dateTime): string
    {
        return (new DateTimeImmutable($dateTime))->setTimezone(new DateTimeZone('Asia/Karachi'))->format('Y-m-d');
    }
}

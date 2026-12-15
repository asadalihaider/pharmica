<?php

namespace App\Modules\Posting;

use App\Modules\Ledger\KhataLedger;
use App\Modules\Ledger\TenderLedger;
use Illuminate\Database\Connection;

/**
 * Posts one decoded khata payment inside the caller's transaction (ACC-1, ACC-4;
 * khata_payment.schema.json; core-tables.md sections 7, 12 to 14; Q-158): its documents row with
 * the customer, one negative khata entry for the amount and one positive tender entry for the
 * method. An unknown customer posts against the suspense customer, flagged UNKNOWN_CUSTOMER. The
 * payment posts as sent even when it takes the balance below 0 (the counter refuses that).
 */
final class KhataPaymentPoster
{
    public function __construct(
        private readonly PostingRecorder $recorder,
        private readonly CustomerResolver $customers,
        private readonly KhataLedger $khata,
        private readonly TenderLedger $tenders,
    ) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, id, device_id, clear-text fields)
     * @param  object  $document  the decoded khata payment
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $streamFlags  SEQUENCE_GAP and SEQUENCE_FORK from the device stream
     * @return string the new document_postings status
     */
    public function post(Connection $db, object $row, object $document, array $streamFlags): string
    {
        $flags = $streamFlags;
        $body = $document->body;
        $customer = $this->customers->existing($db, $row, (int) $body->customer_id, $flags);
        $documentRow = $this->recorder->createDocument($db, $row, $document, (int) $customer->id);
        $amount = (int) $body->amount_paisa;

        $this->khata->record($db, $row, $documentRow, $customer, [-$amount]);
        $this->tenders->record($db, $row, $documentRow, (int) $row->device_id, $document->shift_id, [
            ['method' => $body->tender->method, 'amount_paisa' => $amount, 'reference' => $body->tender->reference ?? null],
        ]);

        return $this->recorder->finish($db, $row, $documentRow, $flags);
    }
}

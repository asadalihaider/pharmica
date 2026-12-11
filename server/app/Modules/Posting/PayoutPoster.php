<?php

namespace App\Modules\Posting;

use App\Modules\Ledger\TenderLedger;
use Illuminate\Database\Connection;

/**
 * Posts one decoded pay-out inside the caller's transaction (ACC-4, ACC-1; payout.schema.json;
 * Q-063): its documents row and one negative cash entry in the tender sub-ledger, nothing else.
 */
final class PayoutPoster
{
    public function __construct(
        private readonly PostingRecorder $recorder,
        private readonly TenderLedger $tenders,
    ) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, id, device_id, clear-text fields)
     * @param  object  $document  the decoded pay-out
     * @param  array{missing_from: int, missing_to: int}|null  $gap  a sequence gap posted past (Q-035)
     * @return string the new document_postings status
     */
    public function post(Connection $db, object $row, object $document, ?array $gap): string
    {
        $documentRow = $this->recorder->createDocument($db, $row, $document);

        $this->tenders->record($db, $row, $documentRow, (int) $row->device_id, $document->shift_id, [
            ['method' => 'cash', 'amount_paisa' => -(int) $document->body->amount_paisa, 'reference' => null],
        ]);

        return $this->recorder->finish($db, $row, $documentRow, $this->recorder->gapFlags($gap));
    }
}

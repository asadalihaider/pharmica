<?php

namespace App\Modules\Returns;

use App\Modules\Posting\CustomerResolver;
use App\Modules\Posting\PostingRecorder;
use App\Modules\Stock\CostLedger;
use App\Modules\Stock\StockLedger;
use App\Modules\Users\Approvals;
use Illuminate\Database\Connection;

/**
 * Posts one decoded sale_void or sale_cancel inside the caller's transaction (RET-3, PRM-2,
 * TXN-3, TXN-5; Q-162; sale_void.schema.json, sale_cancel.schema.json).
 *
 * Held until the original sale has posted. Every unit of the bill not yet returned goes back to
 * saleable stock, since the goods never left the counter, at the rest of each line's cost
 * (COGS_REVERSAL), and back into the product's cost state at that cost. The bill is marked
 * voided. A bill already voided reverses nothing more and is flagged DOUBLE_REFUND. A void needs
 * an approval for void_bill (APPROVAL_MISSING otherwise; SELF_APPROVAL when the cashier approved
 * it); a cancellation needs none. Tenders are signed (Settlement).
 */
final class SaleReversalPoster
{
    public function __construct(
        private readonly PostingRecorder $recorder,
        private readonly CustomerResolver $customers,
        private readonly SaleBills $bills,
        private readonly StockLedger $ledger,
        private readonly CostLedger $costs,
        private readonly Settlement $settlement,
        private readonly Approvals $approvals,
    ) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, id, device_id, clear-text fields)
     * @param  object  $document  the decoded sale_void or sale_cancel
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $streamFlags  SEQUENCE_GAP and SEQUENCE_FORK from the device stream
     * @return string the new document_postings status
     */
    public function post(Connection $db, object $row, object $document, array $streamFlags): string
    {
        $body = $document->body;
        $bill = $this->bills->lock($db, $body->original->sale_doc_id);

        if ($bill === null) {
            return $this->recorder->hold($db, $row, $this->bills->underReview($db, $body->original->sale_doc_id));
        }

        $flags = $streamFlags;
        $customer = isset($body->customer) ? $this->customers->existing($db, $row, (int) $body->customer->customer_id, $flags) : null;
        $documentRow = $this->recorder->createDocument($db, $row, $document, $customer === null ? null : (int) $customer->id);

        if ($document->doc_type === 'sale_void') {
            $this->approvals->use($db, $row, $body->approval_id, 'void_bill', (int) $body->cashier_user_id, (int) $documentRow->id, $flags);
        }

        if ($bill->voided) {
            $flags[] = [null, 'DOUBLE_REFUND', ['original_doc_id' => $body->original->sale_doc_id]];
        } else {
            $this->reverse($db, $row, $documentRow, $bill);
        }

        $this->settlement->post($db, $row, $document, $documentRow, $customer, $flags);

        return $this->recorder->finish($db, $row, $documentRow, $flags);
    }

    /** Units not yet returned back to saleable at the rest of each line's cost; the bill voided. */
    private function reverse(Connection $db, object $row, object $documentRow, object $bill): void
    {
        $back = [];
        foreach ($this->bills->lines($db, $bill) as $line) {
            $units = (int) $line->quantity_base_units - (int) $line->returned_base_units;
            if ($units > 0) {
                $back[] = [$line, $units, $this->bills->take($db, $line, $units)['cost']];
            }
        }

        if ($back !== []) {
            $states = $this->costs->lock($db, $row, array_map(fn (array $b) => (int) $b[0]->product_id, $back));
            $movements = [];
            foreach ($back as [$line, $units, $cost]) {
                $this->costs->restore($states[(int) $line->product_id], $units, $cost);
                $movements[] = [
                    'product_id' => (int) $line->product_id,
                    'batch_id' => $line->batch_id === null ? null : (int) $line->batch_id,
                    'stock_state' => 'saleable',
                    'quantity_base_units' => $units,
                    'source_line_id' => $line->line_id,
                ];
            }
            $this->ledger->record($db, $row, $documentRow, $movements);

            foreach ($states as $state) {
                $this->costs->save($db, $row, $state);
            }
            foreach ($back as [$line, $units, $cost]) {
                $this->costs->fact($db, $row, $documentRow->id, $line->line_id, (int) $line->product_id, 'COGS_REVERSAL', $cost);
            }
        }

        $this->bills->markVoided($db, $bill);
    }
}

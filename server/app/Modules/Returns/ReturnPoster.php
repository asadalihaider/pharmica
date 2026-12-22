<?php

namespace App\Modules\Returns;

use App\Modules\Posting\CustomerResolver;
use App\Modules\Posting\PostingRecorder;
use App\Modules\Posting\SalePoster;
use App\Modules\Stock\CostLedger;
use App\Modules\Stock\StockLedger;
use App\Modules\Users\Approvals;
use Illuminate\Database\Connection;

/**
 * Posts one decoded return inside the caller's transaction (RET-1, RET-2, TXN-5; Q-162;
 * return.schema.json; core-tables.md section 19b).
 *
 * A return with a bill waits (held) until its original sale has posted. Each returned line goes
 * into quarantine, never saleable stock, at the original line's cost (its share of the line's
 * COGS, the last return taking the remainder), with a COGS_REVERSAL fact and a quarantine lot.
 * Returns of a line above what was sold still post, flagged DOUBLE_REFUND on the line. A return
 * without a bill costs at the product's current average and needs an approval (APPROVAL_MISSING
 * otherwise; SELF_APPROVAL when the cashier approved it). An exchange's new lines post as a
 * sale's lines and make the document a bill of its own. Tenders are signed (Settlement).
 */
final class ReturnPoster
{
    public function __construct(
        private readonly PostingRecorder $recorder,
        private readonly CustomerResolver $customers,
        private readonly SaleBills $bills,
        private readonly SalePoster $sales,
        private readonly StockLedger $ledger,
        private readonly CostLedger $costs,
        private readonly Settlement $settlement,
        private readonly Approvals $approvals,
    ) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, id, device_id, clear-text fields)
     * @param  object  $document  the decoded return
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $streamFlags  SEQUENCE_GAP and SEQUENCE_FORK from the device stream
     * @return string the new document_postings status
     */
    public function post(Connection $db, object $row, object $document, array $streamFlags): string
    {
        $body = $document->body;
        $bill = null;

        if ($body->kind === 'with_bill') {
            $bill = $this->bills->lock($db, $body->original);

            if ($bill === null) {
                return $this->recorder->hold($db, $row, $this->bills->underReview($db, $body->original->sale_doc_id));
            }
        }

        $flags = $streamFlags;
        $customer = isset($body->customer) ? $this->customers->existing($db, $row, (int) $body->customer->customer_id, $flags) : null;
        $documentRow = $this->recorder->createDocument($db, $row, $document, $customer === null ? null : (int) $customer->id);

        if ($body->kind === 'without_bill') {
            $this->approvals->use($db, $row, $body->approval_id, 'return_without_bill', (int) $body->cashier_user_id, (int) $documentRow->id, $flags);
        }

        // Each returned line: its product, batch and cost (from the original line, or at average).
        $returned = [];
        $averaged = [];
        foreach ($body->returned_lines as $line) {
            $original = $bill === null || ! isset($line->original_line_id) ? null : $this->bills->line($db, $bill, $line->original_line_id);

            if ($original !== null) {
                $take = $this->bills->take($db, $original, (int) $line->quantity_base_units);
                if ($take['over']) {
                    $flags[] = [$line->line_id, 'DOUBLE_REFUND', ['original_line_id' => $line->original_line_id, 'returned_base_units' => (int) $original->returned_base_units, 'sold_base_units' => (int) $original->quantity_base_units]];
                }
                $returned[] = [$line, (int) $original->product_id, $original->batch_id === null ? null : (int) $original->batch_id, $take['cost']];
            } else {
                $productId = $this->productFor($db, $line, $flags);
                $averaged[] = $productId;
                $returned[] = [$line, $productId, null, null];
            }
        }

        // Without the original line: at the current average, read under the cost-state lock (STK-9).
        // An exchange's new products are locked here too, before the register's lock, which the
        // returned lines may take and every sale takes after its cost locks (SAF-4).
        $lock = [...$averaged, ...(isset($body->new_lines) ? $this->sales->productsOf($db, $body->new_lines) : [])];
        if ($lock !== []) {
            $states = $this->costs->lock($db, $row, $lock);
            foreach ($returned as $i => [$line, $productId, $batchId, $cost]) {
                if ($cost === null) {
                    $returned[$i][3] = $this->costs->issue(clone $states[$productId], (int) $line->quantity_base_units) ?? 0;
                }
            }
        }

        $movements = [];
        foreach ($returned as [$line, $productId, $batchId, $cost]) {
            $movements[] = [
                'product_id' => $productId,
                'batch_id' => $batchId,
                'stock_state' => 'quarantine',
                'quantity_base_units' => (int) $line->quantity_base_units,
                'source_line_id' => $line->line_id,
            ];
        }
        $this->ledger->record($db, $row, $documentRow, $movements);

        foreach ($returned as [$line, $productId, $batchId, $cost]) {
            $this->costs->fact($db, $row, $documentRow->id, $line->line_id, $productId, 'COGS_REVERSAL', $cost);
            $db->insert(
                'insert into return_lines (tenant_id, legal_entity_id, branch_id, document_id, line_id, original_line_id, product_id, batch_id, quantity_base_units, cost_paisa)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $line->line_id, $line->original_line_id ?? null,
                    $productId, $batchId, (int) $line->quantity_base_units, $cost],
            );
        }

        // An exchange: the new lines post as a sale's and the document is a bill of its own (RET-1).
        $billLines = isset($body->new_lines) ? $this->sales->postLines($db, $row, $documentRow, $body->new_lines, $flags) : [];

        $udhaar = $this->settlement->post($db, $row, $document, $documentRow, $customer, $flags);

        if ($billLines !== []) {
            $this->bills->record($db, $row, $document, $documentRow, $customer === null ? null : (int) $customer->id,
                array_sum(array_column($billLines, 'paid_paisa')), $udhaar, $billLines);
        }

        return $this->recorder->finish($db, $row, $documentRow, $flags);
    }

    /**
     * The product of a line without its original sale line: the product named, or the suspense
     * product with UNKNOWN_PRODUCT when it is unknown or not given (TXN-1).
     *
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    private function productFor(Connection $db, object $line, array &$flags): int
    {
        if (isset($line->product_id)) {
            $known = $db->selectOne('select id from products where id = ?', [(int) $line->product_id]);
            if ($known !== null) {
                return (int) $known->id;
            }
        }

        $flags[] = [$line->line_id, 'UNKNOWN_PRODUCT', ['product_id' => $line->product_id ?? null]];

        return (int) $db->selectOne('select id from products where is_suspense')->id;
    }
}

<?php

namespace App\Modules\Stock;

use App\Modules\Ledger\SupplierLedger;
use App\Modules\Stock\Data\PurchaseInvoiceData;
use App\Modules\Stock\Data\PurchaseLineData;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Tenancy\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Posts a supplier invoice at once, in the caller's tenant transaction (STK-3, STK-6, D10; Q-093
 * to Q-096): its documents row (doc_type purchase), the invoice and its lines, the receipt
 * movements, the cost state, the posting facts and the new trade prices. A refusal writes nothing.
 *
 * - Receipt cost of a line = billed packs x rate - discount, plus the tax unless the tenant is
 *   registered; then the tax is INPUT_TAX, outside cost (Q-094). Receipt units = billed + bonus.
 * - A line that settles a quick-receive line (Q-095) covers at least its units, or is refused; the
 *   quick-received units are already on the shelf, so only the cost difference posts (true-up and
 *   variance, CostLedger::settle), costed at the line's cost pro rata to units; extra units are
 *   received as a normal receipt. An uncounted product's difference is all COST_VARIANCE (Q-102).
 * - A duplicate (same supplier, number and date) is refused unless the acting owner or manager
 *   confirms a re-issue (Q-096).
 * - Each line's billed rate becomes the product's trade price for its pack's units (Q-093).
 * - While the store records batches at receiving (Q-175, Q-176), each line's batch rows are
 *   checked, warnings need the user's tick, and each row becomes a receipt lot with its own
 *   movement. A line that settles a quick-receive line replaces that line's live lots from its
 *   first rows, in the order entered, keeping their receipt time (a quick_receive_settled
 *   correction); the rest are new lots.
 * - The supplier is owed what the invoice bills, Σ(billed packs x rate - discount + tax), whatever
 *   the tax profile (ACC-1, Q-182).
 */
final class PurchasePoster
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly ReceivingCatalog $catalog,
        private readonly BackOfficeDocument $documents,
        private readonly StockLedger $stock,
        private readonly CostLedger $costs,
        private readonly ReceiptLots $lots,
        private readonly SupplierLedger $suppliers,
    ) {}

    /** @return int the documents.id */
    public function post(PurchaseInvoiceData $invoice, User $by): int
    {
        $tenancy = $this->access->authorize($by);

        if ($invoice->lines === []) {
            throw new InvalidArgumentException('An invoice needs at least one line.');
        }

        $db = $this->db->connection();

        try {
            // A savepoint inside the caller's transaction: a refusal leaves nothing behind.
            return $db->transaction(fn () => $this->write($db, $tenancy, $invoice, $by));
        } catch (QueryException $e) {
            // Concurrent postings that passed the checks below meet the unique indexes.
            throw match ($this->violatedIndex($e)) {
                'supplier_invoices_not_duplicate' => new ReceivingRefused('duplicate_invoice'),
                'supplier_invoice_lines_settles_once' => new ReceivingRefused('quick_receive_line_settled'),
                default => $e,
            };
        }
    }

    private function write(Connection $db, object $tenancy, PurchaseInvoiceData $invoice, User $by): int
    {
        if (! $invoice->reissueConfirmed && $this->isDuplicate($db, $invoice)) {
            throw new ReceivingRefused('duplicate_invoice');
        }

        $profile = $db->selectOne('select tax_profile from tenants where id = ?', [$tenancy->tenant_id])->tax_profile;
        $registered = $profile === 'registered';

        $batches = $this->lots->enabled($db, $tenancy);

        // Check every line before anything is written.
        $lines = [];
        $settling = [];
        $warnings = [];
        foreach ($invoice->lines as $line) {
            $r = $this->resolve($db, $tenancy, $line, $registered, $settling);
            if ($batches) {
                $this->lots->checkRows($line->batches, $line->billedPacks + $line->bonusPacks);
                foreach ($line->batches as $row) {
                    if (! $row->notPrinted) {
                        array_push($warnings, ...$this->lots->warnings($db, $tenancy, $line->productId, $r['pack_units'], $line->ratePaisa, $row->mrpPaisa, $row->expiryMonth, $row->number));
                    }
                }
            }
            $lines[] = $r;
        }
        if ($warnings !== [] && ! $invoice->warningsChecked) {
            throw new ReceivingRefused('warnings_unchecked', array_values(array_unique($warnings)));
        }

        $document = $this->documents->create($db, $tenancy, 'purchase', $by->id);

        $invoiceId = $db->selectOne(
            'insert into supplier_invoices (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, invoice_number, invoice_date,
                                            reissue_confirmed_by_user_id, tax_profile)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
            [
                $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $document->id, $invoice->supplierId,
                $invoice->invoiceNumber, $invoice->invoiceDate, $invoice->reissueConfirmed ? $by->id : null, $profile,
            ],
        )->id;

        foreach ($lines as $number => $r) {
            $line = $r['line'];
            $db->insert(
                'insert into supplier_invoice_lines (tenant_id, legal_entity_id, branch_id, supplier_invoice_id, line_no, product_id, pack_id,
                                                     billed_packs, bonus_packs, rate_paisa, discount_paisa, tax_paisa, quick_receive_line_id, batch_id)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $invoiceId, $number + 1, $line->productId, $line->packId,
                    $line->billedPacks, $line->bonusPacks, $line->ratePaisa, $line->discountPaisa, $line->taxPaisa,
                    $line->quickReceiveLineId, null,
                ],
            );
        }

        $states = $this->costs->lock($db, $tenancy, array_map(fn ($r) => $r['line']->productId, $lines));
        $movements = [];
        $facts = [];

        foreach ($lines as $r) {
            $line = $r['line'];
            $state = $states[$line->productId];

            if ($registered) {
                $facts[] = [$line->productId, 'INPUT_TAX', $line->taxPaisa];
            }

            $units = $r['units'];

            if ($r['quick'] !== null) {
                [$trueUp, $variance, $receiptVariance] = $this->costs->settle($state, $units, $r['cost'], $r['quick']['units'], $r['quick']['cost']);
                $facts[] = [$line->productId, 'QUICK_RECEIVE_TRUE_UP', $trueUp];
                $facts[] = [$line->productId, 'COST_VARIANCE', $variance];
                $facts[] = [$line->productId, 'COST_VARIANCE', $receiptVariance];
                $units -= $r['quick']['units'];
            } elseif ($units > 0) {
                $facts[] = [$line->productId, 'COST_VARIANCE', $this->costs->receive($state, $units, $r['cost'])];
            }

            if ($batches) {
                foreach ($this->writeLots($db, $tenancy, $document, $invoice->supplierId, $line, $r, $by) as [$batchId, $lotUnits]) {
                    $movements[] = [
                        'product_id' => $line->productId,
                        'batch_id' => $batchId,
                        'stock_state' => 'saleable',
                        'quantity_base_units' => $lotUnits,
                        'source_line_id' => null,
                    ];
                }
            } elseif ($units > 0) {
                $movements[] = [
                    'product_id' => $line->productId,
                    'batch_id' => null,
                    'stock_state' => 'saleable',
                    'quantity_base_units' => $units,
                    'source_line_id' => null,
                ];
            }

            $this->updateTradePrice($db, $tenancy, $line, $r['pack_units']);
        }

        $this->stock->record($db, $tenancy, $document, $movements);

        foreach ($states as $state) {
            $this->costs->save($db, $tenancy, $state);
        }

        foreach ($facts as [$productId, $category, $amount]) {
            $this->costs->fact($db, $tenancy, $document->id, null, $productId, $category, $amount);
        }

        $billed = 0;
        foreach ($lines as $r) {
            $billed += CostLedger::multiply($r['line']->billedPacks, $r['line']->ratePaisa) - $r['line']->discountPaisa + $r['line']->taxPaisa;
        }
        $this->suppliers->record($db, $tenancy, $document, $invoice->supplierId, $billed);

        return $document->id;
    }

    /**
     * A line's units and cost, and the quick-receive line it settles, checked (Q-095).
     *
     * @param  array<int, true>  $settling  quick-receive lines already settled by earlier lines of this invoice
     * @return array{line: PurchaseLineData, pack_units: int, units: int, cost: int, quick: ?array{units: int, cost: int}}
     */
    private function resolve(Connection $db, object $tenancy, PurchaseLineData $line, bool $registered, array &$settling): array
    {
        $packUnits = $this->catalog->packUnits($db, $line->productId, $line->packId);

        $units = CostLedger::multiply($line->billedPacks + $line->bonusPacks, $packUnits);
        $cost = CostLedger::receiptCost($line->billedPacks, $line->ratePaisa, $line->discountPaisa, $line->taxPaisa, $registered);

        $quick = null;
        if ($line->quickReceiveLineId !== null) {
            $quick = $this->quickReceiveLine($db, $tenancy, $line);

            if (isset($settling[$line->quickReceiveLineId]) || $quick['settled']) {
                throw new ReceivingRefused('quick_receive_line_settled');
            }
            if ($units < $quick['units']) {
                throw new ReceivingRefused('short_of_quick_receive');
            }

            $settling[$line->quickReceiveLineId] = true;
            unset($quick['settled']);
        }

        return ['line' => $line, 'pack_units' => $packUnits, 'units' => $units, 'cost' => $cost, 'quick' => $quick];
    }

    /**
     * Writes the line's lots (Q-175). The settled quick-receive line's live lots are replaced from
     * the first rows; the units beyond it are new lots, each returned as [batch id, units] for its
     * receipt movement.
     *
     * @return list<array{0: ?int, 1: int}>
     */
    private function writeLots(Connection $db, object $tenancy, object $document, int $supplierId, PurchaseLineData $line, array $r, User $by): array
    {
        $packUnits = $r['pack_units'];
        $quickLots = [];
        $settled = 0;
        if ($line->quickReceiveLineId !== null) {
            $settled = $r['quick']['units'];
            $quickLots = $db->select(
                'select * from receipt_lots where tenant_id = ? and quick_receive_line_id = ? and replaced_by_correction_id is null order by id for update',
                [$tenancy->tenant_id, $line->quickReceiveLineId],
            );
        }

        $template = $quickLots[0] ?? null;
        if ($template !== null) {
            $correction = $this->lots->correction($db, $tenancy, 'quick_receive_settled', $by->id, documentId: $document->id);
            $this->lots->replace($db, $tenancy, array_map(fn ($l) => (int) $l->id, $quickLots), $correction);
        }

        $received = [];
        foreach ($line->batches as $row) {
            [$batchId, $mrp] = $this->lots->resolveRow($db, $tenancy, $line->productId, $row, $by->id);
            $units = CostLedger::multiply($row->packs, $packUnits);

            $fromQuick = min($settled, $units);
            $settled -= $fromQuick;
            $units -= $fromQuick;

            if ($fromQuick > 0 && $template !== null) {
                $this->lots->insert($db, $tenancy, [
                    'document_id' => (int) $template->document_id, 'product_id' => $line->productId, 'batch_id' => $batchId,
                    'not_printed' => $row->notPrinted, 'mrp' => $mrp, 'units' => $fromQuick, 'margin_pack_units' => (int) $template->margin_pack_units,
                    'received_at' => $template->received_at, 'supplier_id' => (int) $template->supplier_id, 'quick_receive_line_id' => $line->quickReceiveLineId,
                ]);
            }
            if ($units > 0) {
                $this->lots->insert($db, $tenancy, [
                    'document_id' => $document->id, 'product_id' => $line->productId, 'batch_id' => $batchId,
                    'not_printed' => $row->notPrinted, 'mrp' => $mrp, 'units' => $units, 'margin_pack_units' => $packUnits,
                    'received_at' => $document->posted_at, 'supplier_id' => $supplierId, 'quick_receive_line_id' => null,
                ]);
                $received[] = [$batchId, $units];
            }
        }

        return $received;
    }

    /** @return array{units: int, cost: int, settled: bool} the quick-receive line's units and the cost it was received at */
    private function quickReceiveLine(Connection $db, object $tenancy, PurchaseLineData $line): array
    {
        $quick = $db->selectOne(
            'select l.packs, l.rate_paisa, p.pack_units,
                    exists (select 1 from supplier_invoice_lines s where s.tenant_id = l.tenant_id and s.quick_receive_line_id = l.id) as settled
             from quick_receive_lines l join packs p on p.id = l.pack_id
             where l.tenant_id = ? and l.branch_id = ? and l.id = ? and l.product_id = ?',
            [$tenancy->tenant_id, $tenancy->branch_id, $line->quickReceiveLineId, $line->productId],
        );

        if ($quick === null) {
            throw new InvalidArgumentException("Quick-receive line {$line->quickReceiveLineId} is not this branch's line for product {$line->productId}.");
        }

        return [
            'units' => CostLedger::multiply((int) $quick->packs, (int) $quick->pack_units),
            'cost' => CostLedger::multiply((int) $quick->packs, (int) $quick->rate_paisa),
            'settled' => (bool) $quick->settled,
        ];
    }

    private function isDuplicate(Connection $db, PurchaseInvoiceData $invoice): bool
    {
        return $db->selectOne(
            'select exists (select 1 from supplier_invoices
                            where supplier_id = ? and invoice_number = ? and invoice_date = ? and reissue_confirmed_by_user_id is null) as e',
            [$invoice->supplierId, $invoice->invoiceNumber, $invoice->invoiceDate],
        )->e;
    }

    /** The billed rate per pack becomes the trade price for the pack's units (Q-093). */
    private function updateTradePrice(Connection $db, object $tenancy, PurchaseLineData $line, int $packUnits): void
    {
        $db->insert(
            'insert into tenant_products (tenant_id, legal_entity_id, branch_id, product_id, trade_price_paisa, trade_price_units)
             values (?, ?, ?, ?, ?, ?)
             on conflict (tenant_id, branch_id, product_id) do update
             set trade_price_paisa = excluded.trade_price_paisa, trade_price_units = excluded.trade_price_units',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $line->productId, $line->ratePaisa, $packUnits],
        );
    }

    private function violatedIndex(QueryException $e): ?string
    {
        if (($e->errorInfo[0] ?? null) !== '23505') {
            return null;
        }

        return preg_match('/constraint "([^"]+)"/', $e->getMessage(), $m) === 1 ? $m[1] : null;
    }
}

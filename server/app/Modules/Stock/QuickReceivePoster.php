<?php

namespace App\Modules\Stock;

use App\Modules\Stock\Data\QuickReceiveData;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Tenancy\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Posts a quick-receive at once, in the caller's tenant transaction (STK-6, Q-093): stock goes on
 * the shelf before its invoice is keyed, costed per pack at the product's last trade price in the
 * branch, or the pack's catalog TP for a product with none. Its documents row (doc_type
 * quick_receive), the quick-receive and its lines, the receipt movements and the cost state are
 * written together; the invoice that settles a line posts the cost difference later
 * (PurchasePoster). While the store records batches at receiving (Q-175, Q-176), each line needs
 * its MRP, may give a batch number and expiry (both or neither), warnings need the user's tick,
 * and each line becomes a receipt lot.
 */
final class QuickReceivePoster
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly ReceivingCatalog $catalog,
        private readonly BackOfficeDocument $documents,
        private readonly StockLedger $stock,
        private readonly CostLedger $costs,
        private readonly ReceiptLots $lots,
    ) {}

    /** @return int the documents.id */
    public function post(QuickReceiveData $receive, User $by): int
    {
        $tenancy = $this->access->authorize($by);

        if ($receive->lines === []) {
            throw new InvalidArgumentException('A quick-receive needs at least one line.');
        }

        $db = $this->db->connection();

        // A savepoint inside the caller's transaction: a refusal leaves nothing behind.
        return $db->transaction(fn () => $this->write($db, $tenancy, $receive, $by));
    }

    private function write(Connection $db, object $tenancy, QuickReceiveData $receive, User $by): int
    {
        $batches = $this->lots->enabled($db, $tenancy);

        // Check every line before anything is written.
        $lines = [];
        $warnings = [];
        foreach ($receive->lines as $line) {
            $packUnits = $this->catalog->packUnits($db, $line->productId, $line->packId);
            $rate = $this->ratePerPack($db, $tenancy, $line->productId, $line->packId, $packUnits);

            if ($batches) {
                if ($line->mrpPaisa === null || $line->mrpPaisa < 0) {
                    throw new ReceivingRefused('mrp_missing');
                }
                if (blank($line->batchNumber) !== blank($line->expiryMonth)) {
                    throw new ReceivingRefused('batch_incomplete');
                }
                array_push($warnings, ...$this->lots->warnings($db, $tenancy, $line->productId, $packUnits, $rate, $line->mrpPaisa, blank($line->expiryMonth) ? null : $line->expiryMonth, $line->batchNumber));
            }

            $lines[] = ['line' => $line, 'rate' => $rate, 'pack_units' => $packUnits, 'units' => CostLedger::multiply($line->packs, $packUnits), 'cost' => CostLedger::multiply($line->packs, $rate)];
        }
        if ($warnings !== [] && ! $receive->warningsChecked) {
            throw new ReceivingRefused('warnings_unchecked', array_values(array_unique($warnings)));
        }

        $document = $this->documents->create($db, $tenancy, 'quick_receive', $by->id);

        $receiveId = $db->selectOne(
            'insert into quick_receives (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, received_at)
             values (?, ?, ?, ?, ?, ?) returning id',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $document->id, $receive->supplierId, $document->posted_at],
        )->id;

        foreach ($lines as $i => $r) {
            $line = $r['line'];
            $lineId = (int) $db->selectOne(
                'insert into quick_receive_lines (tenant_id, legal_entity_id, branch_id, quick_receive_id, product_id, pack_id, packs, rate_paisa, batch_id)
                 values (?, ?, ?, ?, ?, ?, ?, ?, null) returning id',
                [
                    $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $receiveId,
                    $line->productId, $line->packId, $line->packs, $r['rate'],
                ],
            )->id;

            $lines[$i]['batch_id'] = null;
            if ($batches) {
                $batchId = blank($line->batchNumber)
                    ? null
                    : $this->lots->batch($db, $tenancy, $line->productId, (string) $line->batchNumber, (string) $line->expiryMonth, (int) $line->mrpPaisa, false, $by->id);
                $this->lots->insert($db, $tenancy, [
                    'document_id' => $document->id, 'product_id' => $line->productId, 'batch_id' => $batchId,
                    'not_printed' => false, 'mrp' => (int) $line->mrpPaisa, 'units' => $r['units'], 'margin_pack_units' => $r['pack_units'],
                    'received_at' => $document->posted_at, 'supplier_id' => $receive->supplierId, 'quick_receive_line_id' => $lineId,
                ]);
                $lines[$i]['batch_id'] = $batchId;
            }
        }

        $states = $this->costs->lock($db, $tenancy, array_map(fn ($r) => $r['line']->productId, $lines));
        $movements = [];
        $facts = [];

        foreach ($lines as $r) {
            $line = $r['line'];
            $facts[] = [$line->productId, $this->costs->receive($states[$line->productId], $r['units'], $r['cost'])];
            $movements[] = [
                'product_id' => $line->productId,
                'batch_id' => $r['batch_id'],
                'stock_state' => 'saleable',
                'quantity_base_units' => $r['units'],
                'source_line_id' => null,
            ];
        }

        $this->stock->record($db, $tenancy, $document, $movements);

        foreach ($states as $state) {
            $this->costs->save($db, $tenancy, $state);
        }

        foreach ($facts as [$productId, $variance]) {
            $this->costs->fact($db, $tenancy, $document->id, null, $productId, 'COST_VARIANCE', $variance);
        }

        return $document->id;
    }

    /**
     * The last trade price in the branch, scaled to the pack's units when it was set for another
     * pack; otherwise the pack's catalog TP (STK-6).
     */
    private function ratePerPack(Connection $db, object $tenancy, int $productId, int $packId, int $packUnits): int
    {
        $trade = $db->selectOne(
            'select trade_price_paisa, trade_price_units from tenant_products
             where tenant_id = ? and branch_id = ? and product_id = ? and trade_price_paisa is not null',
            [$tenancy->tenant_id, $tenancy->branch_id, $productId],
        );

        if ($trade !== null) {
            return (int) $trade->trade_price_units === $packUnits
                ? (int) $trade->trade_price_paisa
                : CostLedger::round((int) $trade->trade_price_paisa, $packUnits, (int) $trade->trade_price_units);
        }

        $catalog = $db->selectOne('select catalog_trade_price_paisa from packs where id = ?', [$packId])->catalog_trade_price_paisa;

        if ($catalog === null) {
            throw new ReceivingRefused('no_trade_price');
        }

        return (int) $catalog;
    }
}

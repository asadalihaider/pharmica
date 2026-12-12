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
 * (PurchasePoster).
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
        // Check every line before anything is written.
        $lines = [];
        foreach ($receive->lines as $line) {
            $packUnits = $this->catalog->packUnits($db, $line->productId, $line->packId);
            $this->catalog->checkBatch($db, $tenancy, $line->productId, $line->batchId);
            $rate = $this->ratePerPack($db, $tenancy, $line->productId, $line->packId, $packUnits);

            $lines[] = ['line' => $line, 'rate' => $rate, 'units' => CostLedger::multiply($line->packs, $packUnits), 'cost' => CostLedger::multiply($line->packs, $rate)];
        }

        $document = $this->documents->create($db, $tenancy, 'quick_receive', $by->id);

        $receiveId = $db->selectOne(
            'insert into quick_receives (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, received_at)
             values (?, ?, ?, ?, ?, ?) returning id',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $document->id, $receive->supplierId, $document->posted_at],
        )->id;

        foreach ($lines as $r) {
            $line = $r['line'];
            $db->insert(
                'insert into quick_receive_lines (tenant_id, legal_entity_id, branch_id, quick_receive_id, product_id, pack_id, packs, rate_paisa, batch_id)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $receiveId,
                    $line->productId, $line->packId, $line->packs, $r['rate'], $line->batchId,
                ],
            );
        }

        $states = $this->costs->lock($db, $tenancy, array_map(fn ($r) => $r['line']->productId, $lines));
        $movements = [];
        $facts = [];

        foreach ($lines as $r) {
            $line = $r['line'];
            $facts[] = [$line->productId, $this->costs->receive($states[$line->productId], $r['units'], $r['cost'])];
            $movements[] = [
                'product_id' => $line->productId,
                'batch_id' => $line->batchId,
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

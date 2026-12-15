<?php

namespace App\Modules\Stock;

use App\Modules\Ledger\SupplierLedger;
use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Exceptions\ReturnRefused;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Returns to a distributor and their credits (RET-4, STK-4; Q-171, Q-172, Q-177 to Q-179;
 * core-tables.md section 19d), by an owner or manager, posted at once in the caller's tenant
 * transaction. A refusal writes nothing.
 *
 * - send: each line moves units from saleable stock (at average cost, or the rate for an uncounted
 *   product) or a whole quarantine lot (at its cost) to with_supplier, keeping that cost as the
 *   cost held. No posting fact.
 * - credit: closes the line's open units with the credit note total; the units leave with_supplier
 *   and PURCHASE_RETURN_VARIANCE = cost held - (credit - tax) posts on the line, with the sales
 *   tax in the credit as a negative INPUT_TAX for a registered store. The supplier is owed the
 *   credit note amount less (ACC-1, Q-177, Q-182).
 * - cancel: puts some or all open units back where they came from at their share of the cost held;
 *   a quarantine lot goes back whole.
 */
final class SupplierReturns
{
    public const REASONS = ['saleable', 'expired', 'damaged', 'recalled'];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly ReceivingCatalog $catalog,
        private readonly BackOfficeDocument $documents,
        private readonly StockLedger $stock,
        private readonly CostLedger $costs,
        private readonly SupplierLedger $suppliers,
    ) {}

    /** @return int the documents.id of the supplier_return */
    public function send(SupplierReturnData $data, User $by): int
    {
        $tenancy = $this->access->authorize($by, 'return stock to a distributor', Permissions::SUPPLIER_RETURNS);
        if ($data->lines === []) {
            throw new InvalidArgumentException('A return needs at least one line.');
        }
        $db = $this->db->connection();

        return $db->transaction(fn () => $this->writeReturn($db, $tenancy, $data, $by));
    }

    /** @return int the documents.id of the supplier_return_credit */
    public function credit(int $lineId, int $creditPaisa, int $taxPaisa, string $creditNoteNumber, string $creditNoteDate, User $by): int
    {
        $tenancy = $this->access->authorize($by, 'record a distributor\'s credit', Permissions::SUPPLIER_RETURNS);
        if ($creditPaisa < 0 || $taxPaisa < 0) {
            throw new InvalidArgumentException('A credit and its tax are not negative.');
        }
        if (trim($creditNoteNumber) === '') {
            throw new InvalidArgumentException('A credit needs the credit note number.');
        }
        $db = $this->db->connection();

        return $db->transaction(function () use ($db, $tenancy, $lineId, $creditPaisa, $taxPaisa, $creditNoteNumber, $creditNoteDate, $by) {
            $line = $this->openLine($db, $lineId);
            $registered = $db->selectOne('select tax_profile from tenants where id = ?', [$tenancy->tenant_id])->tax_profile === 'registered';
            if (! $registered && $taxPaisa > 0) {
                throw new ReturnRefused('tax_unregistered');
            }
            if ($taxPaisa > $creditPaisa) {
                throw new ReturnRefused('tax_over_credit');
            }

            $units = $line->open_units;
            $cost = $line->open_cost;
            $document = $this->documents->create($db, $tenancy, 'supplier_return_credit', $by->id);
            $this->settle($db, $tenancy, $line, $document->id, 'credit', $units, $cost, $by, [$creditPaisa, $taxPaisa, trim($creditNoteNumber), $creditNoteDate]);
            $this->stock->record($db, $tenancy, $document, [
                ['product_id' => (int) $line->product_id, 'batch_id' => self::id($line->batch_id), 'stock_state' => 'with_supplier', 'quantity_base_units' => -$units, 'source_line_id' => $line->line_id],
            ]);
            $this->costs->fact($db, $tenancy, $document->id, $line->line_id, (int) $line->product_id, 'PURCHASE_RETURN_VARIANCE', $cost - ($creditPaisa - $taxPaisa));
            if ($registered) {
                $this->costs->fact($db, $tenancy, $document->id, $line->line_id, (int) $line->product_id, 'INPUT_TAX', -$taxPaisa);
            }
            $this->suppliers->record($db, $tenancy, $document, (int) $line->supplier_id, -$creditPaisa);

            return (int) $document->id;
        });
    }

    /** @return int the documents.id of the supplier_return_cancel */
    public function cancel(int $lineId, int $units, User $by): int
    {
        $tenancy = $this->access->authorize($by, 'cancel a return to a distributor', Permissions::SUPPLIER_RETURNS);
        if ($units < 1) {
            throw new InvalidArgumentException('A cancel takes at least one unit.');
        }
        $db = $this->db->connection();

        return $db->transaction(function () use ($db, $tenancy, $lineId, $units, $by) {
            $line = $this->openLine($db, $lineId);
            if ($units > $line->open_units) {
                throw new ReturnRefused('over_open_units');
            }
            $quarantine = $line->from_state === 'quarantine';
            if ($quarantine && $units !== $line->open_units) {
                throw new ReturnRefused('part_of_lot');
            }

            // The last share takes the remainder of the cost held.
            $cost = $units === $line->open_units ? $line->open_cost : CostLedger::round((int) $line->cost_paisa, $units, (int) $line->units_base_units);
            $productId = (int) $line->product_id;
            $states = $quarantine ? [] : $this->costs->lock($db, $tenancy, [$productId]);

            $document = $this->documents->create($db, $tenancy, 'supplier_return_cancel', $by->id);
            $this->settle($db, $tenancy, $line, $document->id, 'cancel', $units, $cost, $by, [null, null, null, null]);
            $this->stock->record($db, $tenancy, $document, [
                ['product_id' => $productId, 'batch_id' => self::id($line->batch_id), 'stock_state' => 'with_supplier', 'quantity_base_units' => -$units, 'source_line_id' => $line->line_id],
                ['product_id' => $productId, 'batch_id' => self::id($line->batch_id), 'stock_state' => $line->from_state, 'quantity_base_units' => $units, 'source_line_id' => $line->line_id],
            ]);

            if ($quarantine) {
                $db->update("update return_lines set state = 'quarantine', resolved_document_id = null where id = ?", [$line->quarantine_lot_id]);
            } else {
                $this->costs->restore($states[$productId], $units, $cost);
                $this->costs->save($db, $tenancy, $states[$productId]);
            }

            return (int) $document->id;
        });
    }

    /**
     * The suggested credit for a line's open units (RET-4): the net billed cost (billed packs x
     * rate - discount) of the receipt it draws on, spread over billed plus bonus units. That
     * receipt is the batch's latest lot from the supplier, else the supplier's latest invoice
     * line for the product. 0 when there is none.
     */
    public function suggestedCredit(int $lineId, User $by): int
    {
        $this->access->authorize($by, 'record a distributor\'s credit', Permissions::SUPPLIER_RETURNS);
        $db = $this->db->connection();
        $line = $this->openLine($db, $lineId, lock: false);

        $receipt = null;
        if ($line->batch_id !== null) {
            $lot = $db->selectOne(
                'select document_id, quick_receive_line_id from receipt_lots
                 where batch_id = ? and product_id = ? and supplier_id = ? and replaced_by_correction_id is null
                 order by received_at desc, id desc limit 1',
                [$line->batch_id, $line->product_id, $line->supplier_id],
            );
            if ($lot !== null) {
                $receipt = $this->lotReceipt($db, $lot, (int) $line->product_id);
            }
        }
        $receipt ??= $db->selectOne(
            'select l.billed_packs, l.bonus_packs, l.rate_paisa, l.discount_paisa, k.pack_units
             from supplier_invoice_lines l
             join supplier_invoices i on i.tenant_id = l.tenant_id and i.id = l.supplier_invoice_id
             join packs k on k.id = l.pack_id
             where i.supplier_id = ? and l.product_id = ?
             order by i.document_id desc, l.line_no limit 1',
            [$line->supplier_id, $line->product_id],
        );
        if ($receipt === null) {
            return 0;
        }

        $net = CostLedger::multiply((int) $receipt->billed_packs, (int) $receipt->rate_paisa) - (int) $receipt->discount_paisa;
        $units = CostLedger::multiply((int) $receipt->billed_packs + (int) $receipt->bonus_packs, (int) $receipt->pack_units);

        return $units > 0 ? CostLedger::round(max($net, 0), $line->open_units, $units) : 0;
    }

    /**
     * Lines with open units, oldest first (RET-4): id, line_id, supplier_name, product_name,
     * reason, batch_number, from_state, open_units, open_cost_paisa, pack_units and age_days.
     *
     * @return list<object>
     */
    public function openLines(User $by): array
    {
        $tenancy = $this->access->authorize($by, 'see open claims', Permissions::SUPPLIER_RETURNS);

        return $this->db->connection()->select(
            "select * from (
                select l.id, l.line_id, s.name as supplier_name, p.brand_name as product_name, l.reason, b.number as batch_number,
                       l.from_state, k.pack_units,
                       l.units_base_units - coalesce(st.units, 0) as open_units,
                       l.cost_paisa - coalesce(st.cost, 0) as open_cost_paisa,
                       (now() at time zone 'Asia/Karachi')::date - (r.returned_at at time zone 'Asia/Karachi')::date as age_days,
                       r.returned_at
                from supplier_return_lines l
                join supplier_returns r on r.tenant_id = l.tenant_id and r.id = l.supplier_return_id
                join suppliers s on s.tenant_id = r.tenant_id and s.id = r.supplier_id
                join products p on p.id = l.product_id
                join packs k on k.id = l.pack_id
                left join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
                left join lateral (
                    select sum(units_base_units) as units, sum(cost_paisa) as cost from supplier_return_settlements x
                    where x.tenant_id = l.tenant_id and x.supplier_return_line_id = l.id
                ) st on true
                where l.branch_id = ?
             ) o where open_units > 0
             order by returned_at, id",
            [$tenancy->branch_id],
        );
    }

    private function writeReturn(Connection $db, object $tenancy, SupplierReturnData $data, User $by): int
    {
        if ($db->selectOne('select 1 from suppliers where id = ?', [$data->supplierId]) === null) {
            throw new InvalidArgumentException("Supplier {$data->supplierId} is not in this store.");
        }

        // Check every line before anything is written.
        $lines = [];
        $lots = [];
        $saleable = [];
        foreach ($data->lines as $line) {
            if (! in_array($line->reason, self::REASONS, true)) {
                throw new InvalidArgumentException("[{$line->reason}] is not a return reason.");
            }
            if ($line->quarantineLotId !== null) {
                $lot = $db->selectOne('select * from return_lines where id = ? and branch_id = ? for update', [$line->quarantineLotId, $tenancy->branch_id]);
                if ($lot === null || (int) $lot->product_id !== $line->productId) {
                    throw new InvalidArgumentException("Quarantine lot {$line->quarantineLotId} is not a lot of product {$line->productId}.");
                }
                if ($lot->state !== 'quarantine' || isset($lots[(int) $lot->id])) {
                    throw new ReturnRefused('lot_not_in_quarantine');
                }
                $lots[(int) $lot->id] = true;
                $packId = $line->packId ?? $this->largestPack($db, $line->productId);
                $this->catalog->packUnits($db, $line->productId, $packId);
                $lines[] = [
                    'data' => $line, 'pack_id' => $packId, 'units' => (int) $lot->quantity_base_units, 'from' => 'quarantine',
                    'lot' => $lot, 'batch_id' => $line->batchId ?? self::id($lot->batch_id), 'cost' => (int) $lot->cost_paisa,
                ];
            } else {
                if ($line->packId === null || $line->packs === null || $line->packs < 1) {
                    throw new InvalidArgumentException('A line from saleable stock needs a pack and at least one pack.');
                }
                $units = CostLedger::multiply($line->packs, $this->catalog->packUnits($db, $line->productId, $line->packId));
                $saleable[$line->productId] = ($saleable[$line->productId] ?? 0) + $units;
                $lines[] = ['data' => $line, 'pack_id' => $line->packId, 'units' => $units, 'from' => 'saleable', 'lot' => null, 'batch_id' => $line->batchId, 'cost' => 0];
            }
        }

        $this->checkBatches($db, $data->supplierId, $lines);

        $states = $this->costs->lock($db, $tenancy, array_keys($saleable));
        foreach ($saleable as $productId => $units) {
            $state = $states[$productId];
            if ($state->counted && $units > $state->quantity) {
                throw new ReturnRefused('over_on_hand');
            }
        }

        $document = $this->documents->create($db, $tenancy, 'supplier_return', $by->id);
        $returnId = $db->selectOne(
            'insert into supplier_returns (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, returned_at, created_by_user_id)
             values (?, ?, ?, ?, ?, ?, ?) returning id',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $document->id, $data->supplierId, $document->occurred_at, $by->id],
        )->id;

        $movements = [];
        foreach ($lines as $l) {
            $productId = $l['data']->productId;
            $lineId = (string) Str::uuid7();
            $cost = $l['from'] === 'saleable' ? ($this->costs->issue($states[$productId], $l['units']) ?? 0) : $l['cost'];

            $db->insert(
                'insert into supplier_return_lines (tenant_id, legal_entity_id, branch_id, supplier_return_id, line_id, product_id, pack_id,
                     units_base_units, reason, batch_id, from_state, quarantine_lot_id, cost_paisa)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $returnId, $lineId, $productId, $l['pack_id'],
                    $l['units'], $l['data']->reason, $l['batch_id'], $l['from'], $l['lot']?->id, $cost,
                ],
            );
            $movements[] = ['product_id' => $productId, 'batch_id' => $l['batch_id'], 'stock_state' => $l['from'], 'quantity_base_units' => -$l['units'], 'source_line_id' => $lineId];
            $movements[] = ['product_id' => $productId, 'batch_id' => $l['batch_id'], 'stock_state' => 'with_supplier', 'quantity_base_units' => $l['units'], 'source_line_id' => $lineId];

            if ($l['lot'] !== null) {
                $db->update("update return_lines set state = 'with_supplier', resolved_document_id = ? where id = ?", [$document->id, $l['lot']->id]);
            }
        }

        $this->stock->record($db, $tenancy, $document, $movements);
        foreach ($states as $state) {
            $this->costs->save($db, $tenancy, $state);
        }

        return (int) $document->id;
    }

    /**
     * A line that names a batch returns no more of it than the supplier's live lots of the batch
     * hold, less that supplier's earlier lines of the batch not cancelled (RET-4).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function checkBatches(Connection $db, int $supplierId, array $lines): void
    {
        $wanted = [];
        foreach ($lines as $l) {
            if ($l['batch_id'] === null) {
                continue;
            }
            $batch = $db->selectOne('select id, product_id from batches where id = ? for update', [$l['batch_id']]);
            if ($batch === null || (int) $batch->product_id !== $l['data']->productId) {
                throw new InvalidArgumentException("Batch {$l['batch_id']} is not a batch of product {$l['data']->productId}.");
            }
            $wanted[(int) $batch->id] = ($wanted[(int) $batch->id] ?? 0) + $l['units'];
        }

        foreach ($wanted as $batchId => $units) {
            $delivered = (int) $db->selectOne(
                'select coalesce(sum(units_base_units), 0) as n from receipt_lots
                 where batch_id = ? and supplier_id = ? and replaced_by_correction_id is null',
                [$batchId, $supplierId],
            )->n;
            $returned = (int) $db->selectOne(
                "select coalesce(sum(l.units_base_units), 0) - coalesce((
                     select sum(x.units_base_units) from supplier_return_settlements x
                     join supplier_return_lines l2 on l2.tenant_id = x.tenant_id and l2.id = x.supplier_return_line_id
                     join supplier_returns r2 on r2.tenant_id = l2.tenant_id and r2.id = l2.supplier_return_id
                     where x.kind = 'cancel' and l2.batch_id = ? and r2.supplier_id = ?), 0) as n
                 from supplier_return_lines l
                 join supplier_returns r on r.tenant_id = l.tenant_id and r.id = l.supplier_return_id
                 where l.batch_id = ? and r.supplier_id = ?",
                [$batchId, $supplierId, $batchId, $supplierId],
            )->n;
            if ($returned + $units > $delivered) {
                throw new ReturnRefused('over_batch_delivered');
            }
        }
    }

    /** The line, locked, with its supplier, open units and open cost; refused when closed. */
    private function openLine(Connection $db, int $lineId, bool $lock = true): object
    {
        $line = $db->selectOne(
            'select l.*, r.supplier_id from supplier_return_lines l
             join supplier_returns r on r.tenant_id = l.tenant_id and r.id = l.supplier_return_id
             where l.id = ?',
            [$lineId],
        );
        if ($line === null) {
            throw new InvalidArgumentException("Return line {$lineId} is not in this store.");
        }
        if ($lock) {
            // Lines are insert-only: the product's with_supplier balance row serialises settlements.
            $db->select(
                "select 1 from stock_balances where tenant_id = ? and branch_id = ? and product_id = ? and stock_state = 'with_supplier' for update",
                [$line->tenant_id, $line->branch_id, $line->product_id],
            );
        }
        $settled = $db->selectOne(
            'select coalesce(sum(units_base_units), 0) as units, coalesce(sum(cost_paisa), 0) as cost
             from supplier_return_settlements where supplier_return_line_id = ?',
            [$lineId],
        );
        $line->open_units = (int) $line->units_base_units - (int) $settled->units;
        $line->open_cost = (int) $line->cost_paisa - (int) $settled->cost;
        if ($line->open_units <= 0) {
            throw new ReturnRefused('line_closed');
        }

        return $line;
    }

    /** @param array{0: ?int, 1: ?int, 2: ?string, 3: ?string} $credit */
    private function settle(Connection $db, object $tenancy, object $line, int $documentId, string $kind, int $units, int $cost, User $by, array $credit): void
    {
        $db->insert(
            'insert into supplier_return_settlements (tenant_id, legal_entity_id, branch_id, supplier_return_line_id, document_id, kind,
                 units_base_units, cost_paisa, credit_paisa, tax_paisa, credit_note_number, credit_note_date, created_by_user_id)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $line->id, $documentId, $kind, $units, $cost, ...$credit, $by->id],
        );
    }

    /** The invoice line a lot was received on, or its quick-receive line while unsettled. */
    private function lotReceipt(Connection $db, object $lot, int $productId): ?object
    {
        $columns = 'l.billed_packs, l.bonus_packs, l.rate_paisa, l.discount_paisa, k.pack_units';
        if ($lot->quick_receive_line_id !== null) {
            return $db->selectOne(
                "select {$columns} from supplier_invoice_lines l join packs k on k.id = l.pack_id where l.quick_receive_line_id = ?",
                [$lot->quick_receive_line_id],
            ) ?? $db->selectOne(
                'select q.packs as billed_packs, 0 as bonus_packs, q.rate_paisa, 0 as discount_paisa, k.pack_units
                 from quick_receive_lines q join packs k on k.id = q.pack_id where q.id = ?',
                [$lot->quick_receive_line_id],
            );
        }

        return $db->selectOne(
            "select {$columns} from supplier_invoice_lines l
             join supplier_invoices i on i.tenant_id = l.tenant_id and i.id = l.supplier_invoice_id
             join packs k on k.id = l.pack_id
             where i.document_id = ? and l.product_id = ? order by l.line_no limit 1",
            [$lot->document_id, $productId],
        );
    }

    private function largestPack(Connection $db, int $productId): int
    {
        return (int) $db->selectOne('select id from packs where product_id = ? order by pack_units desc, id limit 1', [$productId])->id;
    }

    private static function id(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}

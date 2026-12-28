<?php

namespace App\Modules\Stock;

use App\Modules\Stock\Data\StockCountData;
use App\Modules\Stock\Exceptions\CountRefused;
use App\Modules\Sync\PostedThrough;
use App\Modules\Tenancy\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Posts an opening stock or stock count document at once, in the caller's tenant transaction
 * (STK-7, STK-10, Q-093, Q-098, Q-104, Q-105). Both post the same way (method rule 11 in
 * docs/worked-examples/costing.md):
 *
 * - an uncounted product's line is its first count: opening units = counted - ledger quantity,
 *   valued at the rate, the difference from the value recorded since go-live posted as
 *   OPENING_BALANCE; the product becomes counted (E11, E14);
 * - a counted product's difference is valued at the average, or at the rate when Q <= 0, and
 *   posted as COUNT_VARIANCE, positive a loss (E12, E15, E16);
 * - an opening stock line for a counted product refuses the whole document (Q-104).
 *
 * The count records `counted_at` (server time it posted) and every device's posted-through mark
 * in the branch, so a bill that happened before it but posts later adjusts it (SalePoster).
 * Product rows are locked in sorted product order before the marks are read (STK-9).
 */
final class CountPoster
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly BackOfficeDocument $documents,
        private readonly StockLedger $stock,
        private readonly CostLedger $costs,
        private readonly PostedThrough $postedThrough,
    ) {}

    /** @return int the documents.id */
    public function post(StockCountData $count, User $by): int
    {
        $tenancy = $this->access->authorize($by, 'count stock');

        if (! in_array($count->kind, StockCountData::KINDS, true)) {
            throw new InvalidArgumentException("Unknown count kind {$count->kind}.");
        }
        if ($count->lines === []) {
            throw new InvalidArgumentException('A count needs at least one line.');
        }

        $seen = [];
        foreach ($count->lines as $line) {
            if ($line->countedUnits < 0) {
                throw new InvalidArgumentException('Counted units cannot be negative.');
            }
            if (isset($seen[$line->productId])) {
                throw new InvalidArgumentException("Product {$line->productId} is on more than one line.");
            }
            $seen[$line->productId] = true;
        }

        $db = $this->db->connection();

        // A savepoint inside the caller's transaction: a refusal leaves nothing behind.
        return $db->transaction(fn () => $this->write($db, $tenancy, $count, $by));
    }

    private function write(Connection $db, object $tenancy, StockCountData $count, User $by): int
    {
        $states = $this->costs->lock($db, $tenancy, array_map(fn ($l) => $l->productId, $count->lines));

        if ($count->kind === 'opening_stock') {
            foreach ($states as $state) {
                if ($state->counted) {
                    throw new CountRefused('product_already_counted');
                }
            }
        }

        $unpriced = array_values(array_filter($states, fn (CostState $s) => ! $s->counted && ! $s->hasRate()));
        if ($unpriced !== []) {
            throw new CountRefused('product_without_cost', array_map(fn (CostState $s) => $s->productId, $unpriced));
        }

        $document = $this->documents->create($db, $tenancy, $count->kind, $by->id);

        // Read under the product locks: a bill of these products posts either before (and under
        // the mark) or after this count.
        $stockCount = $db->selectOne(
            'insert into stock_counts (tenant_id, legal_entity_id, branch_id, document_id, started_at, counted_at)
             values (?, ?, ?, ?, ?, clock_timestamp()) returning id',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $document->id, $count->startedAt->format('Y-m-d\TH:i:s.uP')],
        );

        foreach ($this->postedThrough->marks($tenancy->branch_id) as $mark) {
            $db->insert(
                'insert into stock_count_marks (tenant_id, legal_entity_id, branch_id, stock_count_id, device_id, install_epoch, posted_through_sequence)
                 values (?, ?, ?, ?, ?, ?, ?)',
                [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $stockCount->id, $mark['device_id'], $mark['install_epoch'], $mark['device_sequence']],
            );
        }

        $lines = $count->lines;
        usort($lines, fn ($a, $b) => $a->productId <=> $b->productId);

        $movements = [];
        $facts = [];

        foreach ($lines as $line) {
            $state = $states[$line->productId];
            $ledger = $state->quantity;
            $first = ! $state->counted;
            // Kept for the nightly replay: the trade price behind it may change (Q-265).
            $rate = $first ? [$state->rateAmount, $state->rateUnits] : [null, null];

            if ($first) {
                $recorded = $this->recordedSinceGoLive($db, $tenancy, $line->productId);
                $facts[] = [$line->productId, 'OPENING_BALANCE', $this->costs->firstCount($state, $line->countedUnits, $recorded)];
            } else {
                $facts[] = [$line->productId, 'COUNT_VARIANCE', $this->costs->recount($state, $line->countedUnits)];
            }

            $db->insert(
                'insert into stock_count_lines (tenant_id, legal_entity_id, branch_id, stock_count_id, product_id, counted_units, ledger_units, first_count, rate_amount_paisa, rate_units)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $stockCount->id, $line->productId, $line->countedUnits, $ledger, $first, ...$rate],
            );

            $units = $line->countedUnits - $ledger;
            if ($units !== 0) {
                $movements[] = [
                    'product_id' => $line->productId,
                    'batch_id' => null,
                    'stock_state' => 'saleable',
                    'quantity_base_units' => $units,
                    'source_line_id' => null,
                ];
            }
        }

        $this->stock->record($db, $tenancy, $document, $movements);

        foreach ($states as $state) {
            $this->costs->save($db, $tenancy, $state);
        }

        foreach ($facts as [$productId, $category, $amount]) {
            $this->costs->fact($db, $tenancy, $document->id, null, $productId, $category, $amount);
        }

        return $document->id;
    }

    /**
     * The value an uncounted product's postings have recorded in the branch since go-live: its
     * receipt costs less its COGS (method rule 11, E11). Receipt costs are those CostLedger took
     * into stock: each quick-receive line at its quick-receive cost; each invoice line at its cost
     * (billed packs x rate - discount, plus the tax under the unregistered profile), less, for a
     * line that settles a quick-receive, the settled units' share of it, whose difference from the
     * quick-receive cost went to COST_VARIANCE (Q-102).
     */
    private function recordedSinceGoLive(Connection $db, object $tenancy, int $productId): int
    {
        $receipts = (int) $db->selectOne(
            'select coalesce(sum(packs * rate_paisa), 0) as v from quick_receive_lines
             where tenant_id = ? and branch_id = ? and product_id = ?',
            [$tenancy->tenant_id, $tenancy->branch_id, $productId],
        )->v;

        $invoiceLines = $db->select(
            'select l.billed_packs, l.bonus_packs, l.rate_paisa, l.discount_paisa, l.tax_paisa, i.tax_profile,
                    p.pack_units, q.packs as quick_packs, qp.pack_units as quick_pack_units
             from supplier_invoice_lines l
             join supplier_invoices i on i.tenant_id = l.tenant_id and i.id = l.supplier_invoice_id
             join packs p on p.id = l.pack_id
             left join quick_receive_lines q on q.tenant_id = l.tenant_id and q.id = l.quick_receive_line_id
             left join packs qp on qp.id = q.pack_id
             where l.tenant_id = ? and l.branch_id = ? and l.product_id = ?',
            [$tenancy->tenant_id, $tenancy->branch_id, $productId],
        );

        foreach ($invoiceLines as $l) {
            $cost = CostLedger::receiptCost(
                (int) $l->billed_packs, (int) $l->rate_paisa, (int) $l->discount_paisa, (int) $l->tax_paisa, $l->tax_profile === 'registered',
            );

            if ($l->quick_packs !== null) {
                $units = CostLedger::multiply((int) $l->billed_packs + (int) $l->bonus_packs, (int) $l->pack_units);
                $quickUnits = CostLedger::multiply((int) $l->quick_packs, (int) $l->quick_pack_units);
                $cost -= CostLedger::settledCost($cost, $quickUnits, $units);
            }

            $receipts += $cost;
        }

        $cogs = (int) $db->selectOne(
            "select coalesce(sum(amount_paisa), 0) as v from posting_facts
             where tenant_id = ? and branch_id = ? and product_id = ? and category = 'COGS'",
            [$tenancy->tenant_id, $tenancy->branch_id, $productId],
        )->v;

        return $receipts - $cogs;
    }
}

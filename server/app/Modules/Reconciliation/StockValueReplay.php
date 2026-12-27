<?php

namespace App\Modules\Reconciliation;

use App\Modules\Stock\CostLedger;
use App\Modules\Stock\CostState;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * The stock value check (ACC-2, STK-3; Q-183; core-tables.md section 19e): per product, the costing
 * method re-run in memory with CostLedger over the product's documents in document order, each with
 * its own inputs, then compared with product_costs. Reports only (Q-037).
 *
 * Each document starts from the cost row as the last document left it, with Q the sum of the
 * product's saleable movements so far (as CostLedger::lock). It saves only when the state changed
 * (as CostLedger::save).
 *
 * The trade price an uncounted product falls back to only reaches the cost row through a first
 * count of a product with no row yet. Such a count takes its value as CountPoster set it, its
 * OPENING_BALANCE fact plus the value recorded before it (receipt costs less COGS facts), and the
 * rate kept on its line; a line from before rates were kept takes today's trade price (Q-265).
 */
final class StockValueReplay
{
    public function __construct(private readonly CostLedger $costs) {}

    /** @return list<array{subject: string, expected: string, found: string, details: array}> */
    public function differences(Connection $db, object $branch): array
    {
        $inputs = $this->load($db, $branch);
        $differences = [];

        foreach ($inputs['products'] as $productId) {
            try {
                $replayed = $this->replay($productId, $inputs);
                $failure = null;
            } catch (InvalidArgumentException $e) {
                $replayed = null;
                $failure = $e->getMessage();
            }
            $stored = $inputs['stored'][$productId] ?? null;

            if ($failure === null && $replayed === $stored) {
                continue;
            }

            $differences[] = [
                'subject' => "product {$productId}",
                'expected' => $failure === null ? self::describe($replayed) : 'replay failed',
                'found' => self::describe($stored),
                'details' => ['replayed' => $replayed, 'stored' => $stored, 'failure' => $failure],
            ];
        }

        return $differences;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{counted: bool, value: int, rate_amount: ?int, rate_units: ?int}|null the cost row the documents leave
     */
    private function replay(int $productId, array $in): ?array
    {
        $row = null;
        $quantity = 0;
        $receipts = 0;
        $cogs = 0;

        foreach ($in['documents'][$productId] ?? [] as $documentId => $docType) {
            $state = new CostState(
                productId: $productId,
                counted: $row['counted'] ?? false,
                quantity: $quantity,
                value: $row['value'] ?? 0,
                rateAmount: $row['rate_amount'] ?? null,
                rateUnits: $row['rate_units'] ?? null,
            );
            $moves = $in['moves'][$productId][$documentId] ?? [];

            match ($docType) {
                'sale', 'return' => $this->sold($state, $documentId, $moves, $in),
                'sale_void', 'sale_cancel' => $this->restoreEach($state, $moves, fn ($m) => $in['reversals'][$documentId][$m->source_line_id] ?? 0),
                'quarantine_release' => $this->restoreEach($state, $moves, fn ($m) => $in['lots'][$documentId][$m->source_line_id] ?? 0),
                'supplier_return_cancel' => $this->restoreEach($state, $moves, fn ($m) => $in['cancels'][$documentId] ?? 0),
                'supplier_return', 'recall_pull' => $this->issueEach($state, $moves),
                'purchase' => $receipts += $this->purchased($state, $in['invoice'][$productId][$documentId] ?? []),
                'quick_receive' => $receipts += $this->quickReceived($state, $in['quick'][$productId][$documentId] ?? []),
                'opening_stock', 'stock_count' => $this->counted($state, $in['count'][$productId][$documentId], $row === null, ($in['opening'][$documentId][$productId] ?? 0) + $receipts - $cogs),
                default => throw new InvalidArgumentException("The replay does not cost a {$docType} document ({$documentId})."),
            };

            foreach ($moves as $m) {
                $quantity += (int) $m->quantity_base_units;
            }
            $cogs += $in['cogs'][$productId][$documentId] ?? 0;

            if ($state->changed) {
                if ($state->counted && $state->quantity > 0) {
                    $state->rateAmount = $state->value;
                    $state->rateUnits = $state->quantity;
                }
                $row = [
                    'counted' => $state->counted,
                    'value' => $state->counted ? $state->value : 0,
                    'rate_amount' => $state->rateAmount,
                    'rate_units' => $state->rateUnits,
                ];
            }
        }

        return $row;
    }

    /** A sale or exchange: units out at the cost when posted, then units moved back against a count (Q-098). */
    private function sold(CostState $state, int $documentId, array $moves, array $in): void
    {
        foreach ($moves as $m) {
            $units = (int) $m->quantity_base_units;
            if ($units < 0) {
                $this->costs->issue($state, -$units);
            } else {
                $this->costs->restore($state, $units, $in['adjustments'][$documentId][$m->source_line_id] ?? 0);
            }
        }
    }

    private function restoreEach(CostState $state, array $moves, \Closure $cost): void
    {
        foreach ($moves as $m) {
            $this->costs->restore($state, (int) $m->quantity_base_units, (int) $cost($m));
        }
    }

    private function issueEach(CostState $state, array $moves): void
    {
        foreach ($moves as $m) {
            $this->costs->issue($state, -(int) $m->quantity_base_units);
        }
    }

    /**
     * @param  list<array{units: int, cost: int, quick: ?array{units: int, cost: int}}>  $lines
     * @return int the receipt cost recorded, as CountPoster counts it (a settling line less the settled units' cost)
     */
    private function purchased(CostState $state, array $lines): int
    {
        $recorded = 0;
        foreach ($lines as $l) {
            if ($l['quick'] !== null) {
                $this->costs->settle($state, $l['units'], $l['cost'], $l['quick']['units'], $l['quick']['cost']);
                $recorded += $l['cost'] - CostLedger::settledCost($l['cost'], $l['quick']['units'], $l['units']);
            } else {
                if ($l['units'] > 0) {
                    $this->costs->receive($state, $l['units'], $l['cost']);
                }
                $recorded += $l['cost'];
            }
        }

        return $recorded;
    }

    /**
     * @param  list<array{units: int, cost: int}>  $lines
     * @return int the receipt cost recorded
     */
    private function quickReceived(CostState $state, array $lines): int
    {
        foreach ($lines as $l) {
            $this->costs->receive($state, $l['units'], $l['cost']);
        }

        return array_sum(array_column($lines, 'cost'));
    }

    /**
     * @param  array{counted: int, first: bool, rate: ?array{int, int}}  $line
     * @param  bool  $noRow  the product has no cost row yet, so the count used the trade price of its day
     * @param  int  $value  that count's value: its OPENING_BALANCE plus the value recorded before it
     */
    private function counted(CostState $state, array $line, bool $noRow, int $value): void
    {
        if ($line['first'] && $noRow) {
            $state->counted = true;
            $state->quantity = $line['counted'];
            $state->value = $value;
            [$state->rateAmount, $state->rateUnits] = $line['rate'] ?? [null, null];
            $state->changed = true;
        } elseif ($line['first']) {
            $this->costs->firstCount($state, $line['counted'], 0);
        } else {
            $this->costs->recount($state, $line['counted']);
        }
    }

    /** Everything the replay reads for one branch, grouped by product and document. */
    private function load(Connection $db, object $branch): array
    {
        $b = [$branch->tenant_id, $branch->id];
        $in = ['products' => [], 'documents' => [], 'moves' => [], 'stored' => [], 'invoice' => [], 'quick' => [],
            'count' => [], 'adjustments' => [], 'reversals' => [], 'lots' => [], 'cancels' => [], 'cogs' => [], 'opening' => []];
        $documents = [];

        foreach ($db->select(
            "select m.product_id, m.document_id, d.doc_type, m.quantity_base_units, m.source_line_id
             from stock_movements m join documents d on d.tenant_id = m.tenant_id and d.id = m.document_id
             where m.tenant_id = ? and m.branch_id = ? and m.stock_state = 'saleable' order by m.document_id, m.id", $b) as $m) {
            $in['moves'][(int) $m->product_id][(int) $m->document_id][] = $m;
            $documents[(int) $m->product_id][(int) $m->document_id] = $m->doc_type;
        }

        foreach ($db->select(
            'select i.document_id, i.tax_profile, l.product_id, l.billed_packs, l.bonus_packs, l.rate_paisa, l.discount_paisa, l.tax_paisa,
                    p.pack_units, q.packs as quick_packs, q.rate_paisa as quick_rate, qp.pack_units as quick_pack_units
             from supplier_invoices i
             join supplier_invoice_lines l on l.tenant_id = i.tenant_id and l.supplier_invoice_id = i.id
             join packs p on p.id = l.pack_id
             left join quick_receive_lines q on q.tenant_id = l.tenant_id and q.id = l.quick_receive_line_id
             left join packs qp on qp.id = q.pack_id
             where i.tenant_id = ? and i.branch_id = ? order by i.document_id, l.line_no', $b) as $l) {
            $productId = (int) $l->product_id;
            $documents[$productId][(int) $l->document_id] = 'purchase';
            $in['invoice'][$productId][(int) $l->document_id][] = [
                'units' => CostLedger::multiply((int) $l->billed_packs + (int) $l->bonus_packs, (int) $l->pack_units),
                'cost' => CostLedger::receiptCost((int) $l->billed_packs, (int) $l->rate_paisa, (int) $l->discount_paisa, (int) $l->tax_paisa, $l->tax_profile === 'registered'),
                'quick' => $l->quick_packs === null ? null : [
                    'units' => CostLedger::multiply((int) $l->quick_packs, (int) $l->quick_pack_units),
                    'cost' => CostLedger::multiply((int) $l->quick_packs, (int) $l->quick_rate),
                ],
            ];
        }

        foreach ($db->select(
            'select r.document_id, l.product_id, l.packs, l.rate_paisa, p.pack_units
             from quick_receives r join quick_receive_lines l on l.tenant_id = r.tenant_id and l.quick_receive_id = r.id
             join packs p on p.id = l.pack_id
             where r.tenant_id = ? and r.branch_id = ? order by l.id', $b) as $l) {
            $in['quick'][(int) $l->product_id][(int) $l->document_id][] = [
                'units' => CostLedger::multiply((int) $l->packs, (int) $l->pack_units),
                'cost' => CostLedger::multiply((int) $l->packs, (int) $l->rate_paisa),
            ];
        }

        foreach ($db->select(
            'select c.document_id, d.doc_type, l.product_id, l.counted_units, l.first_count,
                    coalesce(l.rate_amount_paisa, t.trade_price_paisa) as rate_amount,
                    case when l.rate_amount_paisa is null then t.trade_price_units else l.rate_units end as rate_units
             from stock_counts c join stock_count_lines l on l.tenant_id = c.tenant_id and l.stock_count_id = c.id
             left join tenant_products t on t.tenant_id = l.tenant_id and t.branch_id = l.branch_id and t.product_id = l.product_id
             join documents d on d.tenant_id = c.tenant_id and d.id = c.document_id
             where c.tenant_id = ? and c.branch_id = ?', $b) as $l) {
            $documents[(int) $l->product_id][(int) $l->document_id] = $l->doc_type;
            $in['count'][(int) $l->product_id][(int) $l->document_id] = ['counted' => (int) $l->counted_units, 'first' => (bool) $l->first_count,
                'rate' => $l->rate_amount === null ? null : [(int) $l->rate_amount, (int) $l->rate_units]];
        }

        foreach ($db->select('select sale_document_id, line_id, amount_paisa from stock_count_adjustments where tenant_id = ? and branch_id = ?', $b) as $a) {
            $in['adjustments'][(int) $a->sale_document_id][$a->line_id] = (int) $a->amount_paisa;
        }
        foreach ($db->select(
            "select f.document_id, f.line_id, f.amount_paisa from posting_facts f join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             where f.tenant_id = ? and f.branch_id = ? and f.category = 'COGS_REVERSAL' and d.doc_type in ('sale_void', 'sale_cancel')", $b) as $f) {
            $in['reversals'][(int) $f->document_id][$f->line_id] = (int) $f->amount_paisa;
        }
        foreach ($db->select(
            "select r.resolved_document_id, r.line_id, r.cost_paisa from return_lines r join documents d on d.tenant_id = r.tenant_id and d.id = r.resolved_document_id
             where r.tenant_id = ? and r.branch_id = ? and d.doc_type = 'quarantine_release'", $b) as $l) {
            $in['lots'][(int) $l->resolved_document_id][$l->line_id] = (int) $l->cost_paisa;
        }
        foreach ($db->select("select document_id, cost_paisa from supplier_return_settlements where tenant_id = ? and branch_id = ? and kind = 'cancel'", $b) as $s) {
            $in['cancels'][(int) $s->document_id] = (int) $s->cost_paisa;
        }

        foreach ($db->select('select product_id, counted, value_paisa, rate_amount_paisa, rate_units from product_costs where tenant_id = ? and branch_id = ?', $b) as $c) {
            $in['stored'][(int) $c->product_id] = [
                'counted' => (bool) $c->counted,
                'value' => (int) $c->value_paisa,
                'rate_amount' => $c->rate_amount_paisa === null ? null : (int) $c->rate_amount_paisa,
                'rate_units' => $c->rate_units === null ? null : (int) $c->rate_units,
            ];
        }
        foreach ($db->select(
            "select f.document_id, f.product_id, f.category, sum(f.amount_paisa)::bigint as amount
             from posting_facts f join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             where f.tenant_id = ? and f.branch_id = ? and f.product_id is not null
               and (f.category = 'COGS' or (f.category = 'OPENING_BALANCE' and d.doc_type in ('opening_stock', 'stock_count')))
             group by f.document_id, f.product_id, f.category", $b) as $f) {
            if ($f->category === 'COGS') {
                $in['cogs'][(int) $f->product_id][(int) $f->document_id] = (int) $f->amount;
            } else {
                $in['opening'][(int) $f->document_id][(int) $f->product_id] = (int) $f->amount;
            }
        }

        foreach ($documents as $productId => $docs) {
            ksort($docs);
            $in['documents'][$productId] = $docs;
        }
        $products = array_unique([...array_keys($documents), ...array_keys($in['stored'])]);
        sort($products);
        $in['products'] = $products;

        return $in;
    }

    /** @param  array{counted: bool, value: int, rate_amount: ?int, rate_units: ?int}|null  $row */
    private static function describe(?array $row): string
    {
        if ($row === null) {
            return 'no cost row';
        }
        $rate = $row['rate_amount'] === null ? 'none' : "{$row['rate_amount']}/{$row['rate_units']}";

        return ($row['counted'] ? 'counted' : 'uncounted').", value {$row['value']}, rate {$rate}";
    }
}

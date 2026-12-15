<?php

namespace Tests\Feature\Stock;

use App\Modules\Returns\Quarantine;
use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Data\SupplierReturnLineData;
use App\Modules\Stock\Exceptions\ReturnRefused;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\ReturnFixtures;
use Tests\TestCase;

/**
 * Returns to a distributor and their credits (slice 13b; RET-4, STK-4, STK-3; Q-171, Q-172,
 * Q-177 to Q-179; core-tables.md section 19d; flags.md PURCHASE_RETURN_VARIANCE, INPUT_TAX).
 *
 * Service surface chosen for these tests: `App\Modules\Stock\SupplierReturns`, used inside the
 * back-office tenant transaction by an owner or manager:
 * - `send(SupplierReturnData, User): int` posts a `supplier_return` document and returns its id;
 *   a line is `SupplierReturnLineData(productId, reason, packId, packs, batchId, quarantineLotId)`,
 *   either packs of a pack from saleable stock or a whole quarantine lot;
 * - `credit(lineId, creditPaisa, taxPaisa, creditNoteNumber, creditNoteDate, User): int` posts a
 *   `supplier_return_credit` document closing the line's open units;
 * - `cancel(lineId, units, User): int` posts a `supplier_return_cancel` document;
 * - `suggestedCredit(lineId, User): int` and `openLines(User): list<object>`.
 * Refusals throw `App\Modules\Stock\Exceptions\ReturnRefused` with a `reason`.
 *
 * Brufen: a box of 10, reference MRP Rs 10.00, trade price Rs 8.00 a box. Counted: 100 units worth
 * Rs 80.00 (80 paisa a unit).
 */
class SupplierReturnsTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use ReturnFixtures;

    private array $acme;

    private array $device;

    private int $manager;

    private int $supplier;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->counted($this->acme, $this->brufen['product_id'], 100, 8_000);
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function returns(Closure $call): mixed
    {
        return $this->asUser($this->acme, $this->manager, fn (User $user) => $call(app(SupplierReturns::class), $user));
    }

    /** @param  list<SupplierReturnLineData>  $lines */
    private function sendReturn(array $lines, ?int $supplier = null): int
    {
        return $this->returns(fn (SupplierReturns $r, User $u) => $r->send(new SupplierReturnData($supplier ?? $this->supplier, $lines), $u));
    }

    private function line(int $packs, string $reason = 'expired', ?int $batchId = null, ?array $product = null): SupplierReturnLineData
    {
        $product ??= $this->brufen;

        return new SupplierReturnLineData(productId: $product['product_id'], reason: $reason, packId: $product['pack_id'], packs: $packs, batchId: $batchId);
    }

    private function refused(Closure $call): string
    {
        try {
            $call();
        } catch (ReturnRefused $e) {
            return $e->reason;
        }
        $this->fail('expected a refusal');
    }

    /** @return list<object> the return's lines, in order */
    private function linesOf(int $documentId): array
    {
        return $this->fixture()->select('select l.* from supplier_return_lines l join supplier_returns r on r.tenant_id = l.tenant_id and r.id = l.supplier_return_id
            where r.document_id = ? order by l.id', [$documentId]);
    }

    private function docType(int $documentId): string
    {
        return $this->fixture()->selectOne('select doc_type from documents where id = ?', [$documentId])->doc_type;
    }

    /** @return list<array{0: string, 1: int}> (stock_state, quantity) of a document's movements */
    private function moves(int $documentId): array
    {
        return array_map(fn ($m) => [$m->stock_state, (int) $m->quantity_base_units], $this->fixture()->select(
            'select stock_state, quantity_base_units from stock_movements where document_id = ? order by id', [$documentId],
        ));
    }

    /** @return list<array{0: string, 1: int, 2: ?string}> (category, amount, line_id) of a document's facts */
    private function facts(int $documentId): array
    {
        return array_map(fn ($f) => [$f->category, (int) $f->amount_paisa, $f->line_id], $this->fixture()->select(
            'select category, amount_paisa, line_id from posting_facts where document_id = ? order by id', [$documentId],
        ));
    }

    private function batchId(string $number): int
    {
        return (int) $this->fixture()->selectOne('select id from batches where number = ?', [$number])->id;
    }

    private function receiveBatch(int $supplier, int $boxes, string $number, int $rate = 800, int $bonus = 0, int $discount = 0, string $invoice = 'INV-1'): void
    {
        $this->postPurchase($this->acme, $this->manager, $this->invoice(
            $supplier,
            [$this->invoiceLine($this->brufen, $boxes, $rate, bonusPacks: $bonus, discountPaisa: $discount, batches: [$this->batchRow($boxes + $bonus, $number, '2028-06', 1000)])],
            $invoice,
            warningsChecked: true,
        ));
    }

    /** A sale of 10 units through the counter, then a return of $units into quarantine; returns the lot. */
    private function quarantineLot(int $units): object
    {
        $sale = $this->sale($this->device, 1, [$this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], 10)]);
        $this->sendSale($this->device, $sale)->assertOk();
        $return = $this->returnDoc($this->device, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], $units, $units * 100)]);
        $this->sendSale($this->device, $return)->assertOk();

        return $this->returnLinesOf($return['doc_id'])[0];
    }

    public function test_RET_4_return_moves_units_to_with_supplier_at_average_cost(): void
    {
        $document = $this->sendReturn([$this->line(3)]);

        $this->assertSame('supplier_return', $this->docType($document));
        $this->assertSame([['saleable', -30], ['with_supplier', 30]], $this->moves($document));
        $this->assertSame([], $this->facts($document), 'no posting fact at sending');
        $this->assertSame(70, $this->balance($this->acme, $this->brufen['product_id']));
        $this->assertSame(30, $this->balance($this->acme, $this->brufen['product_id'], 'with_supplier'));
        $this->assertCostState($this->acme, $this->brufen['product_id'], 70, 5_600);

        $line = $this->linesOf($document)[0];
        $this->assertSame([30, 2_400, 'expired', 'saleable', null], [(int) $line->units_base_units, (int) $line->cost_paisa, $line->reason, $line->from_state, $line->quarantine_lot_id]);
    }

    public function test_RET_4_uncounted_product_returns_at_rate(): void
    {
        $panadol = $this->makeProduct('Panadol 500mg', 20, 600);
        $this->activate($this->acme, $panadol['product_id'], 450, 20);

        // Uncounted: its quantity is unknown, so no on-hand cap; cost at the rate (450 a box of 20).
        $document = $this->sendReturn([$this->line(2, 'damaged', product: $panadol)]);

        $this->assertSame(900, (int) $this->linesOf($document)[0]->cost_paisa);
        $this->assertSame([['saleable', -40], ['with_supplier', 40]], $this->moves($document));
    }

    public function test_RET_4_return_capped_at_saleable_on_hand(): void
    {
        $this->assertSame('over_on_hand', $this->refused(fn () => $this->sendReturn([$this->line(11)])));
        $this->assertSame(100, $this->balance($this->acme, $this->brufen['product_id']));
        $this->assertSame(0, (int) $this->fixture()->selectOne('select count(*) as n from supplier_returns')->n, 'nothing posted');

        // Two lines of the same product count together.
        $this->assertSame('over_on_hand', $this->refused(fn () => $this->sendReturn([$this->line(6), $this->line(5, 'saleable')])));
        $this->sendReturn([$this->line(6), $this->line(4, 'saleable')]);
        $this->assertSame(0, $this->balance($this->acme, $this->brufen['product_id']));
    }

    public function test_RET_4_quarantine_lot_returned_whole_at_its_cost(): void
    {
        // 10 units sold at 80 paisa (COGS 800), 3 returned: a lot of 3 units costing 240.
        $lot = $this->quarantineLot(3);
        $this->assertSame(240, (int) $lot->cost_paisa);

        $document = $this->sendReturn([new SupplierReturnLineData(productId: $this->brufen['product_id'], reason: 'damaged', quarantineLotId: (int) $lot->id)]);

        $this->assertSame([['quarantine', -3], ['with_supplier', 3]], $this->moves($document));
        $line = $this->linesOf($document)[0];
        $this->assertSame([3, 240, 'quarantine', (int) $lot->id], [(int) $line->units_base_units, (int) $line->cost_paisa, $line->from_state, (int) $line->quarantine_lot_id]);
        $row = $this->fixture()->selectOne('select state, resolved_document_id from return_lines where id = ?', [$lot->id]);
        $this->assertSame(['with_supplier', $document], [$row->state, (int) $row->resolved_document_id]);
        $this->assertSame(0, $this->balance($this->acme, $this->brufen['product_id'], 'quarantine'));
        $this->assertCostState($this->acme, $this->brufen['product_id'], 90, 7_200, message: 'saleable cost untouched');

        // The lot has left quarantine: it cannot be sent again.
        $this->assertSame('lot_not_in_quarantine', $this->refused(fn () => $this->sendReturn([new SupplierReturnLineData(productId: $this->brufen['product_id'], reason: 'damaged', quarantineLotId: (int) $lot->id)])));
    }

    public function test_RET_4_batch_return_capped_at_supplier_deliveries_less_returns(): void
    {
        $other = $this->makeSupplier($this->acme, 'Getz Pharma');
        $this->receiveBatch($this->supplier, 5, 'A1', invoice: 'INV-1');
        $this->receiveBatch($other, 5, 'A1', invoice: 'G-1');
        $a1 = $this->batchId('A1');

        // This supplier delivered 50 units of A1; the other supplier's 50 do not count.
        $this->assertSame('over_batch_delivered', $this->refused(fn () => $this->sendReturn([$this->line(6, batchId: $a1)])));
        $first = $this->sendReturn([$this->line(3, batchId: $a1)]);
        $this->assertSame('over_batch_delivered', $this->refused(fn () => $this->sendReturn([$this->line(3, batchId: $a1)])));

        // A cancelled part no longer counts.
        $this->returns(fn (SupplierReturns $r, User $u) => $r->cancel((int) $this->linesOf($first)[0]->id, 10, $u));
        $this->sendReturn([$this->line(3, batchId: $a1)]);
        $this->assertSame('over_batch_delivered', $this->refused(fn () => $this->sendReturn([$this->line(1, batchId: $a1)])));

        // The other supplier's units of A1 go back to the other supplier.
        $this->sendReturn([$this->line(5, batchId: $a1)], $other);
    }

    public function test_RET_4_credit_posts_variance_with_line_reason(): void
    {
        $document = $this->sendReturn([$this->line(3, 'expired'), $this->line(2, 'saleable')]);
        [$expired, $rate] = $this->linesOf($document);

        $credit = $this->returns(fn (SupplierReturns $r, User $u) => $r->credit((int) $expired->id, 2_000, 0, 'CN-7', '2026-12-20', $u));

        $this->assertSame('supplier_return_credit', $this->docType($credit));
        $this->assertSame([['with_supplier', -30]], $this->moves($credit), 'the units leave with supplier; nothing comes in');
        $this->assertSame([['PURCHASE_RETURN_VARIANCE', 400, $expired->line_id]], $this->facts($credit), 'cost held 2,400 less credit 2,000: a loss of 400 on the expired line');
        $settlement = $this->fixture()->selectOne('select * from supplier_return_settlements where document_id = ?', [$credit]);
        $this->assertSame(['credit', 30, 2_400, 2_000, 0, 'CN-7', '2026-12-20'], [
            $settlement->kind, (int) $settlement->units_base_units, (int) $settlement->cost_paisa, (int) $settlement->credit_paisa,
            (int) $settlement->tax_paisa, $settlement->credit_note_number, (string) $settlement->credit_note_date,
        ]);

        // A credit above the cost held is a negative variance.
        $credit2 = $this->returns(fn (SupplierReturns $r, User $u) => $r->credit((int) $rate->id, 1_700, 0, 'CN-8', '2026-12-21', $u));
        $this->assertSame([['PURCHASE_RETURN_VARIANCE', -100, $rate->line_id]], $this->facts($credit2));
        $this->assertSame(0, $this->balance($this->acme, $this->brufen['product_id'], 'with_supplier'));

        // A credited line is closed.
        $this->assertSame('line_closed', $this->refused(fn () => $this->returns(fn (SupplierReturns $r, User $u) => $r->credit((int) $expired->id, 100, 0, 'CN-9', '2026-12-22', $u))));
        $this->assertSame('line_closed', $this->refused(fn () => $this->returns(fn (SupplierReturns $r, User $u) => $r->cancel((int) $expired->id, 10, $u))));
    }

    public function test_RET_4_zero_credit_closes_line_as_full_loss(): void
    {
        $line = $this->linesOf($this->sendReturn([$this->line(2, 'damaged')]))[0];

        $credit = $this->returns(fn (SupplierReturns $r, User $u) => $r->credit((int) $line->id, 0, 0, 'REJ-1', '2026-12-20', $u));

        $this->assertSame([['PURCHASE_RETURN_VARIANCE', 1_600, $line->line_id]], $this->facts($credit));
        $this->assertSame([], $this->returns(fn (SupplierReturns $r, User $u) => $r->openLines($u)));
    }

    public function test_RET_4_registered_credit_tax_posts_negative_input_tax(): void
    {
        $line = $this->linesOf($this->sendReturn([$this->line(3)]))[0];

        // Unregistered: a credit has no tax part.
        $this->assertSame('tax_unregistered', $this->refused(fn () => $this->returns(fn (SupplierReturns $r, User $u) => $r->credit((int) $line->id, 2_600, 300, 'CN-1', '2026-12-20', $u))));

        $this->setTaxProfile($this->acme, 'registered');
        $this->assertSame('tax_over_credit', $this->refused(fn () => $this->returns(fn (SupplierReturns $r, User $u) => $r->credit((int) $line->id, 200, 300, 'CN-1', '2026-12-20', $u))));

        // 2,600 credited, of which 300 sales tax: 2,300 against the cost held of 2,400.
        $credit = $this->returns(fn (SupplierReturns $r, User $u) => $r->credit((int) $line->id, 2_600, 300, 'CN-1', '2026-12-20', $u));
        $this->assertSame([['PURCHASE_RETURN_VARIANCE', 100, $line->line_id], ['INPUT_TAX', -300, $line->line_id]], $this->facts($credit));
    }

    public function test_RET_4_suggested_credit_from_batch_receipt_else_latest_invoice(): void
    {
        // Batch B7: 10 boxes billed at 800 less 500 discount, plus 2 bonus: 7,500 over 120 units.
        $this->receiveBatch($this->supplier, 10, 'B7', bonus: 2, discount: 500, invoice: 'INV-1');
        // A later invoice from the same supplier: 5 boxes at 900, no batch named on the return.
        Carbon::setTestNow('2026-12-15 11:00:00');
        $this->receiveBatch($this->supplier, 5, 'C1', rate: 900, invoice: 'INV-2');

        $document = $this->sendReturn([$this->line(3, batchId: $this->batchId('B7')), $this->line(2)]);
        [$batchLine, $plainLine] = $this->linesOf($document);

        $this->assertSame(1_875, $this->returns(fn (SupplierReturns $r, User $u) => $r->suggestedCredit((int) $batchLine->id, $u)), 'the batch\'s receipt: 7,500 x 30 / 120');
        $this->assertSame(1_800, $this->returns(fn (SupplierReturns $r, User $u) => $r->suggestedCredit((int) $plainLine->id, $u)), 'the supplier\'s latest invoice: 4,500 x 20 / 50');
    }

    public function test_RET_4_part_cancel_returns_units_at_cost_held(): void
    {
        $line = $this->linesOf($this->sendReturn([$this->line(5)]))[0];
        $this->assertCostState($this->acme, $this->brufen['product_id'], 50, 4_000);

        $cancel = $this->returns(fn (SupplierReturns $r, User $u) => $r->cancel((int) $line->id, 20, $u));

        $this->assertSame('supplier_return_cancel', $this->docType($cancel));
        $this->assertSame([['with_supplier', -20], ['saleable', 20]], $this->moves($cancel));
        $this->assertSame([], $this->facts($cancel));
        $this->assertCostState($this->acme, $this->brufen['product_id'], 70, 5_600, message: 'back at 1,600 of the 4,000 held');

        $this->assertSame('over_open_units', $this->refused(fn () => $this->returns(fn (SupplierReturns $r, User $u) => $r->cancel((int) $line->id, 31, $u))));
        $open = $this->returns(fn (SupplierReturns $r, User $u) => $r->openLines($u));
        $this->assertSame([30, 2_400], [(int) $open[0]->open_units, (int) $open[0]->open_cost_paisa]);

        // The last share takes the remainder of the cost held.
        $this->returns(fn (SupplierReturns $r, User $u) => $r->cancel((int) $line->id, 30, $u));
        $this->assertCostState($this->acme, $this->brufen['product_id'], 100, 8_000);
        $this->assertSame(0, $this->balance($this->acme, $this->brufen['product_id'], 'with_supplier'));
        $this->assertSame([], $this->returns(fn (SupplierReturns $r, User $u) => $r->openLines($u)));
    }

    public function test_RET_4_cancel_quarantine_line_restores_lot(): void
    {
        $lot = $this->quarantineLot(3);
        $line = $this->linesOf($this->sendReturn([new SupplierReturnLineData(productId: $this->brufen['product_id'], reason: 'damaged', quarantineLotId: (int) $lot->id)]))[0];

        // A lot goes back whole (Q-179).
        $this->assertSame('part_of_lot', $this->refused(fn () => $this->returns(fn (SupplierReturns $r, User $u) => $r->cancel((int) $line->id, 1, $u))));
        $cancel = $this->returns(fn (SupplierReturns $r, User $u) => $r->cancel((int) $line->id, 3, $u));

        $this->assertSame([['with_supplier', -3], ['quarantine', 3]], $this->moves($cancel));
        $row = $this->fixture()->selectOne('select state, resolved_document_id from return_lines where id = ?', [$lot->id]);
        $this->assertSame(['quarantine', null], [$row->state, $row->resolved_document_id]);

        // Back in quarantine, it can be released as before.
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(Quarantine::class)->release((int) $lot->id, $u));
        $this->assertSame(93, $this->balance($this->acme, $this->brufen['product_id']));
    }

    public function test_RET_4_open_claims_list_age_and_value(): void
    {
        $oldReturn = $this->sendReturn([$this->line(2, 'expired')]);
        $old = $this->linesOf($oldReturn)[0];
        // Sent 14 days ago (documents and returns take the database clock).
        $this->fixture()->update("update supplier_returns set returned_at = returned_at - interval '14 days' where document_id = ?", [$oldReturn]);
        [$closed, $fresh] = $this->linesOf($this->sendReturn([$this->line(1, 'damaged'), $this->line(3, 'recalled')]));
        $this->returns(fn (SupplierReturns $r, User $u) => $r->credit((int) $closed->id, 800, 0, 'CN-1', '2026-12-15', $u));

        $open = $this->returns(fn (SupplierReturns $r, User $u) => $r->openLines($u));

        $this->assertSame([
            [(int) $old->id, 'Muller & Phipps', 'Brufen 400mg', 'expired', 20, 1_600, 14],
            [(int) $fresh->id, 'Muller & Phipps', 'Brufen 400mg', 'recalled', 30, 2_400, 0],
        ], array_map(fn ($l) => [(int) $l->id, $l->supplier_name, $l->product_name, $l->reason, (int) $l->open_units, (int) $l->open_cost_paisa, (int) $l->age_days], $open));
    }
}

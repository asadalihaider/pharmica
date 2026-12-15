<?php

namespace Tests\Feature\Stock;

use App\Modules\Stock\Data\QuickReceiveLineData;
use App\Modules\Stock\Data\ReceivedBatchData;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Stock\ReceiptLots;
use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Batch, expiry and printed MRP at receiving, receipt lots and their corrections (slice 13a; STK-2,
 * SAF-2; Q-174 to Q-176; core-tables.md section 19c).
 *
 * Test-facing API, beyond CostingFixtures:
 * - The store switch `tenants.batches_at_receiving`; while off, receiving is as before and records no lots.
 * - Refusals are `ReceivingRefused` with `$reason`: `batches_missing` (a line without batch rows),
 *   `batch_split_mismatch` (rows do not sum to billed plus bonus packs, or to a corrected lot's
 *   units), `batch_incomplete` (a printed row without number, expiry or MRP; a quick-receive batch
 *   number without expiry or the reverse), `mrp_missing` (a quick-receive line without MRP),
 *   `batch_mrp_differs` (an existing batch with another MRP and no `updateBatchMrp`) and
 *   `warnings_unchecked` with `$details` the warning codes: `expiry_past`, `expiry_soon` (within 6
 *   months), `expiry_far` (more than 5 years away), `mrp_differs_from_last_batch`, `mrp_below_rate`.
 *   A malformed expiry month is an InvalidArgumentException.
 * - `App\Modules\Stock\ReceiptLots`: `suggestedMrp(int $productId, User $by): int`,
 *   `correct(int $lotId, list<ReceivedBatchData> $rows, User $by): int` (rows in packs of the lot's
 *   pack) and `correctBatchMrp(int $batchId, int $mrpPaisa, User $by): int`, each returning the
 *   `lot_corrections.id` (suggestedMrp excepted).
 */
class ReceivingBatchesTest extends TestCase
{
    use CostingFixtures;
    use SalesFixtures;

    private array $acme;

    private int $manager;

    private int $supplier;

    /** A box of 20 tablets, reference MRP Rs 300.00 a box, last trade price Rs 85.00. */
    private array $tablet;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $this->tablet['product_id'], 8500, 20);
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Posts an invoice of one line of the tablet with the rows; returns the documents.id. */
    private function receive(array $rows, int $billed = 5, int $bonus = 0, string $number = 'INV-1001', bool $checked = false, int $rate = 9000): int
    {
        return $this->postPurchase($this->acme, $this->manager, $this->invoice(
            $this->supplier,
            [$this->invoiceLine($this->tablet, $billed, $rate, $bonus, batches: $rows)],
            $number,
            warningsChecked: $checked,
        ));
    }

    /** Calls $post and returns the ReceivingRefused; fails if it posts. */
    private function refused(callable $post): ReceivingRefused
    {
        try {
            $post();
        } catch (ReceivingRefused $e) {
            return $e;
        }
        $this->fail('Posted, but should have been refused.');
    }

    /** @return list<object> live receipt lots, oldest first */
    private function liveLots(): array
    {
        return $this->fixture()->select(
            'select l.*, b.number, b.expiry::text as expiry from receipt_lots l left join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             where l.replaced_by_correction_id is null order by l.received_at, l.id'
        );
    }

    private function asManager(callable $callback): mixed
    {
        return $this->asUser($this->acme, $this->manager, fn (User $user) => $callback(app(ReceiptLots::class), $user));
    }

    public function test_STK_2_invoice_line_needs_batch_or_not_printed(): void
    {
        $this->assertSame('batches_missing', $this->refused(fn () => $this->receive([]))->reason);
        $this->assertSame('batch_incomplete', $this->refused(fn () => $this->receive([new ReceivedBatchData(packs: 5, number: 'A1', mrpPaisa: 30000)]))->reason, 'no expiry');
        $this->assertSame('batch_incomplete', $this->refused(fn () => $this->receive([new ReceivedBatchData(packs: 5, expiryMonth: '2028-06', mrpPaisa: 30000)]))->reason, 'no number');
        $this->assertSame('batch_incomplete', $this->refused(fn () => $this->receive([new ReceivedBatchData(packs: 5, number: 'A1', expiryMonth: '2028-06')]))->reason, 'no MRP');
        $this->assertSame(0, (int) $this->fixture()->selectOne('select count(*) as n from documents')->n, 'a refusal writes nothing');

        $this->receive([new ReceivedBatchData(packs: 5, notPrinted: true)]);

        $lots = $this->liveLots();
        $this->assertCount(1, $lots);
        $this->assertTrue($lots[0]->not_printed);
        $this->assertNull($lots[0]->batch_id);
        $this->assertNull($lots[0]->printed_mrp_paisa);
        $this->assertSame([100, 20, $this->supplier], [(int) $lots[0]->units_base_units, (int) $lots[0]->margin_pack_units, (int) $lots[0]->supplier_id]);
    }

    public function test_STK_2_invoice_line_splits_units_over_batches(): void
    {
        $this->assertSame('batch_split_mismatch', $this->refused(fn () => $this->receive(
            [$this->batchRow(4, 'A1', '2028-06', 30000), $this->batchRow(1, 'B1', '2028-09', 30000)],
            bonus: 1,
        ))->reason);

        $document = $this->receive([$this->batchRow(4, 'A1', '2028-06', 30000), $this->batchRow(2, 'B1', '2028-09', 30000)], bonus: 1);

        $lots = $this->liveLots();
        $this->assertSame([['A1', 80, 30000], ['B1', 40, 30000]], array_map(fn ($l) => [$l->number, (int) $l->units_base_units, (int) $l->printed_mrp_paisa], $lots));
        $this->assertSame([$document, $document], array_map(fn ($l) => (int) $l->document_id, $lots));
        $movements = $this->fixture()->select('select batch_id, quantity_base_units from stock_movements where document_id = ? order by quantity_base_units desc', [$document]);
        $this->assertSame([[(int) $lots[0]->batch_id, 80], [(int) $lots[1]->batch_id, 40]], array_map(fn ($m) => [(int) $m->batch_id, (int) $m->quantity_base_units], $movements));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 61000, message: 'costing is unchanged by the split');
    }

    public function test_STK_2_expiry_month_and_year_stored_as_end_of_month(): void
    {
        $this->receive([$this->batchRow(2, 'F27', '2027-08', 30000), $this->batchRow(3, 'F28', '2028-02', 30000)]);

        $this->assertSame(['2027-08-31', '2028-02-29'], array_map(fn ($l) => $l->expiry, $this->liveLots()));

        $this->expectException(InvalidArgumentException::class);
        $this->receive([$this->batchRow(5, 'X', '2027-13', 30000)], number: 'INV-1002');
    }

    public function test_STK_2_same_batch_reused_and_different_mrp_refused_unless_updated(): void
    {
        $this->receive([$this->batchRow(5, 'A1', '2028-06', 30000)]);
        $this->receive([$this->batchRow(5, 'A1', '2028-06', 30000)], number: 'INV-1002');

        $this->assertSame(1, (int) $this->fixture()->selectOne('select count(*) as n from batches')->n, 'the batch row is reused');
        $this->assertCount(2, $this->liveLots());

        $this->assertSame('batch_mrp_differs', $this->refused(fn () => $this->receive([$this->batchRow(5, 'A1', '2028-06', 31000)], number: 'INV-1003', checked: true))->reason);

        $this->receive([$this->batchRow(5, 'A1', '2028-06', 31000, updateBatchMrp: true)], number: 'INV-1003', checked: true);

        $this->assertSame(31000, (int) $this->fixture()->selectOne('select printed_mrp_paisa from batches')->printed_mrp_paisa);
        $correction = $this->fixture()->selectOne('select * from lot_corrections');
        $this->assertSame(['batch_mrp', 30000, 31000, $this->manager], [$correction->kind, (int) $correction->old_mrp_paisa, (int) $correction->new_mrp_paisa, (int) $correction->user_id]);
    }

    public function test_STK_2_receiving_warnings_need_checked_tick(): void
    {
        $cases = [
            'expiry_past' => [$this->batchRow(5, 'P1', '2026-11', 30000)],
            'expiry_soon' => [$this->batchRow(5, 'S1', '2027-05', 30000)],
            'expiry_far' => [$this->batchRow(5, 'F1', '2032-01', 30000)],
            'mrp_below_rate' => [$this->batchRow(5, 'R1', '2028-06', 8000)],
        ];
        $n = 0;
        foreach ($cases as $code => $rows) {
            $number = 'W-'.++$n;
            $refusal = $this->refused(fn () => $this->receive($rows, number: $number));
            $this->assertSame('warnings_unchecked', $refusal->reason, $code);
            $this->assertContains($code, $refusal->details, $code);
            $this->receive($rows, number: $number, checked: true);
        }

        // Not a warning: six months and more, five years and less.
        $this->receive([$this->batchRow(5, 'P1', '2026-11', 30000)], number: 'C-1', checked: true);
        $this->assertSame([], $this->refusalCodes(fn () => $this->receive([$this->batchRow(5, 'P1', '2027-07', 30000)], number: 'C-2')));

        // Differs from the product's last batch received (C-2's, Rs 300.00).
        $refusal = $this->refused(fn () => $this->receive([$this->batchRow(5, 'D1', '2028-06', 31000)], number: 'D-1'));
        $this->assertSame(['mrp_differs_from_last_batch'], $refusal->details);
    }

    /** @return list<string> the warning codes $post was refused with; [] when it posted */
    private function refusalCodes(callable $post): array
    {
        try {
            $post();
        } catch (ReceivingRefused $e) {
            return $e->details;
        }

        return [];
    }

    public function test_STK_2_mrp_prefill_from_last_batch_else_reference(): void
    {
        $this->assertSame(30000, $this->asManager(fn (ReceiptLots $lots, User $u) => $lots->suggestedMrp($this->tablet['product_id'], $u)), 'the reference MRP');

        $this->receive([$this->batchRow(5, 'A1', '2028-06', 31000)], checked: true);
        $this->assertSame(31000, $this->asManager(fn (ReceiptLots $lots, User $u) => $lots->suggestedMrp($this->tablet['product_id'], $u)), 'the last batch');

        $this->receive([new ReceivedBatchData(packs: 5, notPrinted: true)], number: 'INV-1002');
        $this->assertSame(31000, $this->asManager(fn (ReceiptLots $lots, User $u) => $lots->suggestedMrp($this->tablet['product_id'], $u)), 'a not printed lot is skipped');
    }

    public function test_STK_2_quick_receive_needs_mrp_and_batch_is_optional(): void
    {
        $line = fn (?int $mrp, ?string $number = null, ?string $expiry = null) => new QuickReceiveLineData(
            productId: $this->tablet['product_id'], packId: $this->tablet['pack_id'], packs: 5, mrpPaisa: $mrp, batchNumber: $number, expiryMonth: $expiry,
        );
        $post = fn (QuickReceiveLineData $l) => $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$l]));

        $this->assertSame('mrp_missing', $this->refused(fn () => $post($line(null)))->reason);
        $this->assertSame('batch_incomplete', $this->refused(fn () => $post($line(30000, 'Q1')))->reason);
        $this->assertSame('batch_incomplete', $this->refused(fn () => $post($line(30000, null, '2028-06')))->reason);

        $post($line(30000));
        $post($line(30000, 'Q1', '2028-06'));

        $lots = $this->liveLots();
        $this->assertSame([[null, false, 30000, 100], ['Q1', false, 30000, 100]], array_map(fn ($l) => [$l->number, $l->not_printed, (int) $l->printed_mrp_paisa, (int) $l->units_base_units], $lots));
    }

    public function test_STK_2_settling_invoice_replaces_quick_receive_lot(): void
    {
        $quick = $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->tablet, 5)]));
        $quickLot = $this->liveLots()[0];
        $quickLine = (int) $this->quickReceiveLinesOf($quick)[0]->id;

        $invoice = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine($this->tablet, 6, 9000, quickReceiveLineId: $quickLine, batches: [
                $this->batchRow(3, 'X1', '2028-06', 30000),
                $this->batchRow(3, 'Y1', '2028-09', 30000),
            ]),
        ]));

        $replaced = $this->fixture()->selectOne('select * from receipt_lots where id = ?', [$quickLot->id]);
        $this->assertNotNull($replaced->replaced_by_correction_id);
        $correction = $this->fixture()->selectOne('select * from lot_corrections where id = ?', [$replaced->replaced_by_correction_id]);
        $this->assertSame(['quick_receive_settled', $invoice], [$correction->kind, (int) $correction->document_id]);

        $lots = array_map(fn ($l) => [$l->number, (int) $l->units_base_units, $l->received_at === $quickLot->received_at, (int) $l->document_id], $this->liveLots());
        usort($lots, fn ($a, $b) => [$a[3], $a[0]] <=> [$b[3], $b[0]]);
        $this->assertSame([['X1', 60, true, $quick], ['Y1', 40, true, $quick], ['Y1', 20, false, $invoice]], $lots, 'the quick-received units take the first rows; the extra units are a new lot');
    }

    public function test_STK_2_lot_correction_replaces_lot_and_keeps_invoice(): void
    {
        $document = $this->receive([new ReceivedBatchData(packs: 5, notPrinted: true)]);
        $lot = $this->liveLots()[0];
        $before = [
            $this->fixture()->select('select * from supplier_invoice_lines'),
            $this->fixture()->select('select * from stock_movements order by id'),
            (int) $this->fixture()->selectOne('select count(*) as n from documents')->n,
        ];

        $this->assertSame('batch_split_mismatch', $this->refused(fn () => $this->asManager(
            fn (ReceiptLots $lots, User $u) => $lots->correct((int) $lot->id, [$this->batchRow(2, 'Z1', '2028-06', 30000)], $u),
        ))->reason);

        $correction = $this->asManager(fn (ReceiptLots $lots, User $u) => $lots->correct(
            (int) $lot->id,
            [$this->batchRow(2, 'Z1', '2028-06', 30000), new ReceivedBatchData(packs: 3, notPrinted: true)],
            $u,
        ));

        $this->assertSame($correction, (int) $this->fixture()->selectOne('select replaced_by_correction_id from receipt_lots where id = ?', [$lot->id])->replaced_by_correction_id);
        $this->assertSame(['lot', $this->manager], [($c = $this->fixture()->selectOne('select * from lot_corrections where id = ?', [$correction]))->kind, (int) $c->user_id]);
        $lots = $this->liveLots();
        $this->assertSame([['Z1', 40], [null, 60]], array_map(fn ($l) => [$l->number, (int) $l->units_base_units], $lots));
        foreach ($lots as $new) {
            $this->assertSame([$lot->received_at, $document, (int) $lot->margin_pack_units], [$new->received_at, (int) $new->document_id, (int) $new->margin_pack_units]);
        }
        $this->assertEquals($before, [
            $this->fixture()->select('select * from supplier_invoice_lines'),
            $this->fixture()->select('select * from stock_movements order by id'),
            (int) $this->fixture()->selectOne('select count(*) as n from documents')->n,
        ], 'the posted invoice, its movements and the documents are unchanged (TXN-3)');
    }

    public function test_STK_2_lot_correction_merges_into_existing_batch(): void
    {
        $this->receive([$this->batchRow(5, 'M1', '2028-06', 30000)]);
        $this->receive([new ReceivedBatchData(packs: 5, notPrinted: true)], number: 'INV-1002');
        $existing = (int) $this->fixture()->selectOne('select id from batches')->id;
        $notPrinted = collect($this->liveLots())->firstWhere('not_printed', true);

        $this->asManager(fn (ReceiptLots $lots, User $u) => $lots->correct((int) $notPrinted->id, [$this->batchRow(5, 'M1', '2028-06', 30000)], $u));

        $this->assertSame(1, (int) $this->fixture()->selectOne('select count(*) as n from batches')->n);
        $this->assertSame([$existing, $existing], array_map(fn ($l) => (int) $l->batch_id, $this->liveLots()));
    }

    public function test_STK_2_receiving_never_changes_reference_mrp(): void
    {
        $this->receive([$this->batchRow(5, 'A1', '2028-06', 35000)]);
        $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->tablet, 1, 36000)], warningsChecked: true));

        $this->assertSame(30000, $this->largestPackMrp($this->tablet));
    }

    public function test_STK_2_batches_at_receiving_off_records_no_lots(): void
    {
        $this->fixture()->update('update tenants set batches_at_receiving = false where id = ?', [$this->acme['tenant_id']]);

        $this->receive([$this->batchRow(5, 'A1', '2028-06', 30000)]);
        $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [
            new QuickReceiveLineData(productId: $this->tablet['product_id'], packId: $this->tablet['pack_id'], packs: 2),
        ]));

        $this->assertSame([0, 0], [
            (int) $this->fixture()->selectOne('select count(*) as n from receipt_lots')->n,
            (int) $this->fixture()->selectOne('select count(*) as n from batches')->n,
        ]);
        $this->assertCostState($this->acme, $this->tablet['product_id'], 180, 61000 + 18000, message: 'received as before slice 13a (quick-receive at the new trade price)');
    }
}

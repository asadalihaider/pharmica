<?php

namespace Tests\Feature\Stock;

use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Data\SupplierReturnLineData;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Stock\StockMarks;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\TestCase;

/**
 * Known facts in the shelf estimate (slice 13b; STK-2, SAF-2; Q-174, Q-176, Q-180; core-tables.md
 * section 19d "Known facts in the shelf estimate").
 *
 * Service surface chosen for these tests: `App\Modules\Stock\StockMarks`, used inside the
 * back-office tenant transaction by an owner or manager: `batchGone(productId, batchId, User)`,
 * `oldStockGone(productId, User)` and `batchSeen(productId, number, expiryMonth, mrpPaisa, units,
 * User, updateBatchMrp = false)`. A batch seen with another MRP than its batch row is refused with
 * `ReceivingRefused` `batch_mrp_differs`, as at receiving.
 *
 * Brufen: a box of 10, reference MRP Rs 10.00 a box.
 */
class StockMarksTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;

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
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pull(): TestResponse
    {
        $this->flushHeaders();
        $this->withHeaders(['X-Shell-Version' => '0.13.0', 'X-Shell-Capabilities' => 'shelf-mrp']);

        return $this->state($this->device)->assertOk();
    }

    private function marks(Closure $call): mixed
    {
        return $this->asUser($this->acme, $this->manager, fn (User $user) => $call(app(StockMarks::class), $user));
    }

    private function receiveBatch(array $product, int $boxes, string $number, int $mrp): void
    {
        static $n = 0;
        $this->postPurchase($this->acme, $this->manager, $this->invoice(
            $this->supplier,
            [$this->invoiceLine($product, $boxes, 800, batches: [$this->batchRow($boxes, $number, '2028-06', $mrp)])],
            'INV-'.++$n,
            warningsChecked: true,
        ));
    }

    private function batchId(string $number): int
    {
        return (int) $this->fixture()->selectOne('select id from batches where number = ?', [$number])->id;
    }

    private function setOnHand(int $units): void
    {
        $this->fixture()->update("update stock_balances set quantity_base_units = ? where product_id = ? and stock_state = 'saleable'", [$units, $this->brufen['product_id']]);
    }

    /** @return array{0: ?int, 1: bool} */
    private function shelf(TestResponse $response, array $product): array
    {
        $item = collect($response->json('changes.shelf_mrps'))->firstWhere('product_id', $product['product_id']);
        $this->assertNotNull($item, 'a shelf_mrps item for the product');

        return [$item['lowest_mrp_paisa'], $item['reference_counts']];
    }

    /** @return array<string, bool> */
    private function gone(TestResponse $response): array
    {
        return collect($response->json('changes.batches'))->mapWithKeys(fn ($b) => [$b['number'] => $b['presumed_gone']])->sortKeys()->all();
    }

    public function test_STK_2_batch_return_counts_against_that_batch(): void
    {
        // Lot A: 300 units at Rs 11.00; lot B, newer: 50 units at Rs 12.00. 10 sold: on hand 340.
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->receiveBatch($this->brufen, 30, 'A', 1100);
        $this->receiveBatch($this->brufen, 5, 'B', 1200);
        $this->setOnHand(340);

        // All of B goes back to the distributor, by name. On hand 290 would otherwise reach B first.
        $document = $this->asUser($this->acme, $this->manager, fn (User $u) => app(SupplierReturns::class)->send(new SupplierReturnData($this->supplier, [
            new SupplierReturnLineData(productId: $this->brufen['product_id'], reason: 'recalled', packId: $this->brufen['pack_id'], packs: 5, batchId: $this->batchId('B')),
        ]), $u));
        $response = $this->pull();
        $this->assertSame(['A' => false, 'B' => true], $this->gone($response), 'B has nothing left on the shelf');
        $this->assertSame([1100, false], $this->shelf($response, $this->brufen));

        // Cancelled: B's units are back.
        $line = $this->fixture()->selectOne('select l.id from supplier_return_lines l join supplier_returns r on r.id = l.supplier_return_id where r.document_id = ?', [$document]);
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(SupplierReturns::class)->cancel((int) $line->id, 50, $u));
        $this->assertSame(['A' => false, 'B' => false], $this->gone($this->pull()));
    }

    public function test_STK_2_batch_marked_gone_until_received_again(): void
    {
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->receiveBatch($this->brufen, 30, 'A', 1100);
        $this->receiveBatch($this->brufen, 5, 'B', 1200);
        // 60 on hand: B takes 50, A is reached with 10, the old stock is not.
        $this->setOnHand(60);
        $this->assertSame([1100, false], $this->shelf($this->pull(), $this->brufen));

        // A marked gone keeps its place in the allocation; only its own flag changes.
        Carbon::setTestNow('2026-12-15 11:00:00');
        $this->marks(fn (StockMarks $m, User $u) => $m->batchGone($this->brufen['product_id'], $this->batchId('A'), $u));
        $response = $this->pull();
        $this->assertSame(['A' => true, 'B' => false], $this->gone($response), 'a shelf check overrides the estimate');
        $this->assertSame([1200, false], $this->shelf($response, $this->brufen));

        // A new delivery of A is on the shelf again.
        Carbon::setTestNow('2026-12-15 12:00:00');
        $this->receiveBatch($this->brufen, 2, 'A', 1100);
        $response = $this->pull();
        $this->assertSame(['A' => false, 'B' => false], $this->gone($response));
        $this->assertSame([1100, false], $this->shelf($response, $this->brufen));
    }

    public function test_STK_2_old_stock_marked_gone_drops_reference(): void
    {
        // 50 units from before lots began, then a lot at Rs 12.00: the reference counts.
        $this->counted($this->acme, $this->brufen['product_id'], 50, 40_000);
        $this->receiveBatch($this->brufen, 10, 'N', 1200);
        $this->assertSame([1200, true], $this->shelf($this->pull(), $this->brufen));

        $this->marks(fn (StockMarks $m, User $u) => $m->oldStockGone($this->brufen['product_id'], $u));
        $this->assertSame([1200, false], $this->shelf($this->pull(), $this->brufen));

        // Also for an uncounted product, which otherwise always keeps the reference (Q-176 point 5).
        $panadol = $this->makeProduct('Panadol 500mg', 10, 1000);
        $this->activate($this->acme, $panadol['product_id'], 800, 10);
        $this->receiveBatch($panadol, 5, 'P', 1200);
        $this->assertSame([1200, true], $this->shelf($this->pull(), $panadol));
        $this->marks(fn (StockMarks $m, User $u) => $m->oldStockGone($panadol['product_id'], $u));
        $this->assertSame([1200, false], $this->shelf($this->pull(), $panadol));
    }

    public function test_STK_2_batch_seen_live_until_sold_through(): void
    {
        // A box of 20 at Rs 20.00; 200 units on the shelf from before lots began.
        $panadol = $this->makeProduct('Panadol 500mg', 20, 2000);
        $this->activate($this->acme, $panadol['product_id'], 1500, 20);
        $this->counted($this->acme, $panadol['product_id'], 200, 15_000);

        // Seen on the shelf: 30 units of S printed Rs 18.00. Margin: one box (20) beats 10 % (3).
        $this->marks(fn (StockMarks $m, User $u) => $m->batchSeen($panadol['product_id'], 'S', '2027-09', 1800, 30, $u));
        $response = $this->pull();
        $this->assertSame(['S' => false], $this->gone($response));
        $this->assertSame([1800, true], $this->shelf($response, $panadol), 'the seen MRP lowers the price; the old stock keeps the reference');
        $this->assertSame(200, $this->balance($this->acme, $panadol['product_id']), 'a sighting adds nothing to stock');

        // 45 sold since the sighting: not past 30 + 20.
        $this->sell($this->device, 1, $panadol, 45);
        $this->assertSame(['S' => false], $this->gone($this->pull()));

        // 51 sold: past it.
        $this->sell($this->device, 2, $panadol, 6);
        $response = $this->pull();
        $this->assertSame(['S' => true], $this->gone($response));
        $this->assertSame([null, true], $this->shelf($response, $panadol));

        // A batch already recorded with another MRP is refused unless updated, as at receiving.
        $this->receiveBatch($this->brufen, 2, 'R', 1100);
        try {
            $this->marks(fn (StockMarks $m, User $u) => $m->batchSeen($this->brufen['product_id'], 'R', '2028-06', 1150, 10, $u));
            $this->fail('expected a refusal');
        } catch (ReceivingRefused $e) {
            $this->assertSame('batch_mrp_differs', $e->reason);
        }
    }

    public function test_STK_2_batch_seen_gone_when_stock_reaches_zero(): void
    {
        $this->counted($this->acme, $this->brufen['product_id'], 40, 3_200);
        $this->marks(fn (StockMarks $m, User $u) => $m->batchSeen($this->brufen['product_id'], 'Z', '2027-09', 900, 30, $u));
        $this->assertSame([900, true], $this->shelf($this->pull(), $this->brufen));

        $this->fixture()->update("update stock_balances set quantity_base_units = 0 where product_id = ? and stock_state = 'saleable'", [$this->brufen['product_id']]);
        $response = $this->pull();
        $this->assertSame(['Z' => true], $this->gone($response));
        $this->assertSame([null, false], $this->shelf($response, $this->brufen));
    }
}

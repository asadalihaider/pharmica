<?php

namespace Tests\Feature\Stock;

use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Data\SupplierReturnLineData;
use App\Modules\Stock\StockOverview;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\TestCase;

/**
 * The web Stock screen's figures (slice 13b; STK-2, STK-4, SAF-2; Q-174 to Q-176).
 *
 * Service surface chosen for these tests: `App\Modules\Stock\StockOverview`, used inside the
 * back-office tenant transaction by an owner or manager:
 * - `rows(User)`: one row per product activated in the user's branch, by name: `product_id`,
 *   `name`, `on_hand`, `in_packs` and `loose_units` (of the largest pack), `quarantine`,
 *   `with_supplier`, `nearest_expiry` (Y-m-d among batches not presumed gone, or null) and
 *   `status` (`uncounted`, `negative`, `out`, `expiring` within 90 days, or null);
 * - `expiryKnownFrom(User)`: the date of the branch's first receipt lot (Y-m-d), or null;
 * - `pricedBelowNewest(User)`: products whose counter price for the largest pack is below their
 *   newest live lot's MRP, by name: `product_id`, `name`, `price_paisa`, `newest_mrp_paisa`,
 *   `reason` (`uncounted`, `old_stock`, `not_printed` or `older_batch`);
 * - `batchSearch(query, User)`: `records_begin` (Y-m-d or null); `lots` matching the batch number
 *   (`product_name`, `number`, `expiry`, `mrp_paisa`, `supplier_name`, `received_on`, `units`);
 *   `returns` of those batches to distributors (`supplier_name`, `returned_on`, `units`, `reason`,
 *   cancelled units left out); and, when no batch matches, `purchases` of products whose name
 *   matches (`product_name`, `supplier_name`, `date`, `units`), newest first.
 */
class StockOverviewTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;

    private array $acme;

    private int $manager;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->makeDevice($this->acme);
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function overview(Closure $call): mixed
    {
        return $this->asUser($this->acme, $this->manager, fn (User $user) => $call(app(StockOverview::class), $user));
    }

    /** A box of 10 at Rs 10.00, activated at Rs 8.00 a box. */
    private function product(string $name): array
    {
        $product = $this->makeProduct($name, 10, 1000);
        $this->activate($this->acme, $product['product_id'], 800, 10);

        return $product;
    }

    private function receive(array $product, int $boxes, ?string $number = null, string $expiry = '2028-06', int $mrp = 1200, int $supplier = 0): void
    {
        static $n = 0;
        $batches = $number === null ? null : [$this->batchRow($boxes, $number, $expiry, $mrp)];
        $this->postPurchase($this->acme, $this->manager, $this->invoice(
            $supplier ?: $this->supplier,
            [$this->invoiceLine($product, $boxes, 800, batches: $batches)],
            'INV-'.++$n,
            Carbon::now()->toDateString(),
            warningsChecked: true,
        ));
    }

    private function setOnHand(array $product, int $units): void
    {
        $this->fixture()->update("update stock_balances set quantity_base_units = ? where product_id = ? and stock_state = 'saleable'", [$units, $product['product_id']]);
    }

    /** Today in the store's time zone, by the database clock that stamps receipts and returns. */
    private function today(): string
    {
        return $this->fixture()->selectOne("select (now() at time zone 'Asia/Karachi')::date::text as d")->d;
    }

    private function row(array $rows, array $product): object
    {
        $row = collect($rows)->firstWhere('product_id', $product['product_id']);
        $this->assertNotNull($row, 'a row for the product');

        return $row;
    }

    public function test_STK_2_stock_screen_rows_status_and_expiry_known_from(): void
    {
        $this->assertNull($this->overview(fn (StockOverview $o, User $u) => $o->expiryKnownFrom($u)), 'no lots yet');

        $out = $this->product('Amoxil 500mg');
        $this->counted($this->acme, $out['product_id'], 0, 0);
        $negative = $this->product('Brufen 400mg');
        $this->counted($this->acme, $negative['product_id'], 20, 1_600);
        $this->setOnHand($negative, -5);
        $uncounted = $this->product('Calpol 120mg');

        Carbon::setTestNow('2026-12-10 09:00:00');
        $expiring = $this->product('Disprin 300mg');
        $this->counted($this->acme, $expiring['product_id'], 0, 0);
        $this->receive($expiring, 3, 'D1', '2027-02');

        // Y (expiring soon) is older and, at 35 on hand, presumed gone; X is reached.
        Carbon::setTestNow('2026-12-15 10:00:00');
        $mixed = $this->product('Entamizole 400mg');
        $this->counted($this->acme, $mixed['product_id'], 0, 0);
        $this->receive($mixed, 1, 'Y', '2027-01');
        Carbon::setTestNow('2026-12-15 10:05:00');
        $this->receive($mixed, 5, 'X', '2028-06');
        $this->setOnHand($mixed, 35);

        $rows = $this->overview(fn (StockOverview $o, User $u) => $o->rows($u));

        $this->assertSame(['Amoxil 500mg', 'Brufen 400mg', 'Calpol 120mg', 'Disprin 300mg', 'Entamizole 400mg'], array_column($rows, 'name'));
        $this->assertSame([0, 'out', null], [(int) $this->row($rows, $out)->on_hand, $this->row($rows, $out)->status, $this->row($rows, $out)->nearest_expiry]);
        $this->assertSame([-5, 'negative'], [(int) $this->row($rows, $negative)->on_hand, $this->row($rows, $negative)->status]);
        $this->assertSame('uncounted', $this->row($rows, $uncounted)->status);
        $this->assertSame([30, 'expiring', '2027-02-28'], [(int) $this->row($rows, $expiring)->on_hand, $this->row($rows, $expiring)->status, $this->row($rows, $expiring)->nearest_expiry]);
        $mixedRow = $this->row($rows, $mixed);
        $this->assertSame([35, 3, 5, '2028-06-30', null], [(int) $mixedRow->on_hand, (int) $mixedRow->in_packs, (int) $mixedRow->loose_units, $mixedRow->nearest_expiry, $mixedRow->status], 'the presumed-gone batch Y is left out of nearest expiry');

        $this->assertSame($this->today(), $this->overview(fn (StockOverview $o, User $u) => $o->expiryKnownFrom($u)), 'the first lot\'s date');
    }

    public function test_STK_4_with_supplier_and_quarantine_shown_per_product(): void
    {
        $product = $this->product('Brufen 400mg');
        $this->counted($this->acme, $product['product_id'], 100, 8_000);
        $this->fixture()->insert(
            "insert into stock_balances (tenant_id, legal_entity_id, branch_id, product_id, stock_state, quantity_base_units) values (?, ?, ?, ?, 'quarantine', 4)",
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $product['product_id']],
        );
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(SupplierReturns::class)->send(new SupplierReturnData($this->supplier, [
            new SupplierReturnLineData(productId: $product['product_id'], reason: 'expired', packId: $product['pack_id'], packs: 2),
        ]), $u));

        $row = $this->row($this->overview(fn (StockOverview $o, User $u) => $o->rows($u)), $product);

        $this->assertSame([80, 4, 20], [(int) $row->on_hand, (int) $row->quarantine, (int) $row->with_supplier]);
    }

    public function test_STK_2_priced_below_newest_batch_lists_reason(): void
    {
        $old = $this->product('Augmentin 625mg');
        $this->counted($this->acme, $old['product_id'], 50, 40_000);
        $this->receive($old, 10, 'N', mrp: 1200);

        $uncounted = $this->product('Brufen 400mg');
        $this->receive($uncounted, 5, 'U', mrp: 1200);

        $notPrinted = $this->product('Calpol 120mg');
        $this->counted($this->acme, $notPrinted['product_id'], 0, 0);
        $this->receive($notPrinted, 2);
        Carbon::setTestNow('2026-12-15 10:01:00');
        $this->receive($notPrinted, 2, 'C', mrp: 1200);
        // 25 on hand: C and the not-printed lot are reached; the old stock (before lots) is not.
        $this->setOnHand($notPrinted, 25);

        $older = $this->product('Disprin 300mg');
        $this->counted($this->acme, $older['product_id'], 0, 0);
        $this->receive($older, 3, 'A', mrp: 1100);
        Carbon::setTestNow('2026-12-15 10:02:00');
        $this->receive($older, 3, 'B', mrp: 1200);
        $this->setOnHand($older, 45);

        $fine = $this->product('Entamizole 400mg');
        $this->counted($this->acme, $fine['product_id'], 0, 0);
        $this->receive($fine, 3, 'F', mrp: 1200);
        $this->setOnHand($fine, 15);

        $list = $this->overview(fn (StockOverview $o, User $u) => $o->pricedBelowNewest($u));

        $this->assertSame([
            ['Augmentin 625mg', 1000, 1200, 'old_stock'],
            ['Brufen 400mg', 1000, 1200, 'uncounted'],
            ['Calpol 120mg', 1000, 1200, 'not_printed'],
            ['Disprin 300mg', 1100, 1200, 'older_batch'],
        ], array_map(fn ($r) => [$r->name, (int) $r->price_paisa, (int) $r->newest_mrp_paisa, $r->reason], $list));
    }

    public function test_STK_2_batch_search_shows_supply_and_returns_else_purchases(): void
    {
        $product = $this->product('Brufen 400mg');
        $this->counted($this->acme, $product['product_id'], 0, 0);
        $other = $this->makeSupplier($this->acme, 'Getz Pharma');

        // Before batch records began: the switch was off.
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->fixture()->update('update tenants set batches_at_receiving = false where id = ?', [$this->acme['tenant_id']]);
        $this->receive($product, 4);
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);

        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->receive($product, 5, 'K9', '2028-03', 1150);
        Carbon::setTestNow('2026-12-12 09:00:00');
        $this->receive($product, 2, 'K9', '2028-03', 1150, $other);
        Carbon::setTestNow('2026-12-15 10:00:00');
        $batchId = (int) $this->fixture()->selectOne("select id from batches where number = 'K9'")->id;
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(SupplierReturns::class)->send(new SupplierReturnData($this->supplier, [
            new SupplierReturnLineData(productId: $product['product_id'], reason: 'recalled', packId: $product['pack_id'], packs: 1, batchId: $batchId),
        ]), $u));

        $found = $this->overview(fn (StockOverview $o, User $u) => $o->batchSearch('k9', $u));

        $today = $this->today();
        $this->assertSame($today, $found->records_begin, 'receipt lots and returns take the database clock');
        $this->assertSame([
            ['Brufen 400mg', 'K9', '2028-03-31', 1150, 'Getz Pharma', $today, 20],
            ['Brufen 400mg', 'K9', '2028-03-31', 1150, 'Muller & Phipps', $today, 50],
        ], array_map(fn ($l) => [$l->product_name, $l->number, $l->expiry, (int) $l->mrp_paisa, $l->supplier_name, $l->received_on, (int) $l->units], $found->lots), 'newest receipt first');
        $this->assertSame([['Muller & Phipps', $today, 10, 'recalled']], array_map(fn ($r) => [$r->supplier_name, $r->returned_on, (int) $r->units, $r->reason], $found->returns));
        $this->assertSame([], $found->purchases);

        // No such batch: the product's purchases by supplier and date, the ones before batches included.
        $fallback = $this->overview(fn (StockOverview $o, User $u) => $o->batchSearch('brufen', $u));
        $this->assertSame([], $fallback->lots);
        $this->assertSame([
            ['Brufen 400mg', 'Getz Pharma', '2026-12-12', 20],
            ['Brufen 400mg', 'Muller & Phipps', '2026-12-10', 50],
            ['Brufen 400mg', 'Muller & Phipps', '2026-12-01', 40],
        ], array_map(fn ($p) => [$p->product_name, $p->supplier_name, $p->date, (int) $p->units], $fallback->purchases));
    }
}

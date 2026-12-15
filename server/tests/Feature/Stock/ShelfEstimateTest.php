<?php

namespace Tests\Feature\Stock;

use App\Modules\Stock\ReceiptLots;
use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\TestCase;

/**
 * The shelf estimate and what counters get from it (slice 13a; STK-2, SAF-2, SYN-5; Q-174 to
 * Q-176; core-tables.md section 19c; sync-api.yaml ShelfMrpItem and the X-Shell-* headers).
 *
 * A box of 10 tablets, reference MRP Rs 10.00 a box. Stock on hand is set directly on the saleable
 * balance (as a sale would leave it); the estimate is worked out when /sync/state is pulled.
 */
class ShelfEstimateTest extends TestCase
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

    /** A /sync/state pull by a counter that has the price fix (Q-176). */
    private function pull(array $device, ?string $cursor = null, bool $fixed = true): TestResponse
    {
        $this->flushHeaders();
        if ($fixed) {
            $this->withHeaders(['X-Shell-Version' => '0.13.0', 'X-Shell-Capabilities' => 'shelf-mrp']);
        } else {
            $this->withHeaders(['X-Shell-Version' => '0.12.0']);
        }

        return $this->state($device, $cursor)->assertOk();
    }

    /** Receives one batch of the product as its own invoice. */
    private function receiveBatch(array $product, int $boxes, string $number, int $mrp, string $expiry = '2028-06'): void
    {
        static $n = 0;
        $this->postPurchase($this->acme, $this->manager, $this->invoice(
            $this->supplier,
            [$this->invoiceLine($product, $boxes, 800, batches: [$this->batchRow($boxes, $number, $expiry, $mrp)])],
            'INV-'.++$n,
            warningsChecked: true,
        ));
    }

    private function setOnHand(array $product, int $units): void
    {
        $this->fixture()->update(
            "update stock_balances set quantity_base_units = ? where product_id = ? and stock_state = 'saleable'",
            [$units, $product['product_id']],
        );
    }

    /** @return array{0: ?int, 1: bool} lowest_mrp_paisa and reference_counts of the product's shelf_mrps item */
    private function shelf(TestResponse $response, array $product): array
    {
        $item = collect($response->json('changes.shelf_mrps'))->firstWhere('product_id', $product['product_id']);
        $this->assertNotNull($item, 'a shelf_mrps item for the product');

        return [$item['lowest_mrp_paisa'], $item['reference_counts']];
    }

    /** @return array<string, bool> presumed_gone by batch number */
    private function gone(TestResponse $response): array
    {
        return collect($response->json('changes.batches'))->mapWithKeys(fn ($b) => [$b['number'] => $b['presumed_gone']])->sortKeys()->all();
    }

    public function test_STK_2_on_hand_allocated_to_newest_lots_with_margin(): void
    {
        // Lot A: 30 boxes (300 units; margin 10 % = 30). Lot B, newer: 5 boxes (50 units; margin one box = 10).
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->receiveBatch($this->brufen, 30, 'A', 1100);
        $this->receiveBatch($this->brufen, 5, 'B', 1200);

        $this->setOnHand($this->brufen, 40);
        $response = $this->pull($this->device);
        // B takes 40 of 50; A has -10 left plus its margin of 30: reached.
        $this->assertSame(['A' => false, 'B' => false], $this->gone($response));
        $this->assertSame([1100, false], $this->shelf($response, $this->brufen));

        $this->setOnHand($this->brufen, 10);
        $response = $this->pull($this->device);
        // A has -40 left plus 30: presumed gone.
        $this->assertSame(['A' => true, 'B' => false], $this->gone($response));
        $this->assertSame([1200, false], $this->shelf($response, $this->brufen));
    }

    public function test_STK_2_zero_stock_presumes_every_batch_gone(): void
    {
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->receiveBatch($this->brufen, 30, 'A', 1100);
        $this->receiveBatch($this->brufen, 5, 'B', 1200);

        foreach ([0, -7] as $onHand) {
            $this->setOnHand($this->brufen, $onHand);
            $response = $this->pull($this->device);
            $this->assertSame(['A' => true, 'B' => true], $this->gone($response), "on hand {$onHand}");
            $this->assertSame([null, false], $this->shelf($response, $this->brufen), "on hand {$onHand}: the counter falls back to the reference MRP");
        }
    }

    public function test_STK_2_uncounted_product_reaches_every_lot(): void
    {
        // Activated, never counted (STK-7).
        $this->receiveBatch($this->brufen, 5, 'U', 1200);
        $this->setOnHand($this->brufen, -5);

        $response = $this->pull($this->device);

        $this->assertSame(['U' => false], $this->gone($response));
        $this->assertSame([1200, true], $this->shelf($response, $this->brufen));
    }

    public function test_SAF_2_reference_mrp_counts_while_old_stock_remains(): void
    {
        // 50 units on the shelf before lots began; a lot of 100 units at Rs 12.00.
        $this->counted($this->acme, $this->brufen['product_id'], 50, 40000);
        $this->receiveBatch($this->brufen, 10, 'N', 1200);

        $this->assertSame([1200, true], $this->shelf($this->pull($this->device), $this->brufen), 'old stock reached: the reference MRP is in the comparison');

        // 90 on hand: N takes it all; the old stock has -10 plus its margin of one box: not reached.
        $this->setOnHand($this->brufen, 90);
        $this->assertSame([1200, false], $this->shelf($this->pull($this->device), $this->brufen));
    }

    public function test_SAF_2_quick_receive_mrp_keeps_reference_out(): void
    {
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->brufen, 5, 1200)], warningsChecked: true));
        $this->setOnHand($this->brufen, 40);

        $response = $this->pull($this->device);

        $this->assertSame([1200, false], $this->shelf($response, $this->brufen), 'a quick-receive lot with an MRP enters at that MRP');
        $this->assertSame([], $response->json('changes.batches'), 'no batch was given');
    }

    public function test_SYN_5_state_sends_shelf_mrps_and_resends_on_stock_change(): void
    {
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->receiveBatch($this->brufen, 30, 'A', 1100);
        $other = $this->makeProduct('Untouched');
        $this->activate($this->acme, $other['product_id'], 800, 10);
        $this->counted($this->acme, $other['product_id'], 0, 0);
        $this->receiveBatch($other, 3, 'O', 1000);

        $first = $this->pull($this->device);
        $this->assertSame([$this->brufen['product_id'], $other['product_id']], collect($first->json('changes.shelf_mrps'))->pluck('product_id')->sort()->values()->all());

        // The pull that first reported the fix may be answered in full once more (duplicates are
        // expected, Q-054); from the next cursor on, only changes.
        $settled = $this->pull($this->device, $first->json('cursor'));
        $quiet = $this->pull($this->device, $settled->json('cursor'));
        $this->assertSame([], $quiet->json('changes.shelf_mrps'));
        $this->assertSame([], $quiet->json('changes.batches'));

        $this->setOnHand($this->brufen, 0);
        $second = $this->pull($this->device, $quiet->json('cursor'));
        $this->assertSame([[$this->brufen['product_id'], null, false]], array_map(fn ($i) => [$i['product_id'], $i['lowest_mrp_paisa'], $i['reference_counts']], $second->json('changes.shelf_mrps')));
        $this->assertSame(['A' => true], $this->gone($second), "the product's batches are re-sent with presumed_gone");
    }

    public function test_STK_2_batch_mrp_correction_resends_batch_and_shelf_mrp(): void
    {
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->receiveBatch($this->brufen, 30, 'T', 100);
        // Some sold, so the old stock's margin no longer reaches.
        $this->setOnHand($this->brufen, 250);
        $first = $this->pull($this->device);
        $this->assertSame([100, false], $this->shelf($first, $this->brufen), 'a mistyped MRP');

        $batchId = (int) $this->fixture()->selectOne('select id from batches')->id;
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(ReceiptLots::class)->correctBatchMrp($batchId, 1100, $u));

        $second = $this->pull($this->device, $first->json('cursor'));
        $this->assertSame(1100, $second->json('changes.batches.0.printed_mrp_paisa'));
        $this->assertSame([1100, false], $this->shelf($second, $this->brufen));
    }

    public function test_SAF_2_batches_sent_only_to_devices_reporting_shelf_mrp(): void
    {
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->receiveBatch($this->brufen, 30, 'A', 1100);
        $old = $this->makeDevice($this->acme, 'W2');

        $response = $this->pull($old, fixed: false);
        $this->assertSame([[], []], [$response->json('changes.batches'), $response->json('changes.shelf_mrps')], 'an old counter prices at the reference MRP, as before');
        $this->assertSame(['0.12.0', null], $this->deviceRow($old));

        $response = $this->pull($this->device);
        $this->assertCount(1, $response->json('changes.batches'));
        $this->assertCount(1, $response->json('changes.shelf_mrps'));
        $row = $this->deviceRow($this->device);
        $this->assertSame('0.13.0', $row[0]);
        $this->assertNotNull($row[1]);
    }

    public function test_SAF_2_device_gaining_shelf_mrp_gets_batches_in_full(): void
    {
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->receiveBatch($this->brufen, 30, 'A', 1100);

        $before = $this->pull($this->device, fixed: false);
        $this->assertSame([], $before->json('changes.batches'));

        // Updated: the first pull that reports the fix gets both lists whole, whatever its cursor.
        $after = $this->pull($this->device, $before->json('cursor'));
        $this->assertSame(['A' => false], $this->gone($after));
        $this->assertCount(1, $after->json('changes.shelf_mrps'));

        $settled = $this->pull($this->device, $after->json('cursor'));
        $again = $this->pull($this->device, $settled->json('cursor'));
        $this->assertSame([], $again->json('changes.batches'), 'then only changes again');

        // Reinstalled from an old installer: no batches, and the mark is cleared.
        $this->assertSame([], $this->pull($this->device, $again->json('cursor'), fixed: false)->json('changes.batches'));
        $this->assertNull($this->deviceRow($this->device)[1]);
    }

    /** @return array{0: ?string, 1: ?string} shell_version and shelf_mrp_since_xid */
    private function deviceRow(array $device): array
    {
        $row = $this->fixture()->selectOne('select shell_version, shelf_mrp_since_xid::text as x from devices where id = ?', [$device['device_id']]);

        return [$row->shell_version, $row->x];
    }
}

<?php

namespace Tests\Feature\Stock;

use App\Filament\Pages\StoreSettings;
use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Data\SupplierReturnLineData;
use App\Modules\Stock\StockMarks;
use App\Modules\Stock\StockOverview;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\ExpiryMargin;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 22a: the batch pick and expiry block, server side (SAF-1, STK-2; Q-190, Q-199 to Q-202;
 * sync-api.yaml StateResponse.expiry_margin_days and BatchItem.confirmed_gone; flags.md
 * BATCH_NOT_CONFIRMED and EXPIRED_BATCH_SOLD_OFFLINE; core-tables.md tenants.expiry_margin_days).
 *
 * Service surface chosen for these tests: `App\Modules\Tenancy\ExpiryMargin` with
 * `current(User)` and `set(int $days, User)`, owner only, audited as `setting.expiry_margin_days`;
 * Store settings has the field `expiry_margin_days` (0 to 365).
 *
 * Brufen: a box of 10, reference MRP Rs 10.00 a box. Receipts are stamped by the database clock,
 * so expiry months are worked out from the database's date in Asia/Karachi.
 */
class ExpiryBlockTest extends TestCase
{
    use AuditFixtures, CostingFixtures, CountFixtures, DeviceFixtures, ReturnFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    private int $owner;

    private int $manager;

    private int $supplier;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->owner = $this->makeUser($this->acme, 'owner', 'owner@acme.example');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);
    }

    /** The month $months from today (Asia/Karachi), as YYYY-MM; its batches expire on its last day. */
    private function month(int $months): string
    {
        return $this->fixture()->selectOne(
            "select to_char((now() at time zone 'Asia/Karachi')::date + make_interval(months => ?), 'YYYY-MM') as m",
            [$months],
        )->m;
    }

    private function receiveBatch(int $boxes, string $number, string $expiryMonth, int $mrp = 1000): int
    {
        static $n = 0;
        $this->postPurchase($this->acme, $this->manager, $this->invoice(
            $this->supplier,
            [$this->invoiceLine($this->brufen, $boxes, 800, batches: [$this->batchRow($boxes, $number, $expiryMonth, $mrp)])],
            'INV-'.++$n,
            warningsChecked: true,
        ));

        return $this->batchId($number);
    }

    private function batchId(string $number): int
    {
        return (int) $this->fixture()->selectOne('select id from batches where number = ?', [$number])->id;
    }

    private function setOnHand(int $units): void
    {
        $this->fixture()->update("update stock_balances set quantity_base_units = ? where product_id = ? and stock_state = 'saleable'", [$units, $this->brufen['product_id']]);
    }

    private function pull(): TestResponse
    {
        $this->flushHeaders();
        $this->withHeaders(['X-Shell-Version' => '0.22.0', 'X-Shell-Capabilities' => 'shelf-mrp']);

        return $this->state($this->device)->assertOk();
    }

    /** @return array<string, array{0: bool, 1: bool}> number => [presumed_gone, confirmed_gone] */
    private function gone(TestResponse $response): array
    {
        return collect($response->json('changes.batches'))
            ->mapWithKeys(fn ($b) => [$b['number'] => [$b['presumed_gone'], $b['confirmed_gone']]])
            ->sortKeys()->all();
    }

    private function line(int $units, array $overrides = []): array
    {
        return $this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], $units, $overrides);
    }

    /** Sends a one-line sale made an hour from now (after every receipt here); returns it. */
    private function sellNow(int $sequence, array $line, bool $offline = false): array
    {
        $sale = $this->sale($this->device, $sequence, [$line], array_replace($this->anHourFromNow(), ['captured_offline' => $offline]));
        $this->sendSale($this->device, $sale)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertContains($this->postingOf($sale['doc_id'])?->status, ['posted', 'posted_flagged'], 'a sale always posts');

        return $sale;
    }

    /** @return list<string> the expiry flags on the sale's lines */
    private function expiryFlags(array $sale): array
    {
        return array_values(array_map(fn ($f) => $f[1], array_filter(
            $this->lineFlagsOf($sale['doc_id']),
            fn ($f) => in_array($f[1], ['BATCH_NOT_CONFIRMED', 'EXPIRED_BATCH_SOLD_OFFLINE'], true),
        )));
    }

    private function marks(\Closure $call): mixed
    {
        return $this->asUser($this->acme, $this->manager, fn (User $user) => $call(app(StockMarks::class), $user));
    }

    public function test_SAF_1_state_carries_expiry_margin(): void
    {
        $this->assertSame(90, $this->pull()->json('expiry_margin_days'), 'default 90 days');

        $this->fixture()->update('update tenants set expiry_margin_days = 30 where id = ?', [$this->acme['tenant_id']]);
        $first = $this->pull();
        $this->assertSame(30, $first->json('expiry_margin_days'));

        $this->flushHeaders();
        $this->withHeaders(['X-Shell-Version' => '0.22.0', 'X-Shell-Capabilities' => 'shelf-mrp']);
        $this->assertSame(30, $this->state($this->device, $first->json('cursor'))->assertOk()->json('expiry_margin_days'), 'sent on an incremental response too');
    }

    public function test_SAF_1_owner_sets_expiry_margin_audited(): void
    {
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->fillForm(['expiry_margin_days' => 400])
            ->call('save')
            ->assertHasFormErrors(['expiry_margin_days']));

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->fillForm(['expiry_margin_days' => 60])
            ->call('save')
            ->assertHasNoFormErrors());
        $this->assertSame(60, (int) $this->fixture()->selectOne('select expiry_margin_days from tenants where id = ?', [$this->acme['tenant_id']])->expiry_margin_days);

        $events = $this->auditEvents($this->acme, 'setting.expiry_margin_days');
        $this->assertCount(1, $events);
        $this->assertSame([$this->owner, 'done'], [(int) $events[0]->actor_user_id, $events[0]->outcome]);

        $this->expectException(AuthorizationException::class);
        $this->asUser($this->acme, $this->manager, fn (User $user) => app(ExpiryMargin::class)->set(10, $user));
    }

    public function test_SAF_1_stock_screen_expiring_uses_store_margin(): void
    {
        // Expires at the end of the month after next: between about 31 and 92 days away.
        $this->receiveBatch(3, 'D1', $this->month(2));
        $rows = fn () => $this->asUser($this->acme, $this->manager, fn (User $u) => app(StockOverview::class)->rows($u));
        $status = fn () => collect($rows())->firstWhere('product_id', $this->brufen['product_id'])->status;

        $this->fixture()->update('update tenants set expiry_margin_days = 365 where id = ?', [$this->acme['tenant_id']]);
        $this->assertSame('expiring', $status());

        $this->fixture()->update('update tenants set expiry_margin_days = 20 where id = ?', [$this->acme['tenant_id']]);
        $this->assertNull($status(), 'beyond a 20-day margin');
    }

    public function test_STK_2_batch_confirmed_gone_by_shelf_check(): void
    {
        $a = $this->receiveBatch(3, 'A', $this->month(12));
        $this->receiveBatch(3, 'B', $this->month(12));
        $this->assertSame(['A' => [false, false], 'B' => [false, false]], $this->gone($this->pull()));

        $this->marks(fn (StockMarks $m, User $u) => $m->batchGone($this->brufen['product_id'], $a, $u));
        $this->assertSame(['A' => [true, true], 'B' => [false, false]], $this->gone($this->pull()));
    }

    public function test_STK_2_batch_confirmed_gone_when_named_returns_cover_its_lots(): void
    {
        $this->receiveBatch(3, 'A', $this->month(12));
        $b = $this->receiveBatch(5, 'B', $this->month(12));
        $send = fn (int $packs) => $this->asUser($this->acme, $this->manager, fn (User $u) => app(SupplierReturns::class)->send(new SupplierReturnData($this->supplier, [
            new SupplierReturnLineData(productId: $this->brufen['product_id'], reason: 'expired', packId: $this->brufen['pack_id'], packs: $packs, batchId: $b),
        ]), $u));

        $send(3);
        $this->assertSame([false, false], $this->gone($this->pull())['B'], 'two boxes of B are still unaccounted for');

        $send(2);
        $this->assertSame([true, true], $this->gone($this->pull())['B'], 'every unit of B went back by name');
    }

    public function test_STK_2_presumed_gone_batch_not_confirmed_gone(): void
    {
        // A: 30 units, older; B: 30 units, newer. 20 on hand reach only B (and A's margin does not).
        $this->receiveBatch(3, 'A', $this->month(12));
        $this->receiveBatch(3, 'B', $this->month(12));
        $this->setOnHand(20);

        $this->assertSame(['A' => [true, false], 'B' => [false, false]], $this->gone($this->pull()), 'the estimate is not a known fact');
    }

    public function test_STK_2_batch_received_again_after_gone_mark_not_confirmed_gone(): void
    {
        $a = $this->receiveBatch(3, 'A', $this->month(12));
        $this->marks(fn (StockMarks $m, User $u) => $m->batchGone($this->brufen['product_id'], $a, $u));
        $this->assertSame([true, true], $this->gone($this->pull())['A']);

        $this->receiveBatch(2, 'A', $this->month(12));
        $this->assertSame([false, false], $this->gone($this->pull())['A'], 'the new lot is on the shelf');

        $this->marks(fn (StockMarks $m, User $u) => $m->batchGone($this->brufen['product_id'], $a, $u));
        $this->marks(fn (StockMarks $m, User $u) => $m->batchSeen($this->brufen['product_id'], 'A', $this->month(12), 1000, 5, $u));
        $this->assertFalse($this->gone($this->pull())['A'][1], 'seen on the shelf after the mark');
    }

    public function test_SAF_1_line_without_batch_flagged_batch_not_confirmed(): void
    {
        $near = $this->receiveBatch(3, 'N', $this->month(1));
        $this->receiveBatch(3, 'F', $this->month(24));

        $sale = $this->sellNow(1, $this->line(5));
        $this->assertSame(['BATCH_NOT_CONFIRMED'], $this->expiryFlags($sale));
        $flag = $this->fixture()->selectOne("select line_id, details from document_flags where code = 'BATCH_NOT_CONFIRMED'");
        $this->assertSame($sale['body']['lines'][0]['line_id'], $flag->line_id);
        $this->assertSame(['batch_ids' => [$near]], json_decode($flag->details, true), 'only the batch within the margin');

        $picked = $this->sellNow(2, $this->line(5, ['batch' => ['batch_id' => $near], 'batch_source' => 'picked']));
        $this->assertSame([], $this->expiryFlags($picked), 'a picked batch within the margin is a warning, not a flag');
    }

    public function test_SAF_1_no_flag_when_batch_confirmed_gone_or_beyond_margin(): void
    {
        $near = $this->receiveBatch(3, 'N', $this->month(1));
        $this->receiveBatch(3, 'F', $this->month(24));
        $this->marks(fn (StockMarks $m, User $u) => $m->batchGone($this->brufen['product_id'], $near, $u));

        $this->assertSame([], $this->expiryFlags($this->sellNow(1, $this->line(5))), 'N is confirmed gone; F is beyond the margin');

        // The owner widens the margin past F's expiry: F now triggers the question.
        $this->fixture()->update('update tenants set expiry_margin_days = 365 where id = ?', [$this->acme['tenant_id']]);
        $this->receiveBatch(3, 'G', $this->month(6));
        $this->assertSame(['BATCH_NOT_CONFIRMED'], $this->expiryFlags($this->sellNow(2, $this->line(5))));
    }

    public function test_SAF_1_no_flag_for_batch_received_after_the_sale(): void
    {
        $this->receiveBatch(3, 'N', $this->month(1));

        // Made on 2026-12-10 (the fixture's date), before the receipt; synced now.
        $sale = $this->sale($this->device, 1, [$this->line(5)], ['captured_offline' => true]);
        $this->sendSale($this->device, $sale)->assertOk();
        $this->assertSame([], $this->expiryFlags($sale), 'the batch was not in the store when it sold');
    }

    public function test_SAF_1_expired_batch_sold_offline_posts_flagged(): void
    {
        $old = $this->receiveBatch(3, 'X', $this->month(-1));

        $sale = $this->sellNow(1, $this->line(5, ['batch' => ['batch_id' => $old], 'batch_source' => 'picked']), offline: true);
        $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status, 'kept, not refused');
        $this->assertSame(['EXPIRED_BATCH_SOLD_OFFLINE'], $this->expiryFlags($sale));
        $this->assertSame($old, (int) $this->saleLineRow($sale['body']['lines'][0]['line_id'])->batch_id);
    }

    public function test_SAF_1_scanned_batch_matched_by_number_and_expiry(): void
    {
        $known = $this->receiveBatch(3, 'K', $this->month(12));
        $expiry = (string) $this->fixture()->selectOne("select to_char(expiry, 'YYYY-MM-DD') as e from batches where id = ?", [$known])->e;

        $sale = $this->sellNow(1, $this->line(5, ['batch' => ['number' => 'K', 'expiry' => $expiry], 'batch_source' => 'scanned']));
        $this->assertSame($known, (int) $this->saleLineRow($sale['body']['lines'][0]['line_id'])->batch_id, 'the scan names a known batch');
        $this->assertSame([], $this->expiryFlags($sale));

        // A scanned batch the server does not know, expired by its own printed date.
        $unknown = $this->sellNow(2, $this->line(5, ['batch' => ['number' => 'ZZ9', 'expiry' => '2026-01-31'], 'batch_source' => 'scanned']), offline: true);
        $this->assertNull($this->saleLineRow($unknown['body']['lines'][0]['line_id'])->batch_id);
        $this->assertSame(['EXPIRED_BATCH_SOLD_OFFLINE'], $this->expiryFlags($unknown));
    }
}

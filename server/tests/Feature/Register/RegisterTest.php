<?php

namespace Tests\Feature\Register;

use App\Modules\Returns\Quarantine;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Support\Facades\DB;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\PrescriptionFixtures;
use Tests\Support\RegisterFixtures;
use Tests\Support\ReportFixtures;
use Tests\Support\ReturnFixtures;
use Tests\TestCase;

/**
 * Slice 22c: the controlled register as posting writes it (SAF-4, STK-7, PRM-5, RX-5, TXN-5;
 * Q-242 to Q-248; core-tables.md section 19k; flags.md).
 */
class RegisterTest extends TestCase
{
    use CostingFixtures, CountFixtures, DeviceFixtures, LedgerFixtures, PrescriptionFixtures, RegisterFixtures, ReportFixtures, ReturnFixtures;

    private array $acme;

    private array $device;

    private int $owner;

    private int $qp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->qp = $this->makeUser($this->acme, 'qp');
        $this->device = $this->makeDevice($this->acme);
    }

    private function stock(string $name = 'Xanax 0.5mg', int $units = 100): array
    {
        return $this->controlledStock($this->acme, $this->owner, $name, $units);
    }

    private function sellOne(int $sequence, array $product, int $units, array $envelope = []): array
    {
        return $this->sellLines($this->device, $sequence, [$this->controlledLine($product, $units, $this->qp)], $envelope);
    }

    public function test_SAF_4_every_movement_of_a_controlled_product_is_an_entry(): void
    {
        $xanax = $this->stock();
        $supplier = $this->makeSupplier($this->acme);
        $this->postPurchase($this->acme, $this->owner, $this->invoice($supplier, [$this->invoiceLine($xanax, 5, 800)]));
        $sale = $this->sellOne(1, $xanax, 30);
        $this->push($this->device, $this->returnDoc($this->device, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 10, 1000)]));
        $second = $this->sellOne(3, $xanax, 20);
        $this->push($this->device, $this->reversalDoc($this->device, 4, 'sale_cancel', $second, [['method' => 'cash', 'amount_paisa' => -2000]]));

        $this->assertSame([
            [1, 'opening', 0, 0], [2, 'movement', 100, 100], [3, 'movement', 50, 150], [4, 'movement', -30, 120],
            [5, 'movement', 10, 130], [6, 'movement', -20, 110], [7, 'movement', 20, 130],
        ], $this->pageOf($this->acme));
        $this->assertSame(130, $this->held($this->acme, $xanax));
        $entry = $this->registerEntries($this->acme)[3];
        $this->assertSame([(int) $this->documentOf($sale['doc_id'])->id, $sale['body']['lines'][0]['line_id']], [(int) $entry->document_id, $entry->line_id]);
        $this->assertSame([], $this->reconcile($this->acme));
    }

    public function test_SAF_4_moves_between_shelf_and_quarantine_are_no_entry(): void
    {
        $xanax = $this->stock();
        $sale = $this->sellOne(1, $xanax, 30);
        foreach ([2 => 10, 3 => 5] as $sequence => $units) {
            $this->push($this->device, $this->returnDoc($this->device, $sequence, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], $units, $units * 100)]));
        }
        [$released, $writtenOff] = array_map('intval', array_column($this->fixture()->select('select id from return_lines order by id'), 'id'));
        $before = count($this->registerEntries($this->acme));

        $this->asUser($this->acme, $this->owner, fn (User $u) => app(Quarantine::class)->release($released, $u));
        $this->assertCount($before, $this->registerEntries($this->acme));

        $this->asUser($this->acme, $this->owner, fn (User $u) => app(Quarantine::class)->writeOff($writtenOff, $u));
        $page = $this->pageOf($this->acme);
        $this->assertSame([$before + 1, 'movement', -5, 80], end($page));
        $this->assertSame(80, $this->held($this->acme, $xanax));
    }

    public function test_SAF_4_only_controlled_products_are_entered(): void
    {
        $otc = $this->classified($this->acme, 'Panadol 500mg', 'none');
        $augmentin = $this->classified($this->acme, 'Augmentin 625mg', 'prescription_reference');
        $unlinked = $this->makeProduct('New Syrup', linked: false);
        $this->activateProduct($this->acme, $unlinked);

        $this->sellLines($this->device, 1, array_map(fn (array $p) => $this->saleLine($p['product_id'], $p['pack_id'], 2), [$otc, $augmentin, $unlinked]));

        $this->assertSame([], $this->registerEntries($this->acme));
    }

    public function test_SAF_4_one_series_per_branch_with_a_balance_per_medicine(): void
    {
        $xanax = $this->stock();
        $valium = $this->stock('Valium 5mg', 40);
        $this->sellLines($this->device, 1, [$this->controlledLine($valium, 4, $this->qp), $this->controlledLine($xanax, 6, $this->qp), $this->controlledLine($xanax, 1, $this->qp)]);

        $this->assertSame([[3, 'opening', 0, 0], [4, 'movement', 40, 40], [5, 'movement', -4, 36]], $this->pageOf($this->acme, $valium));
        $this->assertSame([[1, 'opening', 0, 0], [2, 'movement', 100, 100], [6, 'movement', -6, 94], [7, 'movement', -1, 93]], $this->pageOf($this->acme, $xanax));

        // Another store has its own series.
        $bravo = $this->makeTenant('bravo');
        $this->controlledStock($bravo, $this->makeUser($bravo, 'owner'), 'Lexotanil 3mg', 10);
        $this->assertSame([1, 2], array_column($this->pageOf($bravo), 0));
    }

    public function test_SAF_4_two_counters_at_once_get_consecutive_numbers(): void
    {
        $xanax = $this->stock();
        $valium = $this->stock('Valium 5mg', 100);
        $other = $this->makeDevice($this->acme, 'W2');
        $this->slowInserts('register_entries', 0.3);

        try {
            $this->concurrently(
                fn () => $this->sellOne(1, $xanax, 3)['doc_id'],
                fn () => $this->sellLines($other, 1, [$this->controlledLine($valium, 4, $this->qp)])['doc_id'],
            );
        } finally {
            $this->dropSlowInserts('register_entries');
        }

        $entries = $this->registerEntries($this->acme);
        $this->assertSame(range(1, 6), array_map(fn ($e) => (int) $e->number, $entries));
        $this->assertLessThanOrEqual($entries[5]->numbered_at, $entries[4]->numbered_at);
    }

    public function test_SAF_4_exchange_enters_the_return_and_the_new_line(): void
    {
        $xanax = $this->stock();
        $valium = $this->stock('Valium 5mg', 40);
        $sale = $this->sellOne(1, $xanax, 10);
        $this->push($this->device, $this->returnDoc($this->device, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 10, 1000)],
            ['new_lines' => [$this->controlledLine($valium, 10, $this->qp)]]));

        $this->assertSame([[6, 'movement', 10, 100], [7, 'movement', -10, 30]], array_slice($this->pageOf($this->acme), 5));
    }

    public function test_SAF_4_late_entry_is_marked_and_earlier_balances_stay(): void
    {
        $xanax = $this->stock();
        $valium = $this->stock('Valium 5mg', 40);
        // Back-office stock is counted now; these bills happen after it.
        $at = fn (int $minutes) => ['occurred_at' => now('Asia/Karachi')->addMinutes($minutes)->format('Y-m-d\TH:i:sP')];
        $this->fixture()->update("update register_entries set occurred_at = occurred_at - interval '1 day'");
        $this->sellOne(1, $xanax, 5, $at(-10));
        $before = $this->pageOf($this->acme);

        $late = $this->sellOne(2, $xanax, 3, $at(-30));
        $other = $this->sellLines($this->device, 3, [$this->controlledLine($valium, 1, $this->qp)], $at(-20));

        $this->assertSame($before, array_slice($this->pageOf($this->acme), 0, count($before)));
        $this->assertSame([[false, 95], [true, 92], [false, 39]],
            array_map(fn ($e) => [$e->late, (int) $e->balance_base_units], array_slice($this->registerEntries($this->acme), 4)));
        $this->assertContains('LATE_REGISTER_ENTRY', $this->flagsOf($late['doc_id']));
        $this->assertNotContains('LATE_REGISTER_ENTRY', $this->flagsOf($other['doc_id']));
    }

    public function test_SAF_4_a_fast_counter_clock_does_not_make_later_entries_late(): void
    {
        $xanax = $this->stock();
        $this->fixture()->update("update register_entries set occurred_at = occurred_at - interval '1 day', numbered_at = numbered_at - interval '1 day'");
        $this->sellOne(1, $xanax, 5, ['occurred_at' => now('Asia/Karachi')->addDays(3)->format('Y-m-d\TH:i:sP')]);
        $next = $this->sellOne(2, $xanax, 3, ['occurred_at' => now('Asia/Karachi')->addSeconds(30)->format('Y-m-d\TH:i:sP')]);

        $this->assertNotContains('LATE_REGISTER_ENTRY', $this->flagsOf($next['doc_id']));
    }

    public function test_SAF_4_missing_stock_posts_with_a_discrepancy_entry(): void
    {
        $xanax = $this->stock(units: 10);
        $sale = $this->sellOne(1, $xanax, 25);

        $this->assertSame([[3, 'movement', -25, -15], [4, 'discrepancy', 0, -15]], array_slice($this->pageOf($this->acme), 2));
        $this->assertSame(15, (int) $this->registerEntries($this->acme)[3]->missing_base_units);
        $this->assertContains('REGISTER_DISCREPANCY', $this->flagsOf($sale['doc_id']));
        $details = json_decode($this->fixture()->selectOne("select details from document_flags where code = 'REGISTER_DISCREPANCY'")->details, true);
        $this->assertEquals(['number' => 4, 'missing_base_units' => 15], $details);

        // Only the units of this line that the stock did not show.
        $this->sellOne(2, $xanax, 2);
        $this->assertSame(2, (int) $this->registerEntries($this->acme)[5]->missing_base_units);
        // A count puts it right with an entry of its own.
        $this->postCount($this->acme, $this->owner, 'stock_count', [[$xanax, 8]]);
        $page = $this->pageOf($this->acme);
        $this->assertSame([7, 'movement', 25, 8], end($page));
        $this->assertSame([], $this->reconcile($this->acme));
    }

    public function test_STK_7_stock_before_the_first_count_is_opened_as_not_counted(): void
    {
        // Sold before the pharmacist classified it, so the first count is what opens its register (Q-245).
        $brand = $this->makeProduct('Brufen 400mg');
        $this->activateProduct($this->acme, $brand);
        $this->sellOne(1, $brand, 5);
        $this->classify($brand, 'full_record');
        $this->postCount($this->acme, $this->owner, 'stock_count', [[$brand, 30]]);

        $this->assertSame([[1, 'opening', -5, -5], [2, 'movement', 35, 30]], $this->pageOf($this->acme));
        $this->assertSame([false, true], array_column($this->registerEntries($this->acme), 'counted'));
    }

    public function test_SAF_4_late_bill_after_a_count_enters_its_count_correction(): void
    {
        $xanax = $this->stock();
        $this->postCount($this->acme, $this->owner, 'stock_count', [[$xanax, 95]]);
        // Sold before that count, posted after it (STK-10).
        $sale = $this->sellOne(1, $xanax, 5);

        $this->assertSame([[3, 'movement', -5, 95], [4, 'movement', -5, 90], [5, 'movement', 5, 95]], array_slice($this->pageOf($this->acme), 2));
        $this->assertCount(1, array_keys($this->flagsOf($sale['doc_id']), 'LATE_REGISTER_ENTRY'));
        $this->assertSame([], $this->reconcile($this->acme));
    }

    public function test_SAF_4_register_opens_with_the_stock_when_a_medicine_becomes_controlled(): void
    {
        $product = $this->makeProduct('Tramal 50mg');
        $this->activateProduct($this->acme, $product);
        $this->postCount($this->acme, $this->owner, 'opening_stock', [[$product, 60]]);
        $this->countedLongAgo();
        $this->sellLines($this->device, 1, [$this->saleLine($product['product_id'], $product['pack_id'], 10)]);
        $this->assertSame([], $this->registerEntries($this->acme));

        $this->classify($product, 'full_record');
        $this->assertSame([], $this->reconcile($this->acme));
        $this->sellOne(2, $product, 5);
        $this->assertSame([[1, 'opening', 50, 50], [2, 'movement', -5, 45]], $this->pageOf($this->acme));

        // Not controlled for a while: the register takes the stock up again.
        $set = fn (bool $on) => $this->fixture()->update('update concept_classifications set controlled = ?, capture_level = ?', [$on, $on ? 'full_record' : 'none']);
        $set(false);
        $this->sellLines($this->device, 3, [$this->saleLine($product['product_id'], $product['pack_id'], 20)]);
        $this->assertSame([], $this->reconcile($this->acme));
        $set(true);
        $this->sellOne(4, $product, 1);
        $this->assertSame([[3, 'opening', -20, 25], [4, 'movement', -1, 24]], array_slice($this->pageOf($this->acme), 2));
    }

    public function test_STK_7_entries_say_not_counted_until_the_first_count(): void
    {
        $xanax = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $sale = $this->sellOne(1, $xanax, 5);
        $this->postCount($this->acme, $this->owner, 'stock_count', [[$xanax, 30]]);
        $this->countedLongAgo();
        $this->sellOne(2, $xanax, 1);

        $this->assertSame([[1, 'opening', 0, 0], [2, 'movement', -5, -5], [3, 'movement', 35, 30], [4, 'movement', -1, 29]], $this->pageOf($this->acme));
        $this->assertSame([false, false, true, true], array_column($this->registerEntries($this->acme), 'counted'));
        // An unknown quantity is no discrepancy.
        $this->assertNotContains('REGISTER_DISCREPANCY', $this->flagsOf($sale['doc_id']));
    }

    public function test_SAF_4_entries_after_a_restore_are_marked_reissued(): void
    {
        $xanax = $this->stock();
        $at = fn (int $minutes) => ['occurred_at' => now('Asia/Karachi')->addMinutes($minutes)->format('Y-m-d\TH:i:sP')];
        config()->set('sync.server_epoch', 2);
        config()->set('sync.server_epoch_started_at', now()->subMinutes(15)->toRfc3339String());

        $resent = $this->sellOne(1, $xanax, 5, $at(-30));
        $new = $this->sellOne(2, $xanax, 1, $at(-5));

        $this->assertSame([true, false], array_column(array_slice($this->registerEntries($this->acme), 2), 'reissued'));
        $this->assertContains('REGISTER_REISSUED', $this->flagsOf($resent['doc_id']));
        $this->assertNotContains('REGISTER_REISSUED', $this->flagsOf($new['doc_id']));

        // A mistyped setting never stops a sale.
        config()->set('sync.server_epoch_started_at', 'yesterday-ish');
        $this->sellOne(3, $xanax, 1, $at(-40));
        $this->assertCount(5, $this->registerEntries($this->acme));
    }

    public function test_TXN_5_register_entries_post_with_their_document_or_not_at_all(): void
    {
        $xanax = $this->stock();
        $this->failLedgerWritesOn('sale_bills');
        try {
            $sale = $this->sale($this->device, 1, [$this->controlledLine($xanax, 5, $this->qp)], ['schema_version' => 2]);
            $this->sendSale($this->device, $sale)->assertOk();
            $this->assertCount(2, $this->registerEntries($this->acme));
        } finally {
            $this->stopFailingLedgerWrites('sale_bills');
        }

        $this->failLedgerWritesOn('register_entries');
        try {
            $sale = $this->sale($this->device, 2, [$this->controlledLine($xanax, 5, $this->qp)], ['schema_version' => 2]);
            $this->sendSale($this->device, $sale)->assertOk();
        } finally {
            $this->stopFailingLedgerWrites('register_entries');
        }
        $this->assertSame(100, $this->held($this->acme, $xanax));
    }

    public function test_SAF_4_reconciliation_finds_a_register_that_is_not_the_stock(): void
    {
        $xanax = $this->stock();
        $this->fixture()->update('update register_entries set balance_base_units = 99 where number = 2');

        $this->assertSame([['register', "product {$xanax['product_id']}", '100', '99']], $this->reconcile($this->acme));
    }

    public function test_PRM_5_register_entries_only_for_qp_manager_and_owner(): void
    {
        $xanax = $this->stock();
        $count = fn (string $role) => app(TenantTransaction::class)->run(new TenantContext(tenantId: $this->acme['tenant_id'], role: $role),
            fn () => (int) DB::selectOne('select count(*) as n from register_entries')->n);

        foreach (['qp' => 2, 'manager' => 2, 'owner' => 2, 'cashier' => 0, 'support' => 0, 'device' => 0, '' => 0] as $role => $expected) {
            $this->assertSame($expected, $count($role), "as '{$role}'");
        }
        // Only the transaction that posts a document can enter it.
        $document = (int) $this->registerEntries($this->acme)[1]->document_id;
        $this->refusedAs($this->acme, $this->owner, "select * from record_register_entries({$document}, '[{\"product_id\": {$xanax['product_id']}, \"quantity_base_units\": 5}]', null)");
        $this->refusedAs($this->acme, $this->owner, 'insert into register_entries (tenant_id) values (1)');
    }

    public function test_RX_5_register_prescriptions_and_recalls_are_never_deleted(): void
    {
        $this->sellOne(1, $this->stock(), 5);

        foreach (['register_entries', 'prescriptions', 'prescription_lines', 'prescription_photos', 'patients', 'prescribers', 'recalls', 'recall_batches', 'recall_pulls', 'documents', 'stock_movements'] as $table) {
            $this->refusedAs($this->acme, $this->owner, "delete from {$table}");
            $this->refusedAs($this->acme, $this->owner, "truncate {$table}");
        }
        $this->refusedAs($this->acme, $this->owner, 'update register_entries set late = false');
    }
}

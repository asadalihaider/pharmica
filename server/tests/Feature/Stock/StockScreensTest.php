<?php

namespace Tests\Feature\Stock;

use App\Filament\Pages\Stock;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\SupplierReturns\Pages\CreateSupplierReturn;
use App\Filament\Resources\SupplierReturns\Pages\ListSupplierReturns;
use App\Filament\Resources\Users\Pages\ListUsers;
use Filament\Tables\Enums\RecordActionsPosition;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 13b's back-office screens (STK-2, STK-4, RET-4; Q-173 to Q-180), owner and manager only.
 *
 * Surface chosen for these tests (Filament):
 * - `App\Filament\Pages\Stock` at /admin/stock: the stock rows (estimated expiry marked as such,
 *   with the date expiry is known from), the products priced below their newest batch with the
 *   reason, and three header actions for a shelf check: `markBatchGone` (`product_id`,
 *   `batch_id`), `markOldStockGone` (`product_id`) and `batchSeen` (`product_id`, `number`,
 *   `expiry` MM/YYYY, `mrp` rupees for the largest pack, `units`);
 * - `App\Filament\Pages\BatchSearch` at /admin/batch-search, searching `?query=`;
 * - `App\Filament\Resources\SupplierReturns\SupplierReturnResource` at /admin/supplier-returns:
 *   the list page `Pages\ListSupplierReturns` shows the open claims (lines with open units) with
 *   table actions `credit` (`credit_note_number`, `credit_note_date`, `credit` and `tax` in rupees)
 *   and `cancel` (`units`); the create page `Pages\CreateSupplierReturn` has `supplier_id` and a
 *   repeater `lines` of `product_id`, `reason`, `quarantine_lot_id` (blank for saleable stock),
 *   `pack_id`, `packs` and `batch_id`.
 */
class StockScreensTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private int $manager;

    private int $supplier;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->makeDevice($this->acme);
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->counted($this->acme, $this->brufen['product_id'], 50, 4_000);
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);
        $this->postPurchase($this->acme, $this->manager, $this->invoice(
            $this->supplier,
            [$this->invoiceLine($this->brufen, 10, 800, batches: [$this->batchRow(10, 'K9', '2028-03', 1200)])],
            warningsChecked: true,
        ));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_STK_2_stock_screens_need_owner_or_manager(): void
    {
        $owner = $this->makeUser($this->acme, 'owner');
        $cashier = $this->makeUser($this->acme, 'cashier');
        foreach (['/admin/stock', '/admin/batch-search', '/admin/supplier-returns', '/admin/supplier-returns/create'] as $path) {
            foreach ([$owner => 200, $this->manager => 200, $cashier => 403] as $userId => $status) {
                $this->assertSame($status, $this->statusFor($this->acme, $userId, $path), "{$path} for user {$userId}");
            }
        }
        $this->onPanel($this->acme, $cashier, fn () => Livewire::test(Stock::class)->assertForbidden());
    }

    public function test_STK_2_stock_page_shows_rows_estimate_and_priced_below(): void
    {
        $text = $this->pageText($this->acme, $this->manager, '/admin/stock');

        $this->assertStringContainsString('Brufen 400mg', $text);
        $this->assertStringContainsString('150', $text, 'on hand');
        $this->assertStringContainsString('estimated', strtolower($text));
        $known = $this->fixture()->selectOne("select to_char(min(received_at) at time zone 'Asia/Karachi', 'FMDD Mon YYYY') as d from receipt_lots")->d;
        $this->assertStringContainsString($known, $text, 'the date expiry is known from');
        $this->assertStringContainsString('Priced below newest batch', $text);
        $this->assertStringContainsString('Old stock', $text, 'the old stock keeps the reference Rs 10.00 below K9 at Rs 12.00');
    }

    public function test_STK_2_stock_page_searches_and_pages(): void
    {
        foreach (range(1, 30) as $n) {
            $this->activate($this->acme, $this->makeProduct(sprintf('Zinc %02d', $n), 10, 1000)['product_id'], 800, 10);
        }

        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(Stock::class)
            ->assertSee('Brufen 400mg')->assertSee('Zinc 24')->assertDontSee('Zinc 25')
            ->call('gotoPage', 2)
            ->assertSee('Zinc 25')->assertSee('Zinc 30')->assertDontSee('Zinc 24')
            ->searchTable('bruf')
            ->assertCountTableRecords(1)
            ->searchTable('1%')
            ->assertCountTableRecords(0));
    }

    /** The buttons come before the columns, so a narrow window never hides them. */
    public function test_STK_6_row_buttons_come_first(): void
    {
        $this->onPanel($this->acme, $this->manager, function () {
            foreach ([ListSupplierReturns::class, ListProducts::class, ListUsers::class, Stock::class] as $page) {
                $this->assertSame(
                    RecordActionsPosition::BeforeColumns,
                    Livewire::test($page)->instance()->getTable()->getRecordActionsPosition(),
                    $page,
                );
            }
        });
    }

    public function test_STK_2_shelf_check_actions_record_marks(): void
    {
        $batchId = (int) $this->fixture()->selectOne("select id from batches where number = 'K9'")->id;

        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(Stock::class)
            ->callAction('markOldStockGone', data: ['product_id' => $this->brufen['product_id']])
            ->assertHasNoActionErrors()
            ->callAction('markBatchGone', data: ['product_id' => $this->brufen['product_id'], 'batch_id' => $batchId])
            ->assertHasNoActionErrors()
            ->callAction('batchSeen', data: ['product_id' => $this->brufen['product_id'], 'number' => 'S2', 'expiry' => '09/2027', 'mrp' => '11.50', 'units' => 30])
            ->assertHasNoActionErrors());

        $marks = $this->fixture()->select('select m.kind, b.number, b.expiry, b.printed_mrp_paisa, m.units_seen from stock_marks m left join batches b on b.id = m.batch_id order by m.id');
        $this->assertSame([
            ['old_stock_gone', null, null, null, null],
            ['batch_gone', 'K9', '2028-03-31', 1200, null],
            ['batch_seen', 'S2', '2027-09-30', 1150, 30],
        ], array_map(fn ($m) => [$m->kind, $m->number, $m->expiry === null ? null : (string) $m->expiry, $m->printed_mrp_paisa === null ? null : (int) $m->printed_mrp_paisa, $m->units_seen === null ? null : (int) $m->units_seen], $marks));
    }

    public function test_STK_2_batch_search_page_shows_supplier(): void
    {
        $text = $this->pageText($this->acme, $this->manager, '/admin/batch-search?query=K9');

        $this->assertStringContainsString('Muller & Phipps', $text);
        $this->assertStringContainsString('Brufen 400mg', $text);
        $this->assertStringContainsString('Batch records begin', $text);
    }

    public function test_RET_4_screens_send_credit_and_cancel(): void
    {
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(CreateSupplierReturn::class)
            ->fillForm([
                'supplier_id' => $this->supplier,
                'lines' => [
                    ['product_id' => $this->brufen['product_id'], 'reason' => 'expired', 'quarantine_lot_id' => null, 'pack_id' => $this->brufen['pack_id'], 'packs' => 3, 'batch_id' => null],
                    ['product_id' => $this->brufen['product_id'], 'reason' => 'saleable', 'quarantine_lot_id' => null, 'pack_id' => $this->brufen['pack_id'], 'packs' => 2, 'batch_id' => null],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors());

        $lines = $this->fixture()->select('select id, units_base_units, reason from supplier_return_lines order by id');
        $this->assertSame([[30, 'expired'], [20, 'saleable']], array_map(fn ($l) => [(int) $l->units_base_units, $l->reason], $lines));
        $this->assertSame(50, $this->balance($this->acme, $this->brufen['product_id'], 'with_supplier'));

        // Too many: a form error, nothing posted.
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(CreateSupplierReturn::class)
            ->fillForm(['supplier_id' => $this->supplier, 'lines' => [
                ['product_id' => $this->brufen['product_id'], 'reason' => 'expired', 'quarantine_lot_id' => null, 'pack_id' => $this->brufen['pack_id'], 'packs' => 99, 'batch_id' => null],
            ]])
            ->call('create')
            ->assertHasErrors());
        $this->assertSame(2, (int) $this->fixture()->selectOne('select count(*) as n from supplier_return_lines')->n);

        [$expired, $saleable] = [(int) $lines[0]->id, (int) $lines[1]->id];
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListSupplierReturns::class)
            ->assertCanSeeTableRecords([$expired, $saleable])
            ->callTableAction('credit', $expired, data: ['credit_note_number' => 'CN-7', 'credit_note_date' => '2026-12-20', 'credit' => '20.00', 'tax' => '0'])
            ->assertHasNoTableActionErrors()
            ->callTableAction('cancel', $saleable, data: ['units' => 5])
            ->assertHasNoTableActionErrors());

        $settlements = $this->fixture()->select('select kind, units_base_units, credit_paisa, credit_note_number from supplier_return_settlements order by id');
        $this->assertSame([['credit', 30, 2_000, 'CN-7'], ['cancel', 5, null, null]], array_map(fn ($s) => [$s->kind, (int) $s->units_base_units, $s->credit_paisa === null ? null : (int) $s->credit_paisa, $s->credit_note_number], $settlements));

        // The credited line has left the open claims; the cancelled part has left the other.
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListSupplierReturns::class)
            ->assertCanNotSeeTableRecords([$expired])
            ->assertCanSeeTableRecords([$saleable]));
        $this->assertStringContainsString('Open claims', $this->pageText($this->acme, $this->manager, '/admin/supplier-returns'));
    }
}

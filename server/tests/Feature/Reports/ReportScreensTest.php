<?php

namespace Tests\Feature\Reports;

use App\Filament\Pages\DistributorDues;
use App\Filament\Pages\ReconciliationPage;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\ReportFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 14's back-office screens (ACC-1, ACC-2, ACC-5; Q-167, Q-181 to Q-183), owner and manager
 * only. Amounts show as "Rs 1,234.50".
 *
 * Surface chosen for these tests (Filament pages):
 * - `/admin/daily-report?date=YYYY-MM-DD`, `/admin/returns-report?from=&to=` and
 *   `/admin/khata-report?from=&to=`;
 * - `App\Filament\Pages\DistributorDues` at /admin/distributor-dues: each supplier's balance, a
 *   statement with `?supplier=<id>`, and the header action `recordPayment` (`supplier_id`,
 *   `amount` in rupees, `paid_on`, `method`, `reference`);
 * - `App\Filament\Pages\ReconciliationPage` at /admin/reconciliation: the latest run's
 *   differences by check, and the header action `runNow`, for the owner only.
 */
class ReportScreensTest extends TestCase
{
    use CostingFixtures;
    use CountFixtures;
    use DeviceFixtures;
    use ReportFixtures;
    use ReturnFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private array $device;

    private int $manager;

    private int $owner;

    private int $supplier;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_ACC_5_report_pages_need_owner_or_manager(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        foreach (['/admin/daily-report', '/admin/returns-report', '/admin/khata-report', '/admin/distributor-dues', '/admin/reconciliation'] as $path) {
            foreach ([$this->owner => 200, $this->manager => 200, $cashier => 403] as $userId => $status) {
                $this->assertSame($status, $this->statusFor($this->acme, $userId, $path), "{$path} for user {$userId}");
            }
        }
    }

    public function test_ACC_5_report_pages_render(): void
    {
        $sale = $this->push($this->device, $this->sale($this->device, 1, [$this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], 12)], $this->inShift($this->newShift(), '2026-12-14')));
        $this->push($this->device, $this->returnDoc($this->device, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 2, 200)], envelope: $this->inShift($this->newShift(), '2026-12-14')));

        $daily = $this->pageText($this->acme, $this->manager, '/admin/daily-report?date=2026-12-14');
        $this->assertStringContainsString('14 Dec 2026', $daily);
        $this->assertStringContainsString('Open', $daily);
        $this->assertStringContainsString('Rs 12.00', $daily, 'net sales');
        $this->assertStringContainsString('Rs 2.00', $daily, 'refunds');

        $this->closeDays($this->acme, '2026-12-16');
        $this->assertStringContainsString('Closed', $this->pageText($this->acme, $this->manager, '/admin/daily-report?date=2026-12-14'));

        $returns = $this->pageText($this->acme, $this->owner, '/admin/returns-report?from=2026-12-14&to=2026-12-14');
        $this->assertStringContainsString($sale['receipt_number'], $returns);
        $this->assertStringContainsString('Rs 2.00', $returns);

        $this->assertStringContainsString('Khata', $this->pageText($this->acme, $this->owner, '/admin/khata-report?from=2026-12-14&to=2026-12-14'));
    }

    public function test_ACC_1_distributor_dues_page_statement_and_record_payment(): void
    {
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->brufen, 10, 800)], 'INV-55'));

        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(DistributorDues::class)
            ->callAction('recordPayment', data: ['supplier_id' => $this->supplier, 'amount' => '30.50', 'paid_on' => '2026-12-14', 'method' => 'cheque', 'reference' => 'CHQ-9'])
            ->assertHasNoActionErrors());

        $payment = $this->fixture()->selectOne('select amount_paisa, method, reference from supplier_payments');
        $this->assertSame([3_050, 'cheque', 'CHQ-9'], [(int) $payment->amount_paisa, $payment->method, $payment->reference]);

        $text = $this->pageText($this->acme, $this->manager, '/admin/distributor-dues');
        $this->assertStringContainsString('Muller & Phipps', $text);
        $this->assertStringContainsString('Rs 49.50', $text, 'balance 8,000 less 3,050');

        $statement = $this->pageText($this->acme, $this->manager, "/admin/distributor-dues?supplier={$this->supplier}");
        $this->assertStringContainsString('INV-55', $statement);
        $this->assertStringContainsString('CHQ-9', $statement);
    }

    public function test_ACC_2_reconciliation_screen_shows_differences_and_run_now(): void
    {
        $this->fixture()->update("update stock_balances set quantity_base_units = 97 where product_id = ? and stock_state = 'saleable'", [$this->brufen['product_id']]);
        $this->reconcile($this->acme);

        $text = $this->pageText($this->acme, $this->manager, '/admin/reconciliation');
        $this->assertStringContainsString('Stock quantities', $text);
        $this->assertStringContainsString("product {$this->brufen['product_id']} saleable", $text);
        $this->assertStringContainsString('Brufen 400mg', $text, 'the product is named');

        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ReconciliationPage::class)->assertActionHidden('runNow'));
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(ReconciliationPage::class)->callAction('runNow')->assertHasNoActionErrors());

        $run = $this->fixture()->selectOne('select trigger, started_by_user_id from reconciliation_runs order by id desc limit 1');
        $this->assertSame(['manual', $this->owner], [$run->trigger, (int) $run->started_by_user_id]);
    }
}

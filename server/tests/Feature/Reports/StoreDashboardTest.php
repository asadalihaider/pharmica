<?php

namespace Tests\Feature\Reports;

use App\Modules\Reports\StoreDashboard;
use App\Modules\Stock\Data\RecallData;
use App\Modules\Stock\Recalls;
use App\Modules\Tenancy\Models\User;
use Carbon\CarbonImmutable;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\MonitoringFixtures;
use Tests\Support\PrescriptionFixtures;
use Tests\Support\RegisterFixtures;
use Tests\Support\ReportFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * The store dashboard, /admin (PRM-1, PRM-5, ACC-1, ACC-2, ACC-5; Q-258 to Q-260; core-tables.md
 * section 19m).
 *
 * Service surface: `App\Modules\Reports\StoreDashboard::figures(User): array`, inside the
 * back-office tenant transaction. A key is null when the user may not see it:
 * - `money`: `today` and `yesterday` (each `date`, `bills`, `net_takings_paisa`, `returns`),
 *   `khata` (`owed_paisa`, `customers`), `dues` (`owed_paisa`, `distributors`);
 * - `reconciliation`: `ran_at` (null before the first run) and `differences`;
 * - `stock`: `out`, `negative`, `expiring`, `uncounted`; `deliveries`; `quarantine`; `recalls`;
 * - `counters`: `enrolled`, `not_syncing`;
 * - `controlled_uncounted`: names.
 *
 * Brufen: a box of 10 bought at Rs 8.00, sold at 100 paisa a unit; 100 units counted.
 */
class StoreDashboardTest extends TestCase
{
    use AuditFixtures, CostingFixtures, CountFixtures, DeviceFixtures, LedgerFixtures, MonitoringFixtures, PrescriptionFixtures,
        RegisterFixtures, ReportFixtures, ReturnFixtures, StoreSetupFixtures;

    private const KEYS = ['money', 'reconciliation', 'stock', 'deliveries', 'quarantine', 'recalls', 'counters', 'controlled_uncounted'];

    private array $acme;

    private array $w1;

    private int $owner;

    private int $manager;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        // Noon today in Karachi: some of the figures use the database's own clock.
        CarbonImmutable::setTestNow(CarbonImmutable::now('Asia/Karachi')->setTime(12, 0));
        $this->acme = $this->makeTenant('acme');
        $this->w1 = $this->makeDevice($this->acme, 'W1');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
        $this->countedLongAgo();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function figures(?int $userId = null, ?array $tenant = null): array
    {
        return $this->asUser($tenant ?? $this->acme, $userId ?? $this->manager, fn (User $u) => app(StoreDashboard::class)->figures($u));
    }

    private function daysAgo(int $days): string
    {
        return CarbonImmutable::now('Asia/Karachi')->subDays($days)->toDateString();
    }

    private function sellOn(int $sequence, int $daysAgo, int $units, array $body = []): array
    {
        return $this->push($this->w1, $this->sale(
            $this->w1, $sequence, [$this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], $units)],
            $this->inShift($this->newShift(), $this->daysAgo($daysAgo), '09:00:00'), $body,
        ));
    }

    /** @return list<string> the keys the user sees */
    private function seen(array $figures): array
    {
        $this->assertSame(self::KEYS, array_keys($figures));

        return array_keys(array_filter($figures, fn ($f) => $f !== null));
    }

    private function product(string $name, ?array $tenant = null): array
    {
        $product = $this->makeProduct($name, 10, 1000);
        $this->activate($tenant ?? $this->acme, $product['product_id'], 800, 10);

        return $product;
    }

    private function receivedHoursAgo(int $documentId, int $hours): void
    {
        $this->fixture()->update('update quick_receives set received_at = now() - make_interval(hours => ?) where document_id = ?', [$hours, $documentId]);
    }

    public function test_ACC_5_dashboard_shows_today_and_yesterday_as_the_daily_report_does(): void
    {
        $this->sellOn(1, 2, 7);
        $sale = $this->sellOn(2, 1, 12);
        $this->push($this->w1, $this->returnDoc($this->w1, 3, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 2, 200)], envelope: $this->inShift($this->newShift(), $this->daysAgo(1), '10:00:00')));
        $this->sellOn(4, 0, 5);
        $this->sellOn(5, 0, 3);

        $money = $this->figures()['money'];
        $this->assertSame(['date' => $this->daysAgo(0), 'bills' => 2, 'net_takings_paisa' => 800, 'returns' => 0], $money['today']);
        $this->assertSame(['date' => $this->daysAgo(1), 'bills' => 1, 'net_takings_paisa' => 1000, 'returns' => 1], $money['yesterday']);
        $this->assertSame($this->report($this->acme, $this->manager, 'daily', $this->daysAgo(1))['net_takings_paisa'], $money['yesterday']['net_takings_paisa']);
    }

    public function test_ACC_1_dashboard_totals_khata_and_distributor_dues(): void
    {
        $money = $this->figures()['money'];
        $this->assertSame([['owed_paisa' => 0, 'customers' => 0], ['owed_paisa' => 0, 'distributors' => 0]], [$money['khata'], $money['dues']]);

        foreach ([['Bilal', 600], ['Ayesha', 400]] as $i => [$name, $owed]) {
            $customer = $this->makeCustomer($this->acme, $name);
            $this->setCreditLimit($customer, 100_000);
            $this->sellOn($i + 1, 1, intdiv($owed, 100), ['customer' => $this->existingCustomer($customer), 'tenders' => [['method' => 'udhaar', 'amount_paisa' => $owed]]]);
        }
        $this->push($this->w1, $this->khataPayment($this->w1, 3, $customer, 400, envelope: $this->inShift($this->newShift(), $this->daysAgo(0), '09:00:00')));
        $this->makeSupplier($this->acme, 'Premier');
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->makeSupplier($this->acme), [$this->invoiceLine($this->brufen, 10, 800)]));

        $money = $this->figures()['money'];
        $this->assertSame(['owed_paisa' => 600, 'customers' => 1], $money['khata'], 'Ayesha has paid');
        $this->assertSame(['owed_paisa' => 8_000, 'distributors' => 1], $money['dues'], 'nothing is owed to Premier');
    }

    public function test_STK_2_dashboard_counts_stock_by_status(): void
    {
        $this->fixture()->update('update tenants set batches_at_receiving = true, expiry_margin_days = 90 where id = ?', [$this->acme['tenant_id']]);
        $this->counted($this->acme, $this->product('Amoxil 500mg')['product_id'], 0, 0);
        $this->counted($this->acme, $this->product('Ventolin')['product_id'], 0, 0);
        $this->counted($this->acme, $this->product('Calpol')['product_id'], -5, 0);
        foreach (['Risek', 'Flagyl', 'Zantac'] as $name) {
            $this->product($name);
        }
        $soon = $this->product('Augmentin');
        $this->counted($this->acme, $soon['product_id'], 0, 0);
        $month = CarbonImmutable::now('Asia/Karachi')->startOfMonth()->addMonth()->format('Y-m');
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->makeSupplier($this->acme), [
            $this->invoiceLine($soon, 2, 800, batches: [$this->batchRow(2, 'A-1', $month, 1000)]),
        ], warningsChecked: true));

        $this->assertSame(['out' => 2, 'negative' => 1, 'expiring' => 1, 'uncounted' => 3], $this->figures()['stock']);
    }

    public function test_STK_6_dashboard_counts_deliveries_without_an_invoice_after_48_hours(): void
    {
        $supplier = $this->makeSupplier($this->acme);
        $receive = fn () => $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($supplier, [$this->quickReceiveLine($this->brufen, 1)]));
        [$young, $old, $matched] = [$receive(), $receive(), $receive()];
        $this->receivedHoursAgo($young, 47);
        $this->receivedHoursAgo($old, 49);
        $this->receivedHoursAgo($matched, 49);
        $this->assertSame(2, $this->figures()['deliveries']);

        // Flagged by the hourly job, then invoiced: it no longer waits, though its flag stays.
        $this->artisan('stock:flag-unmatched-quick-receives')->assertSuccessful();
        $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [
            $this->invoiceLine($this->brufen, 1, 800, quickReceiveLineId: (int) $this->quickReceiveLinesOf($matched)[0]->id),
        ]));
        $this->assertSame(1, $this->figures()['deliveries']);
    }

    public function test_RX_5_dashboard_counts_quarantine_and_recalled_batches_to_pull(): void
    {
        $this->assertSame([0, 0], [$this->figures()['quarantine'], $this->figures()['recalls']]);

        $sale = $this->sellOn(1, 1, 5);
        $this->push($this->w1, $this->returnDoc($this->w1, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 2, 200)], envelope: $this->inShift($this->newShift(), $this->daysAgo(0), '09:00:00')));
        $recall = fn (array $numbers) => $this->asUser($this->acme, $this->manager, fn (User $u) => app(Recalls::class)->record(
            new RecallData($this->brufen['product_id'], $numbers, 'drap', $this->daysAgo(1), 'Failed dissolution test', 'DRAP/1'), $u,
        ));
        $recall(['B-1', 'B-2']);
        $withdrawn = $recall(['B-3']);
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(Recalls::class)->withdraw($withdrawn, 'Wrong medicine', $u));

        $this->assertSame([1, 2], [$this->figures()['quarantine'], $this->figures()['recalls']]);

        // B-1 was looked for and not found: it is done.
        $id = (int) $this->fixture()->selectOne("select id from recall_batches where number = 'B-1'")->id;
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(Recalls::class)->pull($id, 0, $u));
        $this->assertSame([1, 1], [$this->figures()['quarantine'], $this->figures()['recalls']]);
    }

    public function test_REC_5_dashboard_counts_counters_not_syncing(): void
    {
        $now = CarbonImmutable::now();
        $this->syncedAt($this->acme, $this->w1, $now->subHours(2));
        $this->syncedAt($this->acme, $this->makeDevice($this->acme, 'W2'), $now->subHours(30));
        $this->syncedAt($this->acme, $this->makeDevice($this->acme, 'W3', revoked: true), $now->subDays(9));
        $this->registeredAt($this->acme, $this->makeDevice($this->acme, 'W4'), $now->subDays(2)); // never synced
        $this->assertSame(['enrolled' => 3, 'not_syncing' => 2], $this->figures()['counters']);

        $this->setPaidThrough($this->acme, $this->daysAgo(60));
        $this->assertSame(['enrolled' => 3, 'not_syncing' => 0], $this->figures()['counters'], 'an unpaid store');
    }

    public function test_ACC_2_dashboard_shows_the_latest_reconciliation(): void
    {
        $this->assertSame(['ran_at' => null, 'differences' => 0], $this->figures()['reconciliation']);

        $now = CarbonImmutable::now();
        $this->reconciliationRun($this->acme, ['stock_quantity', 'stock_quantity', 'khata'], $now->subDays(2));
        $this->reconciliationRun($this->acme, ['khata'], $now->subDay());

        $latest = $this->figures()['reconciliation'];
        $this->assertSame(1, $latest['differences']);
        $this->assertTrue($now->subDay()->startOfSecond()->equalTo(CarbonImmutable::parse($latest['ran_at'])));
    }

    public function test_STK_7_dashboard_names_controlled_medicines_never_counted(): void
    {
        $qp = $this->makeUser($this->acme, 'qp');
        $this->controlledStock($this->acme, $this->owner, 'Xanax 0.5mg', 100);
        $this->assertSame([], $this->figures($qp)['controlled_uncounted']);

        $this->classified($this->acme, 'Valium 5mg', 'full_record');
        $this->classified($this->acme, 'Amoxil 500mg', 'prescription_reference');
        $this->assertSame(['Valium 5mg'], $this->figures($qp)['controlled_uncounted']);
    }

    public function test_PRM_1_dashboard_shows_each_figure_only_with_its_permission(): void
    {
        $qp = $this->makeUser($this->acme, 'qp');
        $cashier = $this->makeUser($this->acme, 'cashier');

        $this->assertSame(self::KEYS, $this->seen($this->figures($this->owner)));
        $this->assertSame(self::KEYS, $this->seen($this->figures($this->manager)));
        $this->assertSame(['controlled_uncounted'], $this->seen($this->figures($qp)));
        $this->assertSame([], $this->seen($this->figures($cashier)));
        $this->assertSame([], array_filter($this->auditActions($this->acme), fn (string $a) => str_ends_with($a, ':refused')), 'opening the page is no refused attempt');

        $keys = [
            'reports' => ['money', 'reconciliation'],
            'stock_and_purchases' => ['stock', 'deliveries'],
            'release_quarantine' => ['quarantine'],
            'recalls' => ['recalls'],
            'devices' => ['counters'],
        ];
        foreach ($keys as $permission => $expected) {
            $this->setPermission($this->acme, $this->owner, 'cashier', $permission, true);
            $this->assertSame($expected, $this->seen($this->figures($cashier)), "a cashier with {$permission}");
            $this->setPermission($this->acme, $this->owner, 'cashier', $permission, false);

            $this->setPermission($this->acme, $this->owner, 'manager', $permission, false);
            $this->assertSame(array_values(array_diff(self::KEYS, $expected)), $this->seen($this->figures($this->manager)), "a manager without {$permission}");
            $this->setPermission($this->acme, $this->owner, 'manager', $permission, true);
        }
    }

    public function test_PRM_1_dashboard_shows_the_users_own_branch_only(): void
    {
        $b2 = $this->makeBranch($this->acme, 'B2');
        $b2Manager = $this->makeUser($b2, 'manager', 'b2@acme.example');
        $this->waitingWork();
        $this->makeDevice($b2, 'W9');

        $this->assertNothingWaiting($this->figures($b2Manager), 1);
        $this->assertSame(2, $this->figures($this->owner)['counters']['enrolled'], 'the owner sees every branch\'s counters');
        $this->assertSame(1, $this->figures($this->manager)['counters']['enrolled']);
    }

    public function test_TEN_2_dashboard_shows_no_other_store(): void
    {
        $this->waitingWork();
        $bravo = $this->makeTenant('bravo');

        $this->assertNothingWaiting($this->figures($this->makeUser($bravo, 'owner'), $bravo), 0);
    }

    /** Something under every figure of acme's first branch. */
    private function waitingWork(): void
    {
        $sale = $this->sellOn(1, 0, 5);
        $this->push($this->w1, $this->returnDoc($this->w1, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 2, 200)], envelope: $this->inShift($this->newShift(), $this->daysAgo(0), '10:00:00')));
        $customer = $this->makeCustomer($this->acme);
        $this->setCreditLimit($customer, 100_000);
        $this->sellOn(3, 1, 4, ['customer' => $this->existingCustomer($customer), 'tenders' => [['method' => 'udhaar', 'amount_paisa' => 400]]]);
        $supplier = $this->makeSupplier($this->acme);
        $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [$this->invoiceLine($this->brufen, 10, 800)]));
        $this->receivedHoursAgo($this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($supplier, [$this->quickReceiveLine($this->brufen, 1)])), 49);
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(Recalls::class)->record(
            new RecallData($this->brufen['product_id'], ['B-1'], 'drap', $this->daysAgo(1), 'Failed dissolution test', 'DRAP/1'), $u,
        ));
        $this->classified($this->acme, 'Valium 5mg', 'full_record');
        $this->reconciliationRun($this->acme, ['khata'], CarbonImmutable::now());

        $f = $this->figures();
        $this->assertSame([1, 400, 8_000, 1, 1, 1, 1, 1, ['Valium 5mg']], [
            $f['money']['today']['bills'], $f['money']['khata']['owed_paisa'], $f['money']['dues']['owed_paisa'], $f['reconciliation']['differences'],
            $f['stock']['uncounted'], $f['deliveries'], $f['quarantine'], $f['recalls'], $f['controlled_uncounted'],
        ]);
    }

    private function assertNothingWaiting(array $f, int $counters): void
    {
        $day = fn (int $daysAgo) => ['date' => $this->daysAgo($daysAgo), 'bills' => 0, 'net_takings_paisa' => 0, 'returns' => 0];
        $this->assertSame([
            'money' => ['today' => $day(0), 'yesterday' => $day(1), 'khata' => ['owed_paisa' => 0, 'customers' => 0], 'dues' => ['owed_paisa' => 0, 'distributors' => 0]],
            'reconciliation' => ['ran_at' => null, 'differences' => 0],
            'stock' => ['out' => 0, 'negative' => 0, 'expiring' => 0, 'uncounted' => 0],
            'deliveries' => 0,
            'quarantine' => 0,
            'recalls' => 0,
            'counters' => ['enrolled' => $counters, 'not_syncing' => 0],
            'controlled_uncounted' => [],
        ], $f);
    }

    public function test_PRM_1_dashboard_page_for_each_role(): void
    {
        $this->sellOn(1, 0, 12);
        $this->classified($this->acme, 'Valium 5mg', 'full_record');

        foreach ([$this->owner, $this->manager] as $user) {
            $text = $this->pageText($this->acme, $user, '/admin');
            foreach (['Sales and dues', 'Rs 12.00', 'Khata owed to you', 'Owed to distributors', 'Work waiting', 'Never counted', 'Valium 5mg'] as $shown) {
                $this->assertStringContainsString($shown, $text);
            }
            foreach (['Margin', 'Cost of sales', 'at the counter'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $text);
            }
        }

        $qp = $this->pageText($this->acme, $this->makeUser($this->acme, 'qp'), '/admin');
        $this->assertStringContainsString('Valium 5mg', $qp);
        $this->assertStringNotContainsString('Sales and dues', $qp);
        $this->assertStringNotContainsString('Work waiting', $qp);

        $cashier = $this->pageText($this->acme, $this->makeUser($this->acme, 'cashier'), '/admin');
        $this->assertStringContainsString('Your work is at the counter', $cashier);
        foreach (['Sales and dues', 'Work waiting', 'Valium', 'Rs '] as $hidden) {
            $this->assertStringNotContainsString($hidden, $cashier);
        }
    }

    public function test_PRM_5_support_sees_no_prescription_section(): void
    {
        $grant = $this->grantSupport($this->acme, $this->owner);

        $this->assertSame(
            array_values(array_diff(self::KEYS, ['controlled_uncounted'])),
            $this->seen($this->asStaff($this->acme, $grant, $this->staffUser(), fn (User $u) => app(StoreDashboard::class)->figures($u))),
        );
    }
}

<?php

namespace Tests\Feature\Support;

use App\Filament\Netrex\Pages\DashboardPage;
use App\Modules\Support\Exceptions\OperatorRefused;
use App\Modules\Support\NetrexDesk;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CatalogFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\MonitoringFixtures;
use Tests\Support\NetrexFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/** Slice 23: the super admin's dashboard (PRM-4, REC-5, CAT-3; Q-257; core-tables.md section 19f). */
class NetrexDashboardTest extends TestCase
{
    use AuditFixtures, CatalogFixtures, CostingFixtures, MonitoringFixtures, NetrexFixtures, SalesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 12:00', 'Asia/Karachi'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function figures(): array
    {
        return app(NetrexDesk::class)->dashboard($this->superAdmin());
    }

    public function test_PRM_4_dashboard_counts_stores_by_billing_and_lists_payments_due(): void
    {
        $dates = ['free' => null, 'paid' => '2027-06-30', 'soon' => '2027-01-05', 'later' => '2027-01-07', 'due' => '2026-12-20', 'unpaid' => '2026-11-30'];
        foreach ($dates as $slug => $date) {
            $tenant = $this->makeTenant($slug);
            $this->setPaidThrough($tenant, $date);
        }
        $this->grantSupport($tenant, $this->makeUser($tenant, 'owner'));

        $figures = $this->figures();
        $this->assertSame(['total' => 6, 'paid' => 4, 'due' => 1, 'unpaid' => 1, 'no_date' => 1, 'support_open' => 1], $figures['stores']);
        // Up to 14 days ahead (6 January), soonest first; 7 January is not listed.
        $this->assertSame(['unpaid', 'due', 'soon'], array_column($figures['payments'], 'slug'));
    }

    public function test_REC_5_dashboard_counts_counters_and_those_not_syncing(): void
    {
        $now = CarbonImmutable::now();
        $acme = $this->makeTenant('acme');
        $this->syncedAt($acme, $this->makeDevice($acme, 'W1'), $now->subHours(2));
        $this->syncedAt($acme, $this->makeDevice($acme, 'W2'), $now->subHours(30));
        $this->syncedAt($acme, $this->makeDevice($acme, 'W3', revoked: true), $now->subDays(9));
        $gone = $this->makeTenant('gone'); // unpaid: billing follows it up
        $this->setPaidThrough($gone, '2026-11-30');
        $this->syncedAt($gone, $this->makeDevice($gone, 'W1'), $now->subDays(20));

        $this->assertSame(['enrolled' => 3, 'not_syncing' => 1], $this->figures()['counters']);
    }

    public function test_CAT_3_dashboard_counts_catalog_work_waiting(): void
    {
        $unlinked = $this->makeProduct('Brufen', linked: false);
        $this->makeProduct('Panadol'); // linked to a concept nobody has classified
        $queue = fn (int $productId, string $due, ?string $linked) => $this->fixture()->insert(
            "insert into catalog_link_queue (kind, source, product_id, requested_at, due_at, linked_at) values ('product', 'import', ?, now(), ?, ?)",
            [$productId, $due, $linked],
        );
        $queue($unlinked['product_id'], '2020-01-01', null);
        $queue($this->makeProduct('Calpol', linked: false)['product_id'], '2099-01-01', null);
        $queue($this->makeProduct('Disprin')['product_id'], '2020-01-01', '2020-01-01');

        $this->assertSame(
            ['products' => 4, 'unlinked' => 2, 'queue' => 2, 'queue_overdue' => 1, 'unclassified' => 2],
            $this->figures()['catalog'],
        );
    }

    public function test_REC_5_dashboard_shows_failures_without_hiding_them_from_the_monitor(): void
    {
        $acme = $this->makeTenant('acme');
        $this->syncedAt($acme, $this->makeDevice($acme, 'W1'), CarbonImmutable::now()->subHours(30));
        $this->hostReport('db1', ['disk_used_percent' => 91]);
        app('queue.failer')->log('redis', 'default', json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'Probe']), new \RuntimeException('boom'));

        $attention = implode("\n", $this->figures()['attention']);
        $this->assertStringContainsString('Acme Pharmacy: counter W1 has not synced', $attention);
        $this->assertStringContainsString('disk 91 %', $attention);

        $this->assertNotEmpty($this->failing('failed_jobs'), 'the monitor still finds the failed job as new');
    }

    public function test_PRM_4_dashboard_is_the_super_admins_first_page_only(): void
    {
        $sana = $this->superAdmin();
        $ali = $this->supportStaff();
        $this->makeTenant('acme');

        $this->netrexGet($sana, '/')->assertRedirect($this->netrexUrl('/dashboard'));
        $this->netrexGet($ali, '/')->assertRedirect($this->netrexUrl('/stores'));
        $this->netrexGet($ali, '/dashboard')->assertForbidden();
        $this->netrexGet($sana, '/dashboard')->assertOk()->assertSee('Needs attention');
        $this->onNetrex($sana, fn () => Livewire::test(DashboardPage::class)->assertSee('Stores')->assertSee('Counters'));

        $this->expectException(OperatorRefused::class);
        app(NetrexDesk::class)->dashboard($ali);
    }
}

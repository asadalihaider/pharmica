<?php

namespace Tests\Feature\Support;

use App\Modules\Support\Exceptions\OperatorRefused;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\NetrexDesk;
use App\Modules\Support\OperatorStaff;
use Closure;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\Support\AuditFixtures;
use Tests\Support\CatalogFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\NetrexFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 23: what the Netrex panel does for each role (PRM-4, AUD-1; Q-253, Q-255, Q-256;
 * core-tables.md section 19f "The Netrex panel"). NetrexDesk is the one service its screens call.
 */
class NetrexDeskTest extends TestCase
{
    use AuditFixtures, CatalogFixtures, CostingFixtures, NetrexFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
    }

    private function desk(): NetrexDesk
    {
        return app(NetrexDesk::class);
    }

    /** @return array<string, Closure(Staff): mixed> the work only a super admin does (Q-256) */
    private function superAdminWork(): array
    {
        return [
            'create store' => fn (Staff $by) => $this->desk()->createStore($by, 'bravo', 'B1', 'o@bravo.example', 'Str0ng-owner-pass', 'Bravo Medical'),
            'paid through' => fn (Staff $by) => $this->desk()->setPaidThrough($by, 'acme', '2027-01-31'),
            'activity summary' => fn (Staff $by) => $this->desk()->setActivitySummary($by, 'acme', 'weekly'),
            'list staff' => fn (Staff $by) => $this->desk()->staff($by),
            'create staff' => fn (Staff $by) => $this->desk()->createStaff($by, 'new@netrex.example', 'New', 'support', 'Pass-word-123'),
            'disable staff' => fn (Staff $by) => $this->desk()->disableStaff($by, 'other@netrex.example'),
            'reset code' => fn (Staff $by) => $this->desk()->resetCode($by, 'other@netrex.example'),
            'catalog import' => fn (Staff $by) => $this->desk()->importCatalog($by, "gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa\n8964000000017,Panadol 500mg,GSK,,10,1000,800\n"),
            'worksheet' => fn (Staff $by) => $this->desk()->worksheet($by, 'PB_DR_2007', false),
            'classify' => fn (Staff $by) => $this->desk()->classify($by, $this->desk()->worksheet($by, 'PB_DR_2007', true)['csv'], 'Dr Q, 1234', '2026-12-22'),
        ];
    }

    private function refusalOf(Closure $work): ?string
    {
        try {
            $work();
        } catch (OperatorRefused $e) {
            return $e->reason;
        }

        return null;
    }

    public function test_PRM_4_support_cannot_do_super_admin_work(): void
    {
        $ali = $this->supportStaff();
        $sana = $this->superAdmin();
        $this->staffMember('other@netrex.example', 'support');

        foreach ($this->superAdminWork() as $name => $work) {
            $this->assertSame('not_super_admin', $this->refusalOf(fn () => $work($ali)), $name);
        }
        $this->assertNull($this->tenantBySlug('bravo'));
        $this->assertSame(3, (int) $this->fixture()->selectOne('select count(*) as n from staff_users')->n);

        foreach ($this->superAdminWork() as $name => $work) {
            $this->assertNull($this->refusalOf(fn () => $work($sana)), $name);
        }
        $this->assertNotNull($this->tenantBySlug('bravo'));
    }

    public function test_PRM_4_role_and_disabling_are_checked_on_every_action(): void
    {
        $sana = $this->superAdmin(); // the object keeps the old role: the check reads the row
        $this->fixture()->update("update staff_users set role = 'support' where id = ?", [$sana->id]);
        $this->assertSame('not_super_admin', $this->refusalOf(fn () => $this->desk()->setPaidThrough($sana, 'acme', '2027-01-31')));

        $this->fixture()->update('update staff_users set disabled_at = now() where id = ?', [$sana->id]);
        $this->assertSame('disabled_staff', $this->refusalOf(fn () => $this->desk()->stores($sana)));
        $this->assertSame('disabled_staff', $this->refusalOf(fn () => $this->desk()->queue($sana)));
        $this->assertNull(app(OperatorStaff::class)->staffUserId());
    }

    public function test_AUD_1_panel_changes_write_the_same_events_as_commands(): void
    {
        $sana = $this->superAdmin();
        $this->makeTenant('bravo');
        $facts = fn (string $slug) => array_map(
            fn (object $e) => [$e->action, $e->outcome, $this->decoded($e->after)],
            $this->fixture()->select("select * from audit_events where tenant_id = (select id from tenants where slug = ?) and action like 'netrex.%' order by id", [$slug]),
        );

        $this->desk()->setPaidThrough($sana, 'acme', '2027-01-31');
        $this->desk()->setActivitySummary($sana, 'acme', 'weekly');
        $this->artisan('tenants:paid-through', ['slug' => 'bravo', 'date' => '2027-01-31', '--staff' => $sana->email])->assertSuccessful();
        $this->artisan('tenant:activity-summary', ['--tenant' => 'bravo', '--frequency' => 'weekly', '--staff' => $sana->email])->assertSuccessful();
        $this->assertCount(2, $facts('acme'));
        $this->assertSame($facts('bravo'), $facts('acme'));

        $this->desk()->createStore($sana, 'city-care', 'B1', 'o@city.example', 'Str0ng-owner-pass', null);
        $this->assertSame([['netrex.tenant_create', 'done']], array_map(fn (array $f) => [$f[0], $f[1]], $facts('city-care')));

        foreach ($this->auditEvents($this->acme) as $event) {
            $this->assertSame([$sana->id, null], [(int) $event->staff_user_id, $event->server_login], $event->action);
        }
        $this->assertNull(app(OperatorStaff::class)->staffUserId(), 'nobody is recorded after the action');
    }

    public function test_AUD_1_refused_panel_change_is_logged_in_the_store_trail(): void
    {
        $ali = $this->supportStaff();
        $this->refusalOf(fn () => $this->desk()->setPaidThrough($ali, 'acme', '2030-01-31'));

        $events = $this->auditEvents($this->acme);
        $this->assertCount(1, $events);
        $this->assertSame(['netrex.paid_through', 'refused', 'not_super_admin', $ali->id], [$events[0]->action, $events[0]->outcome, $events[0]->reason, (int) $events[0]->staff_user_id]);
        $this->assertNull($this->fixture()->selectOne('select paid_through_date from tenants where id = ?', [$this->acme['tenant_id']])->paid_through_date);
    }

    public function test_PRM_4_store_list_shows_account_data_only(): void
    {
        $this->makeTenant('bravo');
        $this->grantSupport($this->acme, $this->owner);
        $this->fixture()->update("update tenants set paid_through_date = '2026-01-31' where slug = 'bravo'");

        $stores = collect($this->desk()->stores($this->supportStaff()))->keyBy('slug');
        $this->assertSame(['acme', 'bravo'], $stores->keys()->all());
        $this->assertSame(['slug', 'name', 'paid_through_date', 'billing', 'activity_summary', 'support_until', 'support_changes'], array_keys($stores['acme']));
        $this->assertNotNull($stores['acme']['support_until']);
        $this->assertFalse($stores['acme']['support_changes']);
        $this->assertSame(['2026-01-31', 'unpaid', null], [$stores['bravo']['paid_through_date'], $stores['bravo']['billing'], $stores['bravo']['support_until']]);
        $this->assertSame('paid', $stores['acme']['billing']);
    }

    public function test_PRM_4_super_admin_cannot_disable_themself(): void
    {
        $sana = $this->superAdmin();
        try {
            $this->desk()->disableStaff($sana, 'SANA@netrex.example ');
            $this->fail('A super admin disabled themself.');
        } catch (InvalidArgumentException) {
        }
        $this->assertNull($this->staffRow($sana->id)->disabled_at);
    }

    public function test_CAT_3_panel_links_and_records_the_staff_member(): void
    {
        $ali = $this->supportStaff();
        $product = $this->makeProduct();
        $this->fixture()->update('update products set concept_id = null where id = ?', [$product['product_id']]);
        $this->fixture()->insert(
            "insert into catalog_link_queue (kind, source, product_id, requested_at, due_at) values ('product', 'import', ?, ?, ?)",
            [$product['product_id'], Carbon::now(), Carbon::now()],
        );

        $this->assertCount(1, $this->desk()->queue($ali));
        $concept = $this->desk()->createConcept($ali, 'ibuprofen', '400mg', 'tablet');
        $this->desk()->link($ali, $product['product_id'], $concept);

        $this->assertSame($concept, $this->conceptOf($product['product_id']));
        $this->assertSame([], $this->desk()->queue($ali));
        $this->assertSame($ali->id, (int) $this->queueRows()[0]->linked_by_staff_user_id);
    }
}

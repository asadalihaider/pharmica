<?php

namespace Tests\Feature\Support;

use App\Filament\Netrex\Pages\AuditTrailPage;
use App\Filament\Netrex\Pages\CatalogFilesPage;
use App\Filament\Netrex\Pages\LinkingPage;
use App\Filament\Netrex\Pages\StaffPage;
use App\Filament\Netrex\Pages\StoresPage;
use App\Modules\Support\Models\Staff;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CatalogFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\NetrexFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 23: the Netrex panel's screens (PRM-4, AUD-1, CAT-1 to CAT-3; Q-255, Q-256; core-tables.md
 * section 19f "The Netrex panel").
 */
class NetrexScreensTest extends TestCase
{
    use AuditFixtures, CatalogFixtures, CostingFixtures, NetrexFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private int $owner;

    private Staff $sana;

    private Staff $ali;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->sana = $this->superAdmin();
        $this->ali = $this->supportStaff();
    }

    public function test_PRM_4_stores_screen_lists_and_changes_stores(): void
    {
        $this->onNetrex($this->sana, function () {
            Livewire::test(StoresPage::class)
                ->assertSee('Acme Pharmacy')
                ->callAction(TestAction::make('paidThrough')->table('acme'), ['date' => '2027-01-31'])->assertHasNoFormErrors()
                ->assertSee('31 Jan 2027') // the row shows it at once
                ->callAction(TestAction::make('activitySummary')->table('acme'), ['frequency' => 'daily'])->assertHasNoFormErrors()
                ->callAction('createStore', ['name' => 'City Care', 'slug' => 'city-care', 'branch_code' => 'B1', 'owner_email' => 'o@city.example', 'password' => 'Str0ng-owner-pass'])
                ->assertHasNoFormErrors()
                ->assertSee('City Care');
        });

        $acme = $this->tenantBySlug('acme');
        $this->assertSame(['2027-01-31', 'daily'], [$acme->paid_through_date, $acme->activity_summary]);
        $this->assertSame('City Care', $this->tenantBySlug('city-care')->name);

        // A taken or reserved slug is said on the screen, and nothing is created.
        $this->onNetrex($this->sana, fn () => Livewire::test(StoresPage::class)
            ->callAction('createStore', ['name' => 'X', 'slug' => 'netrex', 'branch_code' => 'B1', 'owner_email' => 'o@x.example', 'password' => 'Str0ng-owner-pass']));
        $this->assertStringContainsString('reserved', implode(' ', $this->notificationTexts()));
        $this->assertNull($this->tenantBySlug('netrex'));

        // The screen calls it the address, so its messages do too.
        $this->onNetrex($this->sana, fn () => Livewire::test(StoresPage::class)
            ->callAction('createStore', ['name' => 'X', 'slug' => 'acme', 'branch_code' => 'B1', 'owner_email' => 'o@x.example', 'password' => 'Str0ng-owner-pass']));
        $said = implode(' ', $this->notificationTexts());
        $this->assertStringContainsString("The address 'acme' is already taken.", $said);
        $this->assertStringNotContainsString('slug', $said);

        $this->onNetrex($this->sana, fn () => Livewire::test(StoresPage::class)
            ->callAction('createStore', ['name' => 'X', 'slug' => '-ab-', 'branch_code' => 'B1', 'owner_email' => 'o@x.example', 'password' => 'Str0ng-owner-pass'])
            ->assertHasFormErrors(['slug']));
        $this->assertNull($this->tenantBySlug('-ab-'));
    }

    public function test_PRM_4_support_sees_no_super_admin_screens_or_actions(): void
    {
        foreach (['/stores' => 200, '/linking' => 200, '/audit-trail' => 200, '/catalog-files' => 403, '/staff' => 403] as $path => $status) {
            $this->netrexGet($this->ali, $path)->assertStatus($status);
            $this->netrexGet($this->sana, $path)->assertOk();
        }

        $this->onNetrex($this->ali, fn () => Livewire::test(StoresPage::class)
            ->assertSee('Acme Pharmacy')
            ->assertActionHidden('createStore')
            ->assertActionHidden(TestAction::make('paidThrough')->table('acme'))
            ->assertActionHidden(TestAction::make('activitySummary')->table('acme')));
    }

    public function test_PRM_4_staff_screen_creates_disables_and_resets(): void
    {
        $this->onNetrex($this->sana, function () {
            Livewire::test(StaffPage::class)
                ->assertSee('ali@netrex.example')
                ->callAction('createStaff', ['name' => 'Bilal', 'email' => 'bilal@netrex.example', 'role' => 'support', 'password' => 'Pass-word-123'])
                ->assertHasNoFormErrors()
                ->callAction(TestAction::make('resetCode')->table((string) $this->ali->id))
                ->assertActionHidden(TestAction::make('disable')->table((string) $this->sana->id))
                ->callAction(TestAction::make('disable')->table((string) $this->ali->id));
        });

        $this->assertSame('support', $this->fixture()->selectOne("select role from staff_users where email = 'bilal@netrex.example'")->role);
        $this->assertNull($this->staffRow($this->ali->id)->app_code_secret);
        $this->assertNotNull($this->staffRow($this->ali->id)->disabled_at);
    }

    public function test_CAT_3_linking_screen_works_the_queue(): void
    {
        $product = $this->makeProduct('Brufen', linked: false);
        $this->activateProduct($this->acme, $product);
        $concept = $this->makeConcept('ibuprofen', '400mg');
        $row = fn (string $kind, ?int $productId, ?string $name) => (int) $this->fixture()->selectOne(
            'insert into catalog_link_queue (kind, source, product_id, name, requested_at, due_at) values (?, ?, ?, ?, now(), now()) returning id',
            [$kind, $kind === 'product' ? 'import' : 'sale', $productId, $name],
        )->id;
        $productRow = $row('product', $product['product_id'], null);
        $provisionalRow = $row('provisional', null, 'brufin tab');

        $this->onNetrex($this->ali, function () use ($product, $concept, $productRow, $provisionalRow) {
            Livewire::test(LinkingPage::class)
                ->assertSee('Brufen')->assertSee('brufin tab')
                ->callAction('unlinked', ['store' => 'acme'])
                ->callAction('createConcept', ['ingredients' => 'cetirizine', 'strength' => '10mg', 'form' => 'tablet'])->assertHasNoFormErrors()
                ->callAction(TestAction::make('linkProvisional')->table((string) $provisionalRow), ['product_id' => $product['product_id']])->assertHasNoFormErrors()
                ->assertDontSee('brufin tab') // gone at once, without a reload
                ->callAction(TestAction::make('link')->table((string) $productRow), ['concept_id' => $concept])->assertHasNoFormErrors()
                ->assertDontSee('brufin tab');
        });

        $this->assertStringContainsString('1 active product not linked', implode(' ', $this->notificationTexts()));
        $this->assertSame($concept, $this->conceptOf($product['product_id']));
        $this->assertNotNull($this->fixture()->selectOne("select 1 as x from concepts where ingredients = 'cetirizine'"));
        foreach ($this->queueRows() as $closed) {
            $this->assertSame([$product['product_id'], $this->ali->id], [(int) $closed->product_id, (int) $closed->linked_by_staff_user_id]);
        }
    }

    public function test_CAT_2_worksheet_downloads_and_imports(): void
    {
        Storage::fake('tmp-for-tests');
        $concept = $this->makeConcept();

        $this->onNetrex($this->sana, function () use ($concept) {
            $page = Livewire::test(CatalogFilesPage::class)
                ->callAction('downloadWorksheet', ['rule_version' => 'PB_DR_2007', 'all' => false])
                ->assertFileDownloaded();
            $csv = base64_decode($page->effects['download']['content']);
            $this->assertStringContainsString("PB_DR_2007,{$concept},paracetamol", $csv);

            $filled = str_replace(',,,,,,', ',,yes,none,no,none,no', $csv, $rows);
            $this->assertSame(1, $rows, 'one blank row to fill');
            $page->callAction('importWorksheet', [
                'file' => UploadedFile::fake()->createWithContent('worksheet.csv', $filled),
                'verified_by' => 'Dr Q, 1234', 'verified_on' => '2026-12-22',
            ])->assertHasNoFormErrors();
        });

        $row = $this->fixture()->selectOne('select * from concept_classifications where concept_id = ?', [$concept]);
        $this->assertNotNull($row, implode(' ', $this->notificationTexts()));
        $this->assertSame('Dr Q, 1234', $row->verified_by);
    }

    public function test_CAT_1_catalog_file_imports(): void
    {
        Storage::fake('tmp-for-tests');
        $csv = "gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa\n8964000000017,Panadol 500mg,GSK,,10,1000,800\nbad line\n";

        $this->onNetrex($this->sana, fn () => Livewire::test(CatalogFilesPage::class)
            ->callAction('importCatalog', ['file' => UploadedFile::fake()->createWithContent('catalog.csv', $csv)])->assertHasNoFormErrors());

        $this->assertNotNull($this->fixture()->selectOne("select 1 as x from packs where gtin like '%8964000000017'"));
        $this->assertStringContainsString('line 3', implode(' ', $this->notificationTexts()));
    }

    public function test_AUD_1_trail_only_under_an_active_grant_and_each_reading_logged(): void
    {
        $views = fn () => $this->auditEvents($this->acme, 'audit.view');
        $show = fn () => $this->onNetrex($this->ali, fn () => Livewire::test(AuditTrailPage::class)
            ->fillForm(['store' => 'acme', 'action' => ''])->call('show'));

        $show()->assertDontSee('support.grant');
        $this->assertStringContainsString('no active support grant', implode(' ', $this->notificationTexts()));
        $this->assertCount(0, $views());

        $grant = $this->grantSupport($this->acme, $this->owner);
        $page = $show()->assertSee('support.grant');
        $this->assertCount(1, $views());
        $this->assertSame($this->ali->id, (int) $views()[0]->staff_user_id);

        // Once the grant ends, nothing more is read, and what was shown goes.
        $this->fixture()->update('update support_grants set ended_at = now(), ended_by_user_id = ? where id = ?', [$this->owner, $grant]);
        $this->onNetrex($this->ali, fn () => $page->call('show'))->assertDontSee('support.grant');
        $this->assertCount(1, $views());
    }
}

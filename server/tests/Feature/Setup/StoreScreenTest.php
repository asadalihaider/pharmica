<?php

namespace Tests\Feature\Setup;

use App\Filament\Pages\StoreSettings;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TaxProfiles;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;
use Throwable;

/**
 * The owner's store screen in the Filament admin panel: the tax profile (STK-3, D10, TEN-2;
 * core-tables.md tenants and supplier_invoices.tax_profile; Q-094, Q-110). Page and field names:
 * StoreSetupFixtures.
 *
 * Slice 9 (PRM-2, Q-127): the store's bill discount limit `max_discount_percent` on the same
 * screen, a whole percent from 0 to 100, default 0, set by the owner only, and sent to devices in
 * GET /sync/state as `max_discount_percent` (an integer) on every response, full or incremental,
 * so a counter refuses a bill discount above it offline. Read here only through the screen and
 * /sync/state.
 *
 * Q-146 (owner, 2026-12-14): the store's name `tenants.name` (text, not null) is a form field
 * `name` on the same screen, owner only (column UPDATE for the application role); an empty name
 * is refused. GET /sync/state sends it at the top level as `store_name` on every response, full or
 * incremental. TestCase::makeTenant names a store storeNameFor($slug) ("Acme Pharmacy").
 */
class StoreScreenTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use SalesFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private int $owner;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    private function taxProfile(array $tenant): string
    {
        return $this->fixture()->selectOne('select tax_profile from tenants where id = ?', [$tenant['tenant_id']])->tax_profile;
    }

    public function test_STK_3_owner_changes_tax_profile_on_store_screen(): void
    {
        $bravo = $this->makeTenant('bravo');
        $supplier = $this->makeSupplier($this->acme);
        $tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $tablet['product_id'], 9000, 20);
        $this->counted($this->acme, $tablet['product_id'], 40, 16000);
        // E1's line: 5 boxes at Rs 90.00, bonus 1 box, discount 2,250, further tax 427.
        $line = fn () => $this->invoiceLine($tablet, billedPacks: 5, ratePaisa: 9000, bonusPacks: 1, discountPaisa: 2250, taxPaisa: 427);

        // Unregistered (the default): the tax is cost, no INPUT_TAX (E1).
        $before = $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [$line()], number: 'INV-1'));
        $this->assertSame([], $this->factCategories($before));

        // Not a profile: refused, nothing changes.
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->fillForm(['tax_profile' => 'vat'])
            ->call('save')
            ->assertHasFormErrors(['tax_profile']));
        $this->assertSame('unregistered', $this->taxProfile($this->acme));

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->fillForm(['tax_profile' => 'registered'])
            ->call('save')
            ->assertHasNoFormErrors());

        $this->assertSame('registered', $this->taxProfile($this->acme));
        $this->assertSame('unregistered', $this->taxProfile($bravo), 'only the owner\'s own store');

        // Invoices posted afterwards use the registered profile (E2); the earlier one keeps its own.
        $after = $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [$line()], number: 'INV-2'));
        $this->assertSame([427], $this->factAmounts($after, 'INPUT_TAX'));
        $this->assertSame('registered', $this->fixture()->selectOne('select tax_profile from supplier_invoices where document_id = ?', [$after])->tax_profile);
        $this->assertSame('unregistered', $this->fixture()->selectOne('select tax_profile from supplier_invoices where document_id = ?', [$before])->tax_profile);
        $this->assertSame([], $this->factCategories($before));

        // And back again.
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->assertFormSet(['tax_profile' => 'registered'])
            ->fillForm(['tax_profile' => 'unregistered'])
            ->call('save')
            ->assertHasNoFormErrors());
        $this->assertSame('unregistered', $this->taxProfile($this->acme));
    }

    public function test_TEN_2_only_owner_opens_store_screen(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        $qp = $this->makeUser($this->acme, 'qp');

        foreach ([[$this->owner, 200], [$this->manager, 403], [$cashier, 403], [$qp, 403]] as [$userId, $status]) {
            $this->assertSame($status, $this->statusFor($this->acme, $userId, '/admin/store-settings'), "user {$userId}");
        }

        // The page itself refuses a manager, and so does the service behind it.
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(StoreSettings::class)->assertForbidden());
        try {
            $this->asUser($this->acme, $this->manager, fn (User $by) => app(TaxProfiles::class)->set('registered', $by));
            $this->fail('a manager changed the tax profile');
        } catch (AuthorizationException) {
        }

        $this->assertSame('unregistered', $this->taxProfile($this->acme));
    }

    /** Fills the store screen as the user and saves it. */
    private function saveStoreScreen(array $tenant, int $userId, array $data): Testable
    {
        return $this->onPanel($tenant, $userId, fn () => Livewire::test(StoreSettings::class)
            ->fillForm($data)
            ->call('save'));
    }

    /** The limit as the owner's store screen shows it: a whole number, never empty. */
    private function assertScreenShowsLimit(array $tenant, int $ownerId, int $percent): void
    {
        $shown = $this->onPanel($tenant, $ownerId, fn () => Livewire::test(StoreSettings::class)
            ->get('data.max_discount_percent'));
        $this->assertTrue(is_numeric($shown), 'the store screen shows the limit, got '.var_export($shown, true));
        $this->assertSame((string) $percent, (string) $shown);
    }

    public function test_PRM_2_max_discount_percent_defaults_to_zero(): void
    {
        // A new store: no discount is allowed on the counter until the owner sets a limit.
        $this->assertScreenShowsLimit($this->acme, $this->owner, 0);

        $device = $this->makeDevice($this->acme, 'W1');
        $state = $this->state($device)->assertOk();
        $this->assertSame(0, $state->json('max_discount_percent'));

        // Saving the screen without touching the limit keeps it at 0.
        $this->saveStoreScreen($this->acme, $this->owner, ['tax_profile' => 'unregistered'])
            ->assertHasNoFormErrors();
        $this->assertScreenShowsLimit($this->acme, $this->owner, 0);
    }

    public function test_PRM_2_owner_sets_max_discount_percent_on_store_screen(): void
    {
        $bravo = $this->makeTenant('bravo');
        $bravoOwner = $this->makeUser($bravo, 'owner');

        $this->saveStoreScreen($this->acme, $this->owner, ['max_discount_percent' => 15])
            ->assertHasNoFormErrors();
        $this->assertScreenShowsLimit($this->acme, $this->owner, 15);
        $this->assertScreenShowsLimit($bravo, $bravoOwner, 0);
        $this->assertSame('unregistered', $this->taxProfile($this->acme), 'the tax profile is unchanged');

        // A whole percent from 0 to 100: anything else is refused and nothing changes.
        foreach ([-1, 101, '12.5', 'ten', ''] as $bad) {
            $this->saveStoreScreen($this->acme, $this->owner, ['max_discount_percent' => $bad])
                ->assertHasFormErrors(['max_discount_percent']);
            $this->assertScreenShowsLimit($this->acme, $this->owner, 15);
        }

        // Both ends of the range are accepted.
        foreach ([100, 0] as $edge) {
            $this->saveStoreScreen($this->acme, $this->owner, ['max_discount_percent' => $edge])
                ->assertHasNoFormErrors();
            $this->assertScreenShowsLimit($this->acme, $this->owner, $edge);
        }
        $this->assertScreenShowsLimit($bravo, $bravoOwner, 0);
    }

    public function test_PRM_2_manager_cannot_change_max_discount_percent(): void
    {
        $this->saveStoreScreen($this->acme, $this->owner, ['max_discount_percent' => 5])
            ->assertHasNoFormErrors();

        // The page refuses a manager, opened or posted.
        $this->assertSame(403, $this->statusFor($this->acme, $this->manager, '/admin/store-settings'));
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(StoreSettings::class)->assertForbidden());
        try {
            $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(StoreSettings::class)
                ->set('data.max_discount_percent', 50)
                ->call('save'));
        } catch (Throwable) {
            // Refused in any way is fine; what matters is that the limit did not change.
        }

        $this->assertScreenShowsLimit($this->acme, $this->owner, 5);
        $device = $this->makeDevice($this->acme, 'W1');
        $this->assertSame(5, $this->state($device)->assertOk()->json('max_discount_percent'));
    }

    public function test_PRM_2_sync_state_sends_max_discount_percent(): void
    {
        $bravo = $this->makeTenant('bravo');
        $device = $this->makeDevice($this->acme, 'W1');
        $bravoDevice = $this->makeDevice($bravo, 'W1');

        $before = $this->state($device)->assertOk();
        $this->assertSame(0, $before->json('max_discount_percent'));

        $this->saveStoreScreen($this->acme, $this->owner, ['max_discount_percent' => 12])
            ->assertHasNoFormErrors();

        // Full state and an incremental pull both carry the store's current limit.
        $full = $this->state($device)->assertOk();
        $this->assertTrue($full->json('full'));
        $this->assertSame(12, $full->json('max_discount_percent'));

        $incremental = $this->state($device, $before->json('cursor'))->assertOk();
        $this->assertFalse($incremental->json('full'));
        $this->assertSame(12, $incremental->json('max_discount_percent'));

        $unchanged = $this->state($device, $incremental->json('cursor'))->assertOk();
        $this->assertSame(12, $unchanged->json('max_discount_percent'), 'sent even when nothing changed');

        // Another store's devices get their own store's limit.
        $this->assertSame(0, $this->state($bravoDevice)->assertOk()->json('max_discount_percent'));
    }

    private function storeName(array $tenant): string
    {
        return $this->fixture()->selectOne('select name from tenants where id = ?', [$tenant['tenant_id']])->name;
    }

    public function test_TEN_2_owner_changes_store_name_on_store_screen(): void
    {
        $bravo = $this->makeTenant('bravo');

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->assertFormSet(['name' => 'Acme Pharmacy'])
            ->fillForm(['name' => 'Acme Pharmacy Gulberg'])
            ->call('save')
            ->assertHasNoFormErrors());
        $this->assertSame('Acme Pharmacy Gulberg', $this->storeName($this->acme));
        $this->assertSame('Bravo Pharmacy', $this->storeName($bravo), 'only the owner\'s own store');

        // An empty name is refused.
        $this->saveStoreScreen($this->acme, $this->owner, ['name' => ''])
            ->assertHasFormErrors(['name']);
        $this->assertSame('Acme Pharmacy Gulberg', $this->storeName($this->acme));

        // A manager cannot change it.
        $this->assertSame(403, $this->statusFor($this->acme, $this->manager, '/admin/store-settings'));
        try {
            $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(StoreSettings::class)
                ->set('data.name', 'Managers Pharmacy')
                ->call('save'));
        } catch (Throwable) {
            // Refused in any way is fine; the name must not change.
        }
        $this->assertSame('Acme Pharmacy Gulberg', $this->storeName($this->acme));
    }

    public function test_SYN_5_sync_state_sends_store_name(): void
    {
        $bravo = $this->makeTenant('bravo');
        $device = $this->makeDevice($this->acme, 'W1');

        $full = $this->state($device)->assertOk();
        $this->assertSame('Acme Pharmacy', $full->json('store_name'));

        $this->saveStoreScreen($this->acme, $this->owner, ['name' => 'Acme Pharmacy Gulberg'])
            ->assertHasNoFormErrors();
        $incremental = $this->state($device, $full->json('cursor'))->assertOk();
        $this->assertFalse($incremental->json('full'));
        $this->assertSame('Acme Pharmacy Gulberg', $incremental->json('store_name'));
        $this->assertSame('Acme Pharmacy Gulberg', $this->state($device, $incremental->json('cursor'))->assertOk()->json('store_name'), 'sent even when nothing changed');

        // Another store's devices get their own store's name.
        $this->assertSame('Bravo Pharmacy', $this->state($this->makeDevice($bravo, 'W1'))->assertOk()->json('store_name'));
    }
}

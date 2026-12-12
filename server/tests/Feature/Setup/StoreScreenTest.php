<?php

namespace Tests\Feature\Setup;

use App\Filament\Pages\StoreSettings;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TaxProfiles;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * The owner's store screen in the Filament admin panel: the tax profile only (STK-3, D10, TEN-2;
 * core-tables.md tenants and supplier_invoices.tax_profile; Q-094, Q-110). Page and field names:
 * StoreSetupFixtures.
 */
class StoreScreenTest extends TestCase
{
    use CostingFixtures;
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
}

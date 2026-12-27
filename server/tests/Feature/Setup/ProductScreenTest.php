<?php

namespace Tests\Feature\Setup;

use App\Filament\Pages\StoreSettings;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * The products screen in the Filament admin panel (search the catalog, activate with a trade price
 * for a chosen pack; STK-7, Q-114), and the refusal of every setup screen to cashiers and QPs
 * (TEN-2, Q-110 to Q-114). Resource, page, field and action names: StoreSetupFixtures.
 */
class ProductScreenTest extends TestCase
{
    use CostingFixtures;
    use SalesFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    public function test_STK_7_product_screen_activates_with_trade_price(): void
    {
        $augmentin = $this->makeProduct('Augmentin 625mg', 10, 3000);
        $this->setGtin($augmentin['pack_id'], self::gtin13('896000200010'));
        $box = $this->addPack($augmentin['product_id'], 100, 30000, self::gtin13('896000200100'));
        $brufen = $this->makeProduct('Brufen 400mg', 30, 9000);
        $this->setGtin($brufen['pack_id'], self::gtin13('896000300030'));
        $suspense = $this->suspenseProductId();

        // Search by brand name and by GTIN; the suspense product is not offered.
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListProducts::class)
            ->assertCanNotSeeTableRecords([$suspense])
            ->searchTable('Augmentin')
            ->assertCanSeeTableRecords([$augmentin['product_id']])
            ->assertCanNotSeeTableRecords([$brufen['product_id']])
            ->searchTable(self::gtin13('896000300030'))
            ->assertCanSeeTableRecords([$brufen['product_id']])
            ->assertCanNotSeeTableRecords([$augmentin['product_id']]));

        // No trade price, or a pack of another product: refused, nothing activated (STK-7).
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListProducts::class)
            ->callTableAction('activate', $brufen['product_id'], data: ['pack_id' => $brufen['pack_id'], 'trade_price' => null])
            ->assertHasTableActionErrors(['trade_price']));
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListProducts::class)
            ->callTableAction('activate', $brufen['product_id'], data: ['pack_id' => $box, 'trade_price' => '70']));
        $this->assertSame(0, $this->fixture()->table('tenant_products')->count());

        // The box of 100 at Rs 520.00 (Q-114).
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListProducts::class)
            ->callTableAction('activate', $augmentin['product_id'], data: ['pack_id' => $box, 'trade_price' => '520.00'])
            ->assertHasNoTableActionErrors()
            ->assertSee('active, trade price Rs 520.00 for 100 units'));

        $rows = $this->activationsOf($augmentin['product_id']);
        $this->assertCount(1, $rows);
        $this->assertSame(
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 52000, 100],
            [$rows[0]->tenant_id, $rows[0]->legal_entity_id, $rows[0]->branch_id, $rows[0]->trade_price_paisa, $rows[0]->trade_price_units],
        );
        $this->assertNotNull($rows[0]->activated_at);
        $this->assertSame([], $this->activationsOf($brufen['product_id']));
    }

    public function test_STK_7_cashier_cannot_open_setup_screens(): void
    {
        $owner = $this->makeUser($this->acme, 'owner');
        $cashier = $this->makeUser($this->acme, 'cashier');
        $qp = $this->makeUser($this->acme, 'qp');

        // path => [owner, manager, cashier, qp]
        $expected = [
            '/admin/store-settings' => [200, 403, 403, 403],
            '/admin/users' => [200, 200, 403, 403],
            '/admin/users/create' => [200, 403, 403, 403],
            "/admin/users/{$cashier}/edit" => [200, 403, 403, 403],
            '/admin/devices' => [200, 200, 403, 403],
            '/admin/products' => [200, 200, 403, 403],
        ];
        foreach ($expected as $path => $statuses) {
            foreach ([$owner, $this->manager, $cashier, $qp] as $i => $userId) {
                $this->assertSame($statuses[$i], $this->statusFor($this->acme, $userId, $path), "{$path} for user {$userId}");
            }
        }

        // The pages themselves refuse a cashier and a QP, not only the menu.
        foreach ([$cashier, $qp] as $userId) {
            foreach ([StoreSettings::class, ListUsers::class, CreateUser::class, ListDevices::class, ListProducts::class] as $page) {
                $this->onPanel($this->acme, $userId, fn () => Livewire::test($page)->assertForbidden());
            }
        }

        $this->assertSame(0, $this->fixture()->table('tenant_products')->count());
        $this->assertSame(0, $this->fixture()->table('enrolment_codes')->count());
    }
}

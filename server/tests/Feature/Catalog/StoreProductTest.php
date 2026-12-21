<?php

namespace Tests\Feature\Catalog;

use App\Filament\Resources\QuickReceives\Pages\CreateQuickReceive;
use App\Filament\Resources\SupplierInvoices\Pages\CreateSupplierInvoice;
use App\Modules\Catalog\StoreProducts;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;
use Tests\Support\CatalogFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;
use Throwable;

/**
 * Slice 18: a new product at purchase entry (CAT-3; Q-212; core-tables.md section 19h
 * `add_store_product`). The supplier invoice and quick-receive create pages have a header action
 * `newProduct` with data `brand_name`, `manufacturer`, `pack_units`, `pack_name` (optional), `gtin`
 * (optional) and `reference_mrp_paisa`, through `App\Modules\Catalog\StoreProducts::add(array $data, User $user)`,
 * owners and managers only. The
 * Products page (/admin/products) shows "Not yet linked" on unlinked products and "N active products
 * not yet linked" (Q-216).
 */
class StoreProductTest extends TestCase
{
    use CatalogFixtures, CostingFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    private function onReceivingPanel(int $userId, \Closure $test): void
    {
        $restoreRepeater = Repeater::fake();

        try {
            $this->asUser($this->acme, $userId, function (User $user) use ($test) {
                $this->actingAs($user);
                Filament::setCurrentPanel('admin');
                $test();
            });
        } finally {
            $restoreRepeater();
        }
    }

    private static function newProduct(string $brand, ?string $gtin = null): array
    {
        return [
            'brand_name' => $brand,
            'manufacturer' => 'Getz Pharma',
            'pack_units' => 14,
            'pack_name' => 'Strip',
            'gtin' => $gtin,
            'reference_mrp_paisa' => 45000,
        ];
    }

    public function test_CAT_3_purchase_entry_adds_unlinked_product_to_catalog_and_queue(): void
    {
        $gtin = self::gtin13('896000300001');

        foreach ([[CreateSupplierInvoice::class, 'Risek 20mg', $gtin], [CreateQuickReceive::class, 'Risek 40mg', null]] as [$page, $brand, $code]) {
            $this->onReceivingPanel($this->manager, fn () => Livewire::test($page)
                ->callAction('newProduct', data: self::newProduct($brand, $code))
                ->assertHasNoActionErrors()
                ->assertNotified());

            $product = $this->fixture()->selectOne('select * from products where brand_name = ?', [$brand]);
            $this->assertNotNull($product, "{$brand} added from {$page}");
            $this->assertSame(['Getz Pharma', null, null, false], [$product->manufacturer, $product->registration_number, $product->concept_id, $product->is_suspense]);
            $pack = $this->fixture()->selectOne('select * from packs where product_id = ?', [$product->id]);
            $this->assertSame([$code, 14, 1, 45000, null, 'Strip'], [$pack->gtin, $pack->pack_units, $pack->conversion_version, $pack->reference_mrp_paisa, $pack->catalog_trade_price_paisa, $pack->pack_name]);
            $row = $this->fixture()->selectOne('select * from catalog_link_queue where product_id = ?', [$product->id]);
            $this->assertSame(
                ['product', 'purchase_entry', $this->acme['tenant_id'], $this->acme['branch_id'], $this->manager, null],
                [$row->kind, $row->source, (int) $row->requested_tenant_id, (int) $row->requested_branch_id, (int) $row->requested_user_id, $row->linked_at],
            );
        }
    }

    public function test_CAT_3_purchase_entry_refuses_gtin_already_in_catalog(): void
    {
        $gtin = self::gtin13('896000300002');
        $existing = $this->makeProduct('Augmentin 625mg');
        $this->setGtin($existing['pack_id'], $gtin);

        $this->onReceivingPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->callAction('newProduct', data: self::newProduct('Augmentin copy', $gtin))
            ->assertHasActionErrors(['gtin']));

        $this->assertNull($this->fixture()->selectOne("select id from products where brand_name = 'Augmentin copy'"));
        $this->assertSame([], $this->queueRows());
    }

    public function test_CAT_3_new_product_received_on_the_invoice_line(): void
    {
        $supplier = $this->makeSupplier($this->acme);
        $this->onReceivingPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->callAction('newProduct', data: self::newProduct('Risek 20mg'))
            ->assertHasNoActionErrors());
        $product = $this->fixture()->selectOne("select p.id, k.id as pack_id from products p join packs k on k.product_id = p.id where brand_name = 'Risek 20mg'");

        $this->onReceivingPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->fillForm([
                'supplier_id' => $supplier,
                'invoice_number' => 'INV-2001',
                'invoice_date' => '2026-12-21',
                'reissue_confirmed' => false,
                'lines' => [[
                    'product_id' => $product->id,
                    'pack_id' => $product->pack_id,
                    'billed_packs' => 3,
                    'bonus_packs' => 0,
                    'rate_paisa' => 38000,
                    'discount_paisa' => 0,
                    'tax_paisa' => 0,
                    'quick_receive_line_id' => null,
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors());

        $this->assertSame(42, $this->balance($this->acme, (int) $product->id), 'three strips of 14 received');
    }

    public function test_CAT_3_cashier_cannot_add_new_product(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');

        $refused = $this->asUser($this->acme, $cashier, function (User $user) {
            try {
                app(StoreProducts::class)->add(self::newProduct('Sneaky'), $user);

                return false;
            } catch (Throwable) {
                return true;
            }
        });

        $this->assertTrue($refused);
        $this->assertNull($this->fixture()->selectOne("select id from products where brand_name = 'Sneaky'"));
        $this->assertSame([], $this->queueRows());
    }

    public function test_CAT_3_products_page_shows_not_yet_linked_count(): void
    {
        $owner = $this->makeUser($this->acme, 'owner');
        foreach (['Unlinked One', 'Unlinked Two'] as $name) {
            $this->activateProduct($this->acme, $this->makeProduct($name, linked: false));
        }
        $this->activateProduct($this->acme, $this->makeProduct('Linked One'));
        $this->makeProduct('Unlinked Inactive', linked: false);

        $text = $this->pageText($this->acme, $owner, '/admin/products');

        $this->assertStringContainsString('2 active products not yet linked', $text);
        $this->assertStringContainsString('Not yet linked', $text);
    }
}

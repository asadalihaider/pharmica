<?php

namespace Tests\Feature\Setup;

use App\Modules\Stock\Exceptions\ActivationRefused;
use App\Modules\Stock\ProductActivation;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Activating catalog products in a branch with a trade price for a chosen pack, one by one or from
 * the store's CSV of GTIN and trade price (STK-7; core-tables.md tenant_products; Q-093, Q-113,
 * Q-114). Service API: StoreSetupFixtures.
 */
class ProductActivationTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private int $manager;

    /** Augmentin: a strip of 10 and a box of 100, each with a GTIN. */
    private array $augmentin;

    private int $augmentinBox;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->augmentin = $this->makeProduct('Augmentin 625mg', 10, 3000);
        $this->setGtin($this->augmentin['pack_id'], self::gtin13('896000200010'));
        $this->augmentinBox = $this->addPack($this->augmentin['product_id'], 100, 30000, self::gtin13('896000200100'));
        $this->brufen = $this->makeProduct('Brufen 400mg', 30, 9000);
        $this->setGtin($this->brufen['pack_id'], self::gtin13('896000300030'));
    }

    private function activateAs(array $tenant, int $userId, int $productId, int $packId, ?int $tradePrice): void
    {
        $this->asUser($tenant, $userId, fn (User $user) => app(ProductActivation::class)->activate($productId, $packId, $tradePrice, $user));
    }

    /** Runs the activation and returns the refusal reason, or 'unauthorized'; fails if it was accepted. */
    private function refusal(int $userId, int $productId, int $packId, ?int $tradePrice): string
    {
        try {
            $this->activateAs($this->acme, $userId, $productId, $packId, $tradePrice);
        } catch (ActivationRefused $e) {
            return $e->reason;
        } catch (AuthorizationException) {
            return 'unauthorized';
        }
        $this->fail('the activation was accepted');
    }

    /** @return list<array{0: int, 1: int, 2: int, 3: int, 4: int, 5: bool}> [tenant, legal entity, branch, trade price, units, activated] */
    private function activationRows(int $productId): array
    {
        return array_map(fn ($r) => [
            (int) $r->tenant_id, (int) $r->legal_entity_id, (int) $r->branch_id,
            $r->trade_price_paisa === null ? null : (int) $r->trade_price_paisa,
            $r->trade_price_units === null ? null : (int) $r->trade_price_units,
            $r->activated_at !== null,
        ], $this->activationsOf($productId));
    }

    public function test_STK_7_activation_requires_trade_price_for_chosen_pack(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        $qp = $this->makeUser($this->acme, 'qp');

        $this->assertSame('trade_price_required', $this->refusal($this->manager, $this->augmentin['product_id'], $this->augmentinBox, null));
        $this->assertSame('trade_price_required', $this->refusal($this->manager, $this->augmentin['product_id'], $this->augmentinBox, -1));
        $this->assertSame('pack_not_of_product', $this->refusal($this->manager, $this->augmentin['product_id'], $this->brufen['pack_id'], 52000));
        $this->assertSame('unknown_product', $this->refusal($this->manager, 999_999, $this->augmentinBox, 52000));
        $this->assertSame('unauthorized', $this->refusal($cashier, $this->augmentin['product_id'], $this->augmentinBox, 52000));
        $this->assertSame('unauthorized', $this->refusal($qp, $this->augmentin['product_id'], $this->augmentinBox, 52000));
        $this->assertSame(0, $this->fixture()->table('tenant_products')->count(), 'nothing written by a refusal');

        // The trade price is for the chosen pack: the box of 100 (Q-114).
        $this->activateAs($this->acme, $this->manager, $this->augmentin['product_id'], $this->augmentinBox, 52000);

        $this->assertSame(
            [[$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 52000, 100, true]],
            $this->activationRows($this->augmentin['product_id']),
        );

        // The owner activates with the strip of 10; a manager of another branch activates only there.
        $owner = $this->makeUser($this->acme, 'owner');
        $this->activateAs($this->acme, $owner, $this->brufen['product_id'], $this->brufen['pack_id'], 7000);
        $b2 = $this->makeBranch($this->acme, 'B2');
        $b2Manager = $this->makeUser($b2, 'manager', 'manager2@acme.example');
        $this->activateAs($b2, $b2Manager, $this->augmentin['product_id'], $this->augmentin['pack_id'], 5300);

        $this->assertSame([[$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 7000, 30, true]], $this->activationRows($this->brufen['product_id']));
        $this->assertSame([
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 52000, 100, true],
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $b2['branch_id'], 5300, 10, true],
        ], $this->activationRows($this->augmentin['product_id']));

        // Another tenant is untouched by any of it.
        $bravo = $this->makeTenant('bravo');
        $this->assertSame(0, $this->fixture()->table('tenant_products')->where('tenant_id', $bravo['tenant_id'])->count());
    }

    public function test_STK_7_activation_csv_activates_by_gtin_and_reports_unknown(): void
    {
        $csv = implode("\n", [
            'gtin,trade_price_rs',                     // 1 (rupees, Q-264)
            self::gtin13('896000200100').',520',       // 2 Augmentin box of 100
            self::gtin13('896000300030').',70.00',     // 3 Brufen pack of 30
            self::gtin13('896000999999').',1000',      // 4 not in the catalog
            self::gtin13('896000200010').',',          // 5 Augmentin strip, no trade price
            self::gtin13('896000200010').',2,975',     // 6 a comma in the price: one column too many
            self::gtin13('896000200010').',12.345',    // 7 not an amount in rupees
        ])."\n";

        // Only an owner or manager may activate.
        $cashier = $this->makeUser($this->acme, 'cashier');
        try {
            $this->asUser($this->acme, $cashier, fn (User $user) => app(ProductActivation::class)->activateCsv($csv, $user));
            $this->fail('a cashier activated products');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $this->fixture()->table('tenant_products')->count());

        $result = $this->asUser($this->acme, $this->manager, fn (User $user) => app(ProductActivation::class)->activateCsv($csv, $user));

        $this->assertSame(2, $result->activated);
        $rejected = $result->rejected;
        ksort($rejected);
        $this->assertSame([4 => 'unknown_gtin', 5 => 'trade_price_required', 6 => 'too_many_columns', 7 => 'trade_price_required'], $rejected);

        // Each line's GTIN names the pack the trade price is for (Q-113, Q-114).
        $this->assertSame(
            [[$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 52000, 100, true]],
            $this->activationRows($this->augmentin['product_id']),
        );
        $this->assertSame(
            [[$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 7000, 30, true]],
            $this->activationRows($this->brufen['product_id']),
        );
        $this->assertSame(2, $this->fixture()->table('tenant_products')->count());
    }

    public function test_STK_7_activation_csv_in_paisa_is_refused(): void
    {
        // A file made before prices were in rupees (Q-264): read as rupees it would be 100 times too much.
        $csv = "gtin,trade_price_paisa\n".self::gtin13('896000200100').",52000\n";
        try {
            $this->asUser($this->acme, $this->manager, fn (User $user) => app(ProductActivation::class)->activateCsv($csv, $user));
            $this->fail('a file in paisa was read');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('gtin,trade_price_rs', $e->getMessage());
            $this->assertStringContainsString('rupees', $e->getMessage());
        }
        $this->assertSame(0, $this->fixture()->table('tenant_products')->count());
    }

    public function test_STK_7_product_received_on_invoice_can_be_activated(): void
    {
        // Brufen is received on an invoice before it is activated: its tenant_products row is created
        // with activated_at null (Q-093, Q-121).
        $supplier = $this->makeSupplier($this->acme);
        $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [$this->invoiceLine($this->brufen, 2, 6000)]));
        $before = $this->activationsOf($this->brufen['product_id']);
        $this->assertCount(1, $before, 'the invoice created the row');
        $this->assertNull($before[0]->activated_at, 'not yet activated');

        // Activating it with a trade price for a chosen pack: a box of 300 added to the catalog.
        $box = $this->addPack($this->brufen['product_id'], 300, 90000, self::gtin13('896000300300'));
        $this->activateAs($this->acme, $this->manager, $this->brufen['product_id'], $box, 64000);

        $this->assertSame(
            [[$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 64000, 300, true]],
            $this->activationRows($this->brufen['product_id']),
            'the same row, now activated with the price for the chosen pack',
        );

        // Refusals still apply to such a row and leave it inactive.
        $this->augmentinInvoiced($supplier);
        $this->assertSame('trade_price_required', $this->refusal($this->manager, $this->augmentin['product_id'], $this->augmentinBox, null));
        $this->assertNull($this->activationsOf($this->augmentin['product_id'])[0]->activated_at);
    }

    private function augmentinInvoiced(int $supplier): void
    {
        $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [$this->invoiceLine($this->augmentin, 1, 2800)], number: 'INV-2'));
        $this->assertNull($this->activationsOf($this->augmentin['product_id'])[0]->activated_at);
    }
}

<?php

namespace Tests\Feature\Setup;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Modules\Stock\CounterProducts;
use App\Modules\Tenancy\Models\User;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 9, added round (CAT-1; Q-136, owner 2026-12-14): the counter's product panel.
 *
 * - GET /sync/state sends on each ProductItem the concept's dosage `form` (null for a product with
 *   no concept) and `pinned_at` (sync-api.yaml ProductItem; date-time, null when not pinned), the
 *   device's own branch's `tenant_products.pinned_at` (core-tables.md). A product is re-sent in an
 *   incremental pull when its `pinned_at` for the device's branch changes.
 * - An owner or manager turns "Show on counter" on and off per product for their own branch
 *   (branch from the acting user, TEN-3), any number of products, first come first served. On sets
 *   `pinned_at` to the time it was turned on; off clears it. A product with no `tenant_products`
 *   row in the branch can be pinned: the row is inserted (not activated: `activated_at` stays null,
 *   STK-7 needs a trade price). Pinning never changes activation or the trade price.
 *
 * Back-office surface chosen for these tests (it fits the existing products screen and
 * ProductActivation; StoreSetupFixtures documents the rest of that screen):
 *
 * - On `App\Filament\Resources\Products\ProductResource`'s list page
 *   `App\Filament\Resources\Products\Pages\ListProducts`, two record actions with no form:
 *   `showOnCounter` (turns it on) and `hideFromCounter` (turns it off), keyed by `products.id`.
 * - The plain service behind them, `App\Modules\Stock\CounterProducts`, inside the caller's tenant
 *   transaction (tests call it through asUser):
 *   - `pin(int $productId, User $by): void`
 *   - `unpin(int $productId, User $by): void`
 *   Owner or manager only; any other role gets `Illuminate\Auth\Access\AuthorizationException`
 *   and nothing is written.
 */
class CounterProductsTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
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

    private function makeConcept(string $form): int
    {
        return $this->fixture()->selectOne(
            "insert into concepts (ingredients, strength, form) values ('paracetamol', '500mg', ?) returning id",
            [$form],
        )->id;
    }

    /** @return array<int, array<string, mixed>> the state's ProductItems by product ID */
    private function productsIn(TestResponse $response): array
    {
        return collect($response->json('changes.products'))->keyBy('id')->all();
    }

    /** The ProductItem's pinned_at as an instant, or null; fails unless the field is sent. */
    private function sentPinnedAt(TestResponse $response, int $productId): ?DateTimeImmutable
    {
        $products = $this->productsIn($response);
        $this->assertArrayHasKey($productId, $products, "product {$productId} sent");
        $this->assertArrayHasKey('pinned_at', $products[$productId], 'ProductItem carries pinned_at');
        $value = $products[$productId]['pinned_at'];
        if ($value === null) {
            return null;
        }
        $this->assertIsString($value);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/',
            $value,
            'pinned_at is an RFC 3339 date-time',
        );

        return new DateTimeImmutable($value);
    }

    /** tenant_products.pinned_at of the product in the branch as an instant; null when unset or no row. */
    private function storedPinnedAt(array $tenant, int $productId): ?DateTimeImmutable
    {
        $row = $this->fixture()->selectOne(
            "select to_char(pinned_at at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') as pinned_at
             from tenant_products where tenant_id = ? and branch_id = ? and product_id = ?",
            [$tenant['tenant_id'], $tenant['branch_id'], $productId],
        );

        return $row?->pinned_at === null ? null : new DateTimeImmutable($row->pinned_at);
    }

    private function rowOf(array $tenant, int $productId): ?object
    {
        return $this->fixture()->selectOne(
            'select * from tenant_products where tenant_id = ? and branch_id = ? and product_id = ?',
            [$tenant['tenant_id'], $tenant['branch_id'], $productId],
        );
    }

    private function showOnCounter(array $tenant, int $userId, int $productId): void
    {
        $this->onPanel($tenant, $userId, fn () => Livewire::test(ListProducts::class)
            ->callTableAction('showOnCounter', $productId)
            ->assertHasNoTableActionErrors());
    }

    private function hideFromCounter(array $tenant, int $userId, int $productId): void
    {
        $this->onPanel($tenant, $userId, fn () => Livewire::test(ListProducts::class)
            ->callTableAction('hideFromCounter', $productId)
            ->assertHasNoTableActionErrors());
    }

    /** Within a second: the database and the API may round differently. */
    private function assertSameInstant(?DateTimeImmutable $expected, ?DateTimeImmutable $actual, string $message = ''): void
    {
        $this->assertNotNull($expected, $message);
        $this->assertNotNull($actual, $message);
        $this->assertLessThanOrEqual(1, abs($expected->getTimestamp() - $actual->getTimestamp()), $message);
    }

    public function test_CAT_1_sync_state_sends_product_form(): void
    {
        $tablet = $this->makeProduct('Panadol 500mg');
        $this->fixture()->update('update products set concept_id = ? where id = ?', [$this->makeConcept('tablet'), $tablet['product_id']]);
        $syrup = $this->makeProduct('Brufen syrup');
        $this->fixture()->update('update products set concept_id = ? where id = ?', [$this->makeConcept('syrup'), $syrup['product_id']]);
        $unlinked = $this->makeProduct('Unlinked cream', linked: false);

        $device = $this->makeDevice($this->acme, 'W1');
        $full = $this->state($device)->assertOk();
        $this->assertTrue($full->json('full'));

        $products = $this->productsIn($full);
        foreach ([$tablet, $syrup, $unlinked] as $p) {
            $this->assertArrayHasKey('form', $products[$p['product_id']], 'ProductItem carries form');
        }
        $this->assertSame('tablet', $products[$tablet['product_id']]['form']);
        $this->assertSame('syrup', $products[$syrup['product_id']]['form']);
        $this->assertNull($products[$unlinked['product_id']]['form'], 'no concept: null');
        $this->assertNull($products[$this->suspenseProductId()]['form'], 'the suspense product has no concept');

        // Incremental pulls carry it too.
        $this->fixture()->update("update products set brand_name = 'Panadol 500mg tabs' where id = ?", [$tablet['product_id']]);
        $incremental = $this->state($device, $full->json('cursor'))->assertOk();
        $this->assertFalse($incremental->json('full'));
        $this->assertSame('tablet', $this->productsIn($incremental)[$tablet['product_id']]['form'] ?? null);
    }

    public function test_CAT_1_manager_pins_product_for_counter_and_sync_sends_pinned_at(): void
    {
        $active = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $active['product_id'], 9000, 20);
        $noRow = $this->makeProduct('Brufen 400mg', 30, 9000);
        $byOwner = $this->makeProduct('Calpol syrup', 1, 12000);
        $untouched = $this->makeProduct('Disprin 300mg');

        $device = $this->makeDevice($this->acme, 'W1');
        $before = $this->state($device)->assertOk();
        foreach ([$active, $noRow, $byOwner, $untouched] as $p) {
            $this->assertNull($this->sentPinnedAt($before, $p['product_id']), 'nothing pinned yet');
        }

        // A manager pins an active product and a product with no tenant_products row; the owner
        // pins another. First come, first served.
        $this->showOnCounter($this->acme, $this->manager, $active['product_id']);
        $this->showOnCounter($this->acme, $this->manager, $noRow['product_id']);
        $this->showOnCounter($this->acme, $this->owner, $byOwner['product_id']);

        $activeAt = $this->storedPinnedAt($this->acme, $active['product_id']);
        $noRowAt = $this->storedPinnedAt($this->acme, $noRow['product_id']);
        $ownerAt = $this->storedPinnedAt($this->acme, $byOwner['product_id']);
        $this->assertNotNull($activeAt, 'pinned by the manager');
        $this->assertNotNull($noRowAt, 'a product with no row is pinned');
        $this->assertNotNull($ownerAt, 'pinned by the owner');
        $this->assertLessThanOrEqual($noRowAt, $activeAt, 'pinned in the order turned on');
        $this->assertLessThanOrEqual($ownerAt, $noRowAt, 'pinned in the order turned on');
        $this->assertNull($this->storedPinnedAt($this->acme, $untouched['product_id']));

        // Pinning is not activation and does not change the trade price.
        $activeRow = $this->rowOf($this->acme, $active['product_id']);
        $this->assertNotNull($activeRow->activated_at);
        $this->assertSame([9000, 20], [(int) $activeRow->trade_price_paisa, (int) $activeRow->trade_price_units]);
        $newRow = $this->rowOf($this->acme, $noRow['product_id']);
        $this->assertSame($this->acme['legal_entity_id'], (int) $newRow->legal_entity_id);
        $this->assertNull($newRow->activated_at, 'pinning does not activate');
        $this->assertNull($newRow->trade_price_paisa);

        // An incremental pull re-sends the pinned products with pinned_at; a full pull has them too.
        $afterPin = $this->state($device, $before->json('cursor'))->assertOk();
        $this->assertFalse($afterPin->json('full'));
        $this->assertSameInstant($activeAt, $this->sentPinnedAt($afterPin, $active['product_id']));
        $this->assertSameInstant($noRowAt, $this->sentPinnedAt($afterPin, $noRow['product_id']));
        $this->assertSameInstant($ownerAt, $this->sentPinnedAt($afterPin, $byOwner['product_id']));
        $full = $this->state($device)->assertOk();
        $this->assertSameInstant($noRowAt, $this->sentPinnedAt($full, $noRow['product_id']));
        $this->assertNull($this->sentPinnedAt($full, $untouched['product_id']));

        // Turned off: pinned_at cleared, re-sent as null; activation kept.
        $this->hideFromCounter($this->acme, $this->manager, $active['product_id']);
        $this->assertNull($this->storedPinnedAt($this->acme, $active['product_id']));
        $this->assertNotNull($this->rowOf($this->acme, $active['product_id'])->activated_at, 'still active');
        $afterUnpin = $this->state($device, $afterPin->json('cursor'))->assertOk();
        $this->assertNull($this->sentPinnedAt($afterUnpin, $active['product_id']), 're-sent unpinned');
        $this->assertSameInstant($ownerAt, $this->sentPinnedAt($this->state($device)->assertOk(), $byOwner['product_id']), 'others stay pinned');

        // Turned on again: a new pinned_at, after the ones already pinned (first come, first served).
        $this->showOnCounter($this->acme, $this->owner, $active['product_id']);
        $again = $this->storedPinnedAt($this->acme, $active['product_id']);
        $this->assertNotNull($again);
        $this->assertGreaterThanOrEqual($ownerAt, $again);
        $this->assertSameInstant($again, $this->sentPinnedAt($this->state($device, $afterUnpin->json('cursor'))->assertOk(), $active['product_id']));

        // The service behind the screen does the same for an owner or a manager.
        $this->asUser($this->acme, $this->manager, fn (User $by) => app(CounterProducts::class)->pin($untouched['product_id'], $by));
        $this->assertNotNull($this->storedPinnedAt($this->acme, $untouched['product_id']));
        $this->asUser($this->acme, $this->owner, fn (User $by) => app(CounterProducts::class)->unpin($untouched['product_id'], $by));
        $this->assertNull($this->storedPinnedAt($this->acme, $untouched['product_id']));
    }

    public function test_CAT_1_cashier_cannot_pin_product(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        $qp = $this->makeUser($this->acme, 'qp');
        $active = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $active['product_id'], 9000, 20);
        $noRow = $this->makeProduct('Brufen 400mg');
        $pinned = $this->makeProduct('Calpol syrup');
        $this->showOnCounter($this->acme, $this->manager, $pinned['product_id']);
        $pinnedAt = $this->storedPinnedAt($this->acme, $pinned['product_id']);
        $this->assertNotNull($pinnedAt);

        foreach ([$cashier, $qp] as $userId) {
            // The products screen refuses them, opened or used.
            $this->assertSame(403, $this->statusFor($this->acme, $userId, '/admin/products'), "user {$userId}");
            $this->onPanel($this->acme, $userId, fn () => Livewire::test(ListProducts::class)->assertForbidden());

            // And so does the service behind it, to turn on and to turn off.
            foreach ([
                fn (User $by) => app(CounterProducts::class)->pin($active['product_id'], $by),
                fn (User $by) => app(CounterProducts::class)->pin($noRow['product_id'], $by),
                fn (User $by) => app(CounterProducts::class)->unpin($pinned['product_id'], $by),
            ] as $i => $call) {
                try {
                    $this->asUser($this->acme, $userId, $call);
                    $this->fail("user {$userId} call {$i}: a cashier or QP changed Show on counter");
                } catch (AuthorizationException) {
                }
            }
        }

        // Nothing written.
        $this->assertNull($this->storedPinnedAt($this->acme, $active['product_id']));
        $this->assertNull($this->rowOf($this->acme, $noRow['product_id']), 'no row inserted');
        $this->assertSameInstant($pinnedAt, $this->storedPinnedAt($this->acme, $pinned['product_id']), 'still pinned');
    }

    public function test_CAT_1_pinned_at_is_per_branch(): void
    {
        $north = $this->makeBranch($this->acme, 'B2');
        $northManager = $this->makeUser($north, 'manager', 'north.manager@acme.example');
        $bravo = $this->makeTenant('bravo');

        $a = $this->makeProduct('Augmentin 625mg');
        $b = $this->makeProduct('Brufen 400mg');

        $this->showOnCounter($this->acme, $this->manager, $a['product_id']);
        $this->showOnCounter($north, $northManager, $b['product_id']);

        // Each manager pinned for their own branch only.
        $this->assertNotNull($this->storedPinnedAt($this->acme, $a['product_id']));
        $this->assertNull($this->storedPinnedAt($this->acme, $b['product_id']));
        $this->assertNotNull($this->storedPinnedAt($north, $b['product_id']));
        $this->assertNull($this->storedPinnedAt($north, $a['product_id']));

        $mainDevice = $this->makeDevice($this->acme, 'W1');
        $northDevice = $this->makeDevice($north, 'W1');
        $bravoDevice = $this->makeDevice($bravo, 'W1');

        $main = $this->state($mainDevice)->assertOk();
        $this->assertNotNull($this->sentPinnedAt($main, $a['product_id']));
        $this->assertNull($this->sentPinnedAt($main, $b['product_id']), 'pinned in another branch');

        $northState = $this->state($northDevice)->assertOk();
        $this->assertNull($this->sentPinnedAt($northState, $a['product_id']), 'pinned in another branch');
        $this->assertNotNull($this->sentPinnedAt($northState, $b['product_id']));

        $bravoState = $this->state($bravoDevice)->assertOk();
        $this->assertNull($this->sentPinnedAt($bravoState, $a['product_id']), 'another store');
        $this->assertNull($this->sentPinnedAt($bravoState, $b['product_id']), 'another store');

        // Unpinning in one branch leaves the other's pin.
        $this->showOnCounter($this->acme, $this->owner, $b['product_id']);
        $this->hideFromCounter($north, $northManager, $b['product_id']);
        $this->assertNull($this->sentPinnedAt($this->state($northDevice)->assertOk(), $b['product_id']));
        $this->assertNotNull($this->sentPinnedAt($this->state($mainDevice)->assertOk(), $b['product_id']));
    }
}

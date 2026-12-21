<?php

namespace Tests\Feature\Stock;

use App\Modules\Reports\Reports;
use App\Modules\Stock\StockOverview;
use App\Modules\Tenancy\Models\User;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Slice 21: branches (STK-8). Stock, prices (trade prices, so costs) and reports are kept per
 * branch from day one. Pilots are single-branch; transfers between branches are deferred and not
 * tested. Here one store has two branches, B1 and B2, each with its own counter and manager.
 */
class BranchesTest extends TestCase
{
    use CostingFixtures, CountFixtures, DeviceFixtures, SalesFixtures;

    private array $b1;

    private array $b2;

    private array $w1;

    private array $w2;

    private array $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->b1 = $this->makeTenant('acme');
        $this->b2 = $this->makeBranch($this->b1, 'B2');
        $this->w1 = $this->makeDevice($this->b1, 'W1');
        $this->w2 = $this->makeDevice($this->b2, 'W2');
        $this->product = $this->makeProduct();
        $this->activateProduct($this->b1, $this->product, 800);
        $this->activateProduct($this->b2, $this->product, 900);
    }

    private function sell(array $device, int $sequence, int $units, array $envelope = []): array
    {
        $sale = $this->sale($device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $units)], $envelope);
        $this->sendSale($device, $sale)->assertOk();
        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);

        return $sale;
    }

    public function test_STK_8_stock_kept_per_branch(): void
    {
        $owner = $this->makeUser($this->b1, 'owner');
        $this->postCount($this->b1, $owner, 'stock_count', [[$this->product, 20]]);

        $this->sell($this->w1, 1, 3, $this->anHourFromNow());
        $this->sell($this->w2, 1, 5, $this->anHourFromNow());

        $this->assertSame(17, $this->balance($this->b1, $this->product['product_id']));
        $this->assertSame(-5, $this->balance($this->b2, $this->product['product_id']));
        $counted = fn (array $branch) => (bool) $this->fixture()->selectOne(
            'select counted from product_costs where branch_id = ? and product_id = ?',
            [$branch['branch_id'], $this->product['product_id']],
        )?->counted;
        $this->assertSame([true, false], [$counted($this->b1), $counted($this->b2)], 'counted in B1 only');

        $managerB2 = $this->makeUser($this->b2, 'manager', 'm2@acme.example');
        $rows = $this->asUser($this->b2, $managerB2, fn (User $user) => app(StockOverview::class)->rows($user));
        $row = collect($rows)->firstWhere('product_id', $this->product['product_id']);
        $this->assertSame(-5, data_get($row, 'on_hand'), "B2's stock screen shows B2's stock");
    }

    public function test_STK_8_prices_kept_per_branch(): void
    {
        $s1 = $this->sell($this->w1, 1, 10);
        $s2 = $this->sell($this->w2, 1, 10);

        $cogs = fn (array $sale) => (int) $this->fixture()->selectOne(
            "select sum(f.amount_paisa) as c from posting_facts f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? and f.category = 'COGS'",
            [$sale['doc_id']],
        )->c;
        $this->assertSame([800, 900], [$cogs($s1), $cogs($s2)], "each branch's trade price");
    }

    public function test_STK_8_reports_per_branch(): void
    {
        $this->sell($this->w1, 1, 2);
        $this->sell($this->w2, 1, 7);
        $this->sell($this->w2, 2, 1);

        $m1 = $this->makeUser($this->b1, 'manager', 'm1@acme.example');
        $m2 = $this->makeUser($this->b2, 'manager', 'm2@acme.example');
        $daily = fn (array $branch, int $user) => $this->asUser($branch, $user, fn (User $u) => app(Reports::class)->daily('2026-12-10', $u));

        $one = $daily($this->b1, $m1)['by_counter'];
        $two = $daily($this->b2, $m2)['by_counter'];
        $this->assertSame([['W1', 1, 200]], array_map(fn ($c) => [$c['counter'], $c['sales'], $c['net_paisa']], $one));
        $this->assertSame([['W2', 2, 800]], array_map(fn ($c) => [$c['counter'], $c['sales'], $c['net_paisa']], $two));
    }

    public function test_STK_8_device_state_covers_its_branch_only(): void
    {
        $this->sell($this->w1, 1, 2);
        $this->sell($this->w2, 1, 7);

        $stock = fn (array $device) => array_map(
            fn ($i) => [$i['product_id'], $i['quantity_base_units']],
            $this->state($device)->assertOk()->json('changes.stock_snapshot'),
        );
        $this->assertSame([[$this->product['product_id'], -2]], $stock($this->w1));
        $this->assertSame([[$this->product['product_id'], -7]], $stock($this->w2));
    }
}

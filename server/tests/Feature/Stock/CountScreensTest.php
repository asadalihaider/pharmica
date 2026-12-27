<?php

namespace Tests\Feature\Stock;

use App\Filament\Resources\OpeningStocks\Pages\CreateOpeningStock;
use App\Filament\Resources\StockCounts\Pages\CreateStockCount;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * The back-office opening stock and stock count screens in the Filament admin panel: owner and
 * manager only, posting through CountPoster, showing the number of uncounted products (Q-107) and
 * warning about devices not synced since the count started (STK-10, Q-106). Resource, page, field
 * and text names: CountFixtures.
 */
class CountScreensTest extends TestCase
{
    use CostingFixtures;
    use CountFixtures;
    use SalesFixtures;

    private array $acme;

    private int $manager;

    private array $tablet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $this->tablet['product_id'], 9000, 20);
    }

    /** Runs a Livewire test of a panel page as the user, inside the tenant transaction a request would have. */
    private function onPanel(int $userId, \Closure $test): void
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

    /** The page as the user sees it in a fresh session (Q-100), as text with whitespace collapsed. */
    private function pageText(int $userId, string $path): string
    {
        session()->invalidate();
        Auth::forgetGuards();
        $response = $this->withSession([Auth::guard('web')->getName() => $userId])
            ->get($this->tenantUrl('acme', $path))
            ->assertOk();

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $response->getContent()))));
    }

    public function test_STK_7_opening_stock_screen_posts_document_and_shows_uncounted(): void
    {
        // Uncounted in acme's branch: the tablet and B (no cost row) and C (a cost row, not counted).
        // D is counted. Products of another tenant and products not activated here do not count.
        $b = $this->makeProduct('Brufen 400mg', 20, 5000);
        $this->activate($this->acme, $b['product_id'], 2000, 20);
        $c = $this->makeProduct('Flagyl 400mg', 10, 2000);
        $this->activate($this->acme, $c['product_id'], 1999, 10);
        $this->fixture()->insert(
            'insert into product_costs (tenant_id, legal_entity_id, branch_id, product_id, counted, value_paisa, rate_amount_paisa, rate_units, change_xid)
             values (?, ?, ?, ?, false, 0, 1999, 10, pg_current_xact_id())',
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $c['product_id']],
        );
        $d = $this->makeProduct('Calpol syrup', 1, 15000);
        $this->activate($this->acme, $d['product_id'], 11000, 1);
        $this->counted($this->acme, $d['product_id'], 5, 55000);
        $this->makeProduct('Not activated', 10, 1000);
        $bravo = $this->makeTenant('bravo');
        foreach (['Bravo one', 'Bravo two', 'Bravo three', 'Bravo four'] as $name) {
            $this->activate($bravo, $this->makeProduct($name, 10, 1000)['product_id'], 900, 10);
        }

        $this->assertMatchesRegularExpression('/\b3 uncounted products\b/i', $this->pageText($this->manager, '/admin/opening-stocks/create'));

        // E14: the opening stock lists 200 tablets.
        $this->onPanel($this->manager, fn () => Livewire::test(CreateOpeningStock::class)
            ->fillForm([
                'lines' => [[
                    'product_id' => $this->tablet['product_id'],
                    'counted_units' => 200,
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors());

        $count = $this->fixture()->selectOne('select * from stock_counts');
        $this->assertNotNull($count, 'the opening stock was posted');
        $document = $this->fixture()->selectOne('select * from documents where id = ?', [$count->document_id]);
        $this->assertSame(['opening_stock', 'back_office', $this->manager], [$document->doc_type, $document->source, $document->created_by_user_id]);
        $this->assertTrue($this->fixture()->selectOne('select started_at <= counted_at as ok from stock_counts where id = ?', [$count->id])->ok);
        // Posted by the service: E14's figures.
        $this->assertSame([[$this->tablet['product_id'], 200, 0, true]], $this->countLinesOf($count->document_id));
        $this->assertSame([[$this->tablet['product_id'], 200]], $this->movementsOf($count->document_id));
        $this->assertSame([90000], $this->factAmounts($count->document_id, 'OPENING_BALANCE'));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 200, 90000);

        // One fewer uncounted product, on both screens.
        $this->assertMatchesRegularExpression('/\b2 uncounted products\b/i', $this->pageText($this->manager, '/admin/opening-stocks/create'));
        $this->assertMatchesRegularExpression('/\b2 uncounted products\b/i', $this->pageText($this->manager, '/admin/stock-counts/create'));
    }

    public function test_STK_10_count_screens_ask_for_single_units(): void
    {
        foreach ([CreateStockCount::class, CreateOpeningStock::class] as $page) {
            $this->onPanel($this->manager, fn () => Livewire::test($page)
                ->assertDontSee('base units')
                ->assertSee('Single units, not packs')
                ->fillForm(['lines' => [['product_id' => $this->tablet['product_id'], 'counted_units' => 1]]])
                ->assertSee('a full pack is 20 units'));
        }
    }

    public function test_STK_10_count_screen_posts_count(): void
    {
        // E15: counted, Q = 50, V = 20,000. Count: 53.
        $this->counted($this->acme, $this->tablet['product_id'], 50, 20000);

        $this->onPanel($this->manager, fn () => Livewire::test(CreateStockCount::class)
            ->fillForm([
                'lines' => [[
                    'product_id' => $this->tablet['product_id'],
                    'counted_units' => 53,
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors());

        $count = $this->fixture()->selectOne('select * from stock_counts');
        $this->assertNotNull($count, 'the count was posted');
        $document = $this->fixture()->selectOne('select * from documents where id = ?', [$count->document_id]);
        $this->assertSame(['stock_count', 'back_office', $this->manager], [$document->doc_type, $document->source, $document->created_by_user_id]);
        $this->assertTrue($this->fixture()->selectOne('select started_at <= counted_at as ok from stock_counts where id = ?', [$count->id])->ok);
        $this->assertSame([[$this->tablet['product_id'], 53, 50, false]], $this->countLinesOf($count->document_id));
        $this->assertSame([[$this->tablet['product_id'], 3]], $this->movementsOf($count->document_id));
        $this->assertSame([-1200], $this->factAmounts($count->document_id, 'COUNT_VARIANCE'));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 53, 21200);
    }

    public function test_STK_7_count_of_products_never_activated_names_them(): void
    {
        $brufen = $this->makeProduct('Brufen 400mg Tablet');
        $calpol = $this->makeProduct('Calpol Syrup');
        $lines = [
            ['product_id' => $this->tablet['product_id'], 'counted_units' => 20],
            ['product_id' => $brufen['product_id'], 'counted_units' => 100],
            ['product_id' => $calpol['product_id'], 'counted_units' => 1],
        ];

        foreach ([CreateStockCount::class, CreateOpeningStock::class] as $page) {
            $this->onPanel($this->manager, fn () => Livewire::test($page)->fillForm(['lines' => $lines])->call('create')
                ->assertHasErrors(['data.lines'])
                ->assertSee('No trade price yet for Brufen 400mg Tablet, Calpol Syrup. Open Products and choose Activate to set it, then count again.'));
        }
        $this->assertSame(0, $this->fixture()->selectOne('select count(*)::int as n from stock_counts')->n);
    }

    public function test_STK_10_count_screen_warns_device_not_synced_since_start(): void
    {
        // W1 last synced an hour before the count screen is opened; W2 synced after it was opened.
        $w1 = $this->makeDevice($this->acme, 'W1');
        $w2 = $this->makeDevice($this->acme, 'W2');
        $setSynced = fn (array $device, string $interval) => $this->fixture()->update(
            'update devices set last_synced_at = now() + ?::interval where id = ?',
            [$interval, $device['device_id']],
        );
        $setSynced($w1, '-1 hour');
        $setSynced($w2, '1 hour');
        // Another tenant's stale device is not this branch's.
        $bravo = $this->makeTenant('bravo');
        $this->fixture()->update("update devices set last_synced_at = now() - interval '1 day' where id = ?", [$this->makeDevice($bravo, 'W7')['device_id']]);

        $text = $this->pageText($this->manager, '/admin/stock-counts/create');

        $this->assertStringContainsStringIgnoringCase('not synced since the count started', $text);
        $this->assertMatchesRegularExpression('/\bW1\b/', $text);
        $this->assertDoesNotMatchRegularExpression('/\bW2\b/', $text, 'W2 synced after the count started');
        $this->assertDoesNotMatchRegularExpression('/\bW7\b/', $text, "another tenant's device");

        // Once W1 has synced since, a count opened now warns about nobody.
        $setSynced($w1, '1 hour');
        $text = $this->pageText($this->manager, '/admin/stock-counts/create');
        $this->assertStringNotContainsStringIgnoringCase('not synced since the count started', $text);
        $this->assertDoesNotMatchRegularExpression('/\bW1\b/', $text);
    }

    public function test_STK_10_cashier_cannot_open_count_screens(): void
    {
        $owner = $this->makeUser($this->acme, 'owner');
        $cashier = $this->makeUser($this->acme, 'cashier');
        $qp = $this->makeUser($this->acme, 'qp');
        $sessionKey = Auth::guard('web')->getName();
        $paths = ['/admin/stock-counts', '/admin/stock-counts/create', '/admin/opening-stocks', '/admin/opening-stocks/create'];

        foreach ([[$owner, 200], [$this->manager, 200], [$cashier, 403], [$qp, 403]] as [$userId, $status]) {
            // A fresh session per user: AuthenticateSession logs out a session whose user changes (Q-100).
            session()->invalidate();
            foreach ($paths as $path) {
                Auth::forgetGuards();
                $this->withSession([$sessionKey => $userId])
                    ->get($this->tenantUrl('acme', $path))
                    ->assertStatus($status);
            }
        }

        // The page itself refuses a cashier, not only the menu.
        Auth::forgetGuards();
        foreach ([CreateStockCount::class, CreateOpeningStock::class] as $page) {
            $this->onPanel($cashier, fn () => Livewire::test($page)->assertForbidden());
        }

        $this->assertSame(0, $this->fixture()->table('documents')->count());
        $this->assertSame(0, $this->fixture()->table('stock_counts')->count());
    }

    /** Lists show Karachi time, not the server's UTC. */
    public function test_STK_10_count_and_quick_receive_lists_show_karachi_time(): void
    {
        $product = $this->makeProduct('Time 10mg', 10, 1000);
        $this->activate($this->acme, $product['product_id'], 800, 10);
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$product, 10]]);
        $this->postCount($this->acme, $this->manager, 'stock_count', [[$product, 12]]);
        $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->makeSupplier($this->acme), [$this->quickReceiveLine($product, 1)]));
        $this->fixture()->update('update stock_counts set counted_at = ?, started_at = ?', ['2026-12-27 21:30:00+00', '2026-12-27 21:20:00+00']);
        $this->fixture()->update('update quick_receives set received_at = ?', ['2026-12-27 21:30:00+00']);

        foreach (['/admin/stock-counts', '/admin/opening-stocks', '/admin/quick-receives'] as $path) {
            $text = $this->pageText($this->manager, $path);
            $this->assertStringContainsString('2026-12-28 02:30', $text, $path);
            $this->assertStringNotContainsString('21:30', $text, $path);
        }
    }
}

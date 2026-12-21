<?php

namespace Tests\Feature\Stock;

use App\Filament\Resources\StockCounts\Pages\CreateStockCount;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Slice 21: locking (STK-9; Q-042, Q-196). Multi-line documents lock stock rows in sorted product
 * order, so overlapping documents never deadlock. Every posting transaction, stage 2 and the
 * back-office stock documents, runs with `SET LOCAL lock_timeout = '2s'`. In stage 2 a lock
 * timeout (55P03) is temporary, like a deadlock: the document stays pending with no attempt
 * counted and the sweeper retries it, with the same document ID. In the back office the page
 * says "Busy, try again" and nothing is written.
 *
 * A second process holds the stock rows for 4 seconds; without a lock timeout the posting would
 * wait for it and then succeed.
 */
class LockingTest extends TestCase
{
    use CostingFixtures, CountFixtures, DeviceFixtures, SalesFixtures;

    private array $acme;

    private array $device;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
        $this->a = $this->makeProduct('Panadol 500mg');
        $this->b = $this->makeProduct('Brufen 400mg');
        foreach ([$this->a, $this->b] as $p) {
            $this->activateProduct($this->acme, $p);
        }
        // Balance and cost rows exist for both products.
        $this->sendSale($this->device, $this->sale($this->device, 1, [$this->line($this->a, 1), $this->line($this->b, 1)]))->assertOk();
    }

    protected function tearDown(): void
    {
        $this->fixture()->unprepared('DROP TRIGGER IF EXISTS test_lock_timeout ON stock_movements; DROP FUNCTION IF EXISTS test_lock_timeout(); DROP TABLE IF EXISTS test_lock_timeouts;');

        parent::tearDown();
    }

    private function line(array $p, int $units): array
    {
        return $this->saleLine($p['product_id'], $p['pack_id'], $units);
    }

    /** In another process: holds both products' stock and cost rows for $seconds, then commits. */
    private function holdStockRows(float $seconds): \Closure
    {
        return function () use ($seconds) {
            $db = DB::connection('pgsql_fixture');
            $db->beginTransaction();
            $db->select('select 1 from stock_balances where product_id in (?, ?) for update', [$this->a['product_id'], $this->b['product_id']]);
            $db->select('select 1 from product_costs where product_id in (?, ?) for update', [$this->a['product_id'], $this->b['product_id']]);
            $db->select('select pg_sleep(?)', [$seconds]);
            $db->commit();

            return 'held';
        };
    }

    public function test_STK_9_overlapping_multi_line_documents_never_deadlock(): void
    {
        $other = $this->makeDevice($this->acme, 'W2');
        // Slow enough to overlap, short enough that the waiting one stays under the lock timeout.
        $this->slowInserts('stock_movements', 0.4);

        try {
            // The same two products in opposite line orders, posted at the same time.
            $first = $this->sale($this->device, 2, [$this->line($this->a, 1), $this->line($this->b, 1)]);
            $second = $this->sale($other, 1, [$this->line($this->b, 1), $this->line($this->a, 1)]);
            [$child, $parent] = $this->concurrently(
                fn () => $this->sendSale($this->device, $first)->status(),
                fn () => $this->sendSale($other, $second)->status(),
            );
        } finally {
            $this->dropSlowInserts('stock_movements');
        }

        $this->assertSame([200, 200], [$child, $parent]);
        foreach ([$first, $second] as $sale) {
            $posting = $this->postingOf($sale['doc_id']);
            $this->assertSame(['posted', 1], [$posting->status, (int) $posting->attempts], 'posted at the first attempt, no deadlock');
        }
        $this->assertSame([-3, -3], [$this->balance($this->acme, $this->a['product_id']), $this->balance($this->acme, $this->b['product_id'])]);
    }

    public function test_STK_9_posting_runs_with_two_second_lock_timeout(): void
    {
        // Records lock_timeout as each stock movement is written.
        $this->fixture()->unprepared(<<<'SQL'
            CREATE TABLE test_lock_timeouts (source text, lock_timeout text);
            CREATE FUNCTION test_lock_timeout() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER AS $$
            BEGIN
                INSERT INTO test_lock_timeouts SELECT d.source, current_setting('lock_timeout') FROM documents d
                 WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id;
                RETURN NEW;
            END $$;
            CREATE TRIGGER test_lock_timeout AFTER INSERT ON stock_movements FOR EACH ROW EXECUTE FUNCTION test_lock_timeout();
        SQL);

        $this->sendSale($this->device, $this->sale($this->device, 2, [$this->line($this->a, 1)]))->assertOk();
        $owner = $this->makeUser($this->acme, 'owner');
        $this->postCount($this->acme, $owner, 'stock_count', [[$this->a, 5]]);

        $seen = array_map(fn ($r) => [$r->source, $r->lock_timeout], $this->fixture()->select('select distinct source, lock_timeout from test_lock_timeouts order by source'));
        $this->assertSame([['back_office', '2s'], ['device', '2s']], $seen);
        $this->assertSame('0', DB::selectOne("select current_setting('lock_timeout') as t")->t, 'SET LOCAL: not left on the connection');
    }

    public function test_STK_9_lock_timeout_retries_same_document_uncounted(): void
    {
        $sale = $this->sale($this->device, 2, [$this->line($this->a, 2), $this->line($this->b, 1)]);

        [$child, $elapsed] = $this->concurrently($this->holdStockRows(4), function () use ($sale) {
            usleep(500_000);
            $started = microtime(true);
            $this->sendSale($this->device, $sale)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');

            return microtime(true) - $started;
        });
        $this->assertSame('held', $child);
        $this->assertLessThan(3.2, $elapsed, 'gave up after about 2 seconds');

        $posting = $this->postingOf($sale['doc_id']);
        $this->assertSame(['pending', 0], [$posting->status, (int) $posting->attempts], 'temporary: no attempt counted');
        $this->assertNull($this->documentOf($sale['doc_id']));

        // The rows are free again; the sweeper posts the same document.
        $this->artisan('inbox:sweep')->assertSuccessful();
        $posting = $this->postingOf($sale['doc_id']);
        $this->assertSame(['posted', 1], [$posting->status, (int) $posting->attempts], 'the timeout was not counted');
        $this->assertSame(1, (int) $this->fixture()->selectOne('select count(*) as n from inbox where doc_id = ?', [$sale['doc_id']])->n);
        $this->assertSame(-3, $this->balance($this->acme, $this->a['product_id']));
    }

    public function test_STK_9_back_office_lock_timeout_says_busy(): void
    {
        $manager = $this->makeUser($this->acme, 'manager');

        [$child] = $this->concurrently($this->holdStockRows(4), function () use ($manager) {
            usleep(500_000);
            $restore = Repeater::fake();
            try {
                $this->asUser($this->acme, $manager, function (User $user) {
                    $this->actingAs($user);
                    Filament::setCurrentPanel('admin');
                    Livewire::test(CreateStockCount::class)
                        ->fillForm(['lines' => [['product_id' => $this->a['product_id'], 'counted_units' => 7]]])
                        ->call('create')
                        ->assertNotified('Busy, try again');
                });
            } finally {
                $restore();
            }
        });
        $this->assertSame('held', $child);

        $this->assertSame(0, (int) $this->fixture()->selectOne('select count(*) as n from stock_counts')->n, 'nothing written');
        $this->assertSame(-1, $this->balance($this->acme, $this->a['product_id']));
    }
}

<?php

namespace Tests\Feature\Stock;

use App\Modules\Stock\Exceptions\CountRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\TestCase;
use Throwable;

/**
 * Opening stock, progressive onboarding and counts (STK-7, STK-10; core-tables.md sections 16 and 18,
 * `devices.last_synced_at`; flags.md COUNT_VARIANCE and OPENING_BALANCE; Q-093, Q-098, Q-104 to
 * Q-107). Figures (E11), (E12), (E14) to (E17) are the provisional worked examples in
 * docs/worked-examples/costing.md: a tablet sold in boxes of 20, money in paisa. The assumed API is
 * in CountFixtures.
 */
class CountsTest extends TestCase
{
    use CostingFixtures;
    use CountFixtures;
    use DeviceFixtures;

    private array $acme;

    private array $device;

    private int $manager;

    private int $supplier;

    /** A box of 20 tablets, activated at Rs 90.00 a box: rate (9,000, 20). */
    private array $tablet;

    /** Another activated product, for bills that move a device's mark without touching the tablet. */
    private array $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $this->tablet['product_id'], 9000, 20);
        $this->other = $this->makeProduct('Brufen 400mg', 20, 5000);
        $this->activate($this->acme, $this->other['product_id'], 2000, 20);
    }

    /** Every row of the count tables and their documents, for "nothing written" checks. */
    private function countRows(): array
    {
        $rows = [];
        foreach (['documents', 'stock_counts', 'stock_count_lines', 'stock_count_marks', 'stock_count_adjustments', 'stock_movements', 'posting_facts', 'product_costs', 'stock_balances'] as $table) {
            $rows[$table] = array_map(fn ($r) => $r->j, $this->fixture()->select("select to_jsonb(t)::text as j from \"{$table}\" t order by 1"));
        }

        return $rows;
    }

    /** E11's ledger before the count: sale 6 (seq 1), receipt 100 for 45,000, sale 10 (seq 2). Ledger 84. */
    private function e11Ledger(): void
    {
        $this->sell($this->device, 1, $this->tablet, 6, offline: true);
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 5, 9000)]));
        $this->sell($this->device, 2, $this->tablet, 10);
        $this->assertSame(84, $this->balance($this->acme, $this->tablet['product_id']), 'E11 ledger before the count');
    }

    public function test_STK_7_opening_stock_document_sets_counted_value(): void
    {
        // E14: activated at Rs 90.00 a box of 20, no movements. The opening stock lists 200 tablets.
        $startedAt = now()->subMinutes(10);
        $document = $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->tablet, 200]], $startedAt);

        $row = $this->fixture()->selectOne('select * from documents where id = ?', [$document]);
        $this->assertSame(['opening_stock', 'back_office', null, $this->manager], [$row->doc_type, $row->source, $row->inbox_id, $row->created_by_user_id]);
        $count = $this->stockCountOf($document);
        $this->assertNotNull($count, 'a stock_counts row for the opening stock document');
        $this->assertSame([$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']], [$count->tenant_id, $count->legal_entity_id, $count->branch_id]);
        $times = $this->fixture()->selectOne(
            "select started_at = ?::timestamptz as same, counted_at > started_at as ordered, counted_at > now() - interval '1 minute' as recent
             from stock_counts where id = ?",
            [$startedAt->toIso8601ZuluString('microsecond'), $count->id],
        );
        $this->assertSame([true, true, true], [$times->same, $times->ordered, $times->recent], 'started_at as given; counted_at the server time it posted');
        $this->assertSame([[$this->tablet['product_id'], 200, 0, true]], $this->countLinesOf($document));

        // Opening units 200 - 0 = 200; V = round(9,000 x 200 / 20) = 90,000; OPENING_BALANCE = 90,000 - 0.
        $this->assertSame([[$this->tablet['product_id'], 200]], $this->movementsOf($document));
        $this->assertSame([[$this->tablet['product_id'], 'OPENING_BALANCE', 90000]], $this->productFactsOf($document));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 200, 90000);
        $this->assertTrue($this->costRow($this->acme, $this->tablet['product_id'])->counted, 'the product is counted');

        // Counted now: a sale made after the opening stock (not a late bill, Q-108) costs at the
        // average, round(90,000 x 10 / 200) = 4,500.
        $sale = $this->sell($this->device, 1, $this->tablet, 10, envelope: $this->anHourFromNow());
        $this->assertSame([4500], $this->cogsOf($sale));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 190, 85500);
    }

    public function test_STK_7_first_count_sets_opening_balance(): void
    {
        // E11: sale 6 at the trade price (2,700), receipt 100 for 45,000 (no variance), sale 10 (4,500).
        $this->e11Ledger();

        // First count: 150 on the shelf.
        $document = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 150]]);

        $this->assertSame('stock_count', $this->fixture()->selectOne('select doc_type from documents where id = ?', [$document])->doc_type);
        $this->assertSame([[$this->tablet['product_id'], 150, 84, true]], $this->countLinesOf($document), 'a first count');

        // Opening units 150 - 84 = 66; V = round(45,000 x 150 / 100) = 67,500;
        // OPENING_BALANCE = 67,500 - (45,000 - 7,200) = 29,700. No COUNT_VARIANCE on a first count.
        $this->assertSame([[$this->tablet['product_id'], 66]], $this->movementsOf($document));
        $this->assertSame([[$this->tablet['product_id'], 'OPENING_BALANCE', 29700]], $this->productFactsOf($document));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 150, 67500);
        $this->assertTrue($this->costRow($this->acme, $this->tablet['product_id'])->counted, 'the product is counted');

        // Counted now: a further count is a count variance, not an opening balance. E15-style gain at the average.
        $again = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 153]]);
        $this->assertSame([[$this->tablet['product_id'], 153, 150, false]], $this->countLinesOf($again));
        $this->assertSame([[$this->tablet['product_id'], 'COUNT_VARIANCE', -1350]], $this->productFactsOf($again), 'round(67,500 x 3 / 150)');
    }

    public function test_STK_7_opening_stock_refused_for_counted_product(): void
    {
        $this->counted($this->acme, $this->tablet['product_id'], 50, 20000);
        $before = $this->countRows();

        // An opening stock document with an uncounted product and a counted one is refused whole (Q-104).
        foreach ([[[$this->other, 10], [$this->tablet, 60]], [[$this->tablet, 60]]] as $lines) {
            try {
                $this->postCount($this->acme, $this->manager, 'opening_stock', $lines);
                $this->fail('An opening stock line for a counted product was accepted.');
            } catch (CountRefused $e) {
                $this->assertSame('product_already_counted', $e->reason);
            }
        }

        $this->assertSame($before, $this->countRows(), 'nothing written');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 50, 20000);
        $other = $this->costRow($this->acme, $this->other['product_id']);
        $this->assertTrue($other === null || $other->counted === false, 'the other product is still uncounted');

        // A product counted through opening stock cannot take a second opening stock line.
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->other, 10]]);
        try {
            $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->other, 12]]);
            $this->fail('A second opening stock line for the product was accepted.');
        } catch (CountRefused $e) {
            $this->assertSame('product_already_counted', $e->reason);
        }
        $this->assertSame(1, $this->fixture()->table('stock_counts')->count());

        // A counted product changes through a count: d = +10 at round(20,000 x 10 / 50) = 4,000.
        $count = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 60]]);
        $this->assertSame([[$this->tablet['product_id'], 'COUNT_VARIANCE', -4000]], $this->productFactsOf($count));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 60, 24000);
    }

    public function test_STK_7_late_bill_after_first_count_adjusts_opening_balance(): void
    {
        // E11 then its first count: Q = 150, V = 67,500, opening units 66. W1 has posted through 2.
        $this->e11Ledger();
        $count = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 150]]);
        $this->assertSame([[$this->device['device_id'], 1, 2]], $this->marksOf($count));

        // E17: bill 3 for 2 tablets, made before the count (occurred_at 2026-12-10), posts after it.
        $late = $this->sell($this->device, 3, $this->tablet, 2);
        $saleDocument = $this->saleDocumentId($late);
        $line = $late['body']['lines'][0]['line_id'];

        // The sale as usual: movement -2, COGS round(67,500 x 2 / 150) = 900. Back against the first
        // count: movement +2 and OPENING_BALANCE +900 (the opening was 68 units), not COUNT_VARIANCE.
        $this->assertSame([[$this->tablet['product_id'], -2], [$this->tablet['product_id'], 2]], $this->sortedMovementsOf($saleDocument));
        $this->assertSame([
            [$line, $this->tablet['product_id'], 'COGS', 900],
            [$line, $this->tablet['product_id'], 'OPENING_BALANCE', 900],
        ], $this->factsOf($saleDocument));
        $this->assertSame([[$count, $this->tablet['product_id'], $saleDocument, $line, 2, 900]], $this->adjustments());
        $this->assertNotContains('NEGATIVE_STOCK', $this->flagsOf($late['doc_id']));

        // Net: Q = 150, V = 67,500. The count's own document and line are unchanged.
        $this->assertCostState($this->acme, $this->tablet['product_id'], 150, 67500);
        $this->assertSame([[$this->tablet['product_id'], 'OPENING_BALANCE', 29700]], $this->productFactsOf($count));
        $this->assertSame([[$this->tablet['product_id'], 150, 84, true]], $this->countLinesOf($count));
    }

    public function test_STK_10_count_gain_posts_count_variance(): void
    {
        // E15: Q = 50, V = 20,000. Count: 53.
        $this->counted($this->acme, $this->tablet['product_id'], 50, 20000);

        $document = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 53]]);

        // d = +3, valued round(20,000 x 3 / 50) = 1,200: movement +3, COUNT_VARIANCE -1,200 (a gain).
        $row = $this->fixture()->selectOne('select * from documents where id = ?', [$document]);
        $this->assertSame(['stock_count', 'back_office', $this->manager], [$row->doc_type, $row->source, $row->created_by_user_id]);
        $this->assertSame([[$this->tablet['product_id'], 53, 50, false]], $this->countLinesOf($document));
        $this->assertSame([[$this->tablet['product_id'], 3]], $this->movementsOf($document));
        $this->assertSame([[$this->tablet['product_id'], 'COUNT_VARIANCE', -1200]], $this->productFactsOf($document));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 53, 21200);
    }

    public function test_STK_10_count_of_negative_ledger_values_at_rate(): void
    {
        // E16: Q = -5, V = -2,000, rate (8,000, 20). Count: 10.
        $this->counted($this->acme, $this->tablet['product_id'], -5, -2000, 8000, 20);

        $document = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 10]]);

        // d = +15 at the rate: round(8,000 x 15 / 20) = 6,000. Movement +15, COUNT_VARIANCE -6,000.
        $this->assertSame([[$this->tablet['product_id'], 10, -5, false]], $this->countLinesOf($document));
        $this->assertSame([[$this->tablet['product_id'], 15]], $this->movementsOf($document));
        $this->assertSame([[$this->tablet['product_id'], 'COUNT_VARIANCE', -6000]], $this->productFactsOf($document));
        // Q > 0 after posting: the rate is (V, Q).
        $this->assertCostState($this->acme, $this->tablet['product_id'], 10, 4000, [4000, 10]);
    }

    public function test_STK_10_count_records_every_device_posted_through_mark(): void
    {
        // W1 epoch 1 posts through 3; W1 epoch 2 (a reinstall) through 1; W2 has posted nothing.
        foreach ([1, 2, 3] as $sequence) {
            $this->sell($this->device, $sequence, $this->other, 1);
        }
        $epoch2 = $this->addEpoch($this->acme, $this->device, 2);
        $this->sell($epoch2, 1, $this->other, 1);
        $w2 = $this->makeDevice($this->acme, 'W2');
        // Another tenant's device is not the branch's.
        $bravo = $this->makeTenant('bravo');
        $this->activate($bravo, $this->other['product_id'], 2000, 20);
        $bravoDevice = $this->makeDevice($bravo, 'W1');
        foreach ([1, 2, 3, 4, 5] as $sequence) {
            $this->sell($bravoDevice, $sequence, $this->other, 1);
        }

        $count = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 10]]);

        $expected = [
            [$this->device['device_id'], 1, 3],
            [$this->device['device_id'], 2, 1],
            [$w2['device_id'], 1, 0],
        ];
        $this->assertSame($expected, $this->marksOf($count));
        $mark = $this->fixture()->selectOne('select m.* from stock_count_marks m join stock_counts c on c.tenant_id = m.tenant_id and c.id = m.stock_count_id where c.document_id = ? limit 1', [$count]);
        $this->assertSame([$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']], [$mark->tenant_id, $mark->legal_entity_id, $mark->branch_id]);

        // An opening stock document records the marks too; W2 has since posted through 1.
        $this->sell($w2, 1, $this->other, 1);
        $third = $this->makeProduct('Flagyl 400mg', 10, 2000);
        $this->activate($this->acme, $third['product_id'], 1999, 10);
        $opening = $this->postCount($this->acme, $this->manager, 'opening_stock', [[$third, 40]]);
        $this->assertSame([
            [$this->device['device_id'], 1, 3],
            [$this->device['device_id'], 2, 1],
            [$w2['device_id'], 1, 1],
        ], $this->marksOf($opening));

        // The first count's marks are as they were when it posted.
        $this->assertSame($expected, $this->marksOf($count));
    }

    public function test_STK_10_late_bill_adjusts_count_not_balance(): void
    {
        // E12: counted, Q = 100, V = 40,000. W1 has posted through 1 (a bill of another product).
        $this->counted($this->acme, $this->tablet['product_id'], 100, 40000);
        $this->sell($this->device, 1, $this->other, 1);

        // Count: 95. Difference -5: movement -5, COUNT_VARIANCE round(40,000 x 5 / 100) = 2,000 (a loss).
        $count = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 95]]);
        $this->assertSame([[$this->device['device_id'], 1, 1]], $this->marksOf($count));
        $this->assertSame([[$this->tablet['product_id'], -5]], $this->movementsOf($count));
        $this->assertSame([[$this->tablet['product_id'], 'COUNT_VARIANCE', 2000]], $this->productFactsOf($count));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 95, 38000, message: 'after the count');

        // Bill 2 (3 tablets), made before the count (occurred_at 2026-12-10), posts after it.
        $late = $this->sell($this->device, 2, $this->tablet, 3, offline: true);
        $saleDocument = $this->saleDocumentId($late);
        $line = $late['body']['lines'][0]['line_id'];

        // The sale as usual: movement -3, COGS round(38,000 x 3 / 95) = 1,200. The count is adjusted:
        // movement +3 against the count, COUNT_VARIANCE -1,200, on the sale's document.
        $this->assertSame([[$this->tablet['product_id'], -3], [$this->tablet['product_id'], 3]], $this->sortedMovementsOf($saleDocument));
        $this->assertSame([
            [$line, $this->tablet['product_id'], 'COGS', 1200],
            [$line, $this->tablet['product_id'], 'COUNT_VARIANCE', -1200],
        ], $this->factsOf($saleDocument));
        $this->assertSame([[$count, $this->tablet['product_id'], $saleDocument, $line, 3, 1200]], $this->adjustments());
        $this->assertNotContains('NEGATIVE_STOCK', $this->flagsOf($late['doc_id']));

        // Net: the balance is the count, Q = 95, V = 38,000; the count's loss is now 2 tablets, 800.
        $this->assertCostState($this->acme, $this->tablet['product_id'], 95, 38000, message: 'after the late bill');
        $this->assertSame([[$this->tablet['product_id'], 'COUNT_VARIANCE', 2000]], $this->productFactsOf($count), 'the count document is not edited');
        $this->assertSame(
            800,
            array_sum(array_map(fn ($r) => (int) $r->amount_paisa, $this->fixture()->select("select amount_paisa from posting_facts where category = 'COUNT_VARIANCE'"))),
        );
    }

    public function test_STK_10_bill_after_count_does_not_adjust(): void
    {
        // Counted, Q = 100, V = 40,000. W1 has posted through 2.
        $this->counted($this->acme, $this->tablet['product_id'], 100, 40000);
        $this->sell($this->device, 1, $this->other, 1);
        $this->sell($this->device, 2, $this->other, 1);
        $count = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 95]]);
        $this->assertSame([[$this->device['device_id'], 1, 2]], $this->marksOf($count));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 95, 38000, message: 'after the count');

        // (a) A sequence at or below the mark (a fork of sequence 2), made before the count: it was
        // already behind the mark, so it does not adjust. COGS round(38,000 x 3 / 95) = 1,200.
        $fork = $this->sell($this->device, 2, $this->tablet, 3);
        $this->assertContains('SEQUENCE_FORK', $this->flagsOf($fork['doc_id']));
        $forkDocument = $this->saleDocumentId($fork);
        $this->assertSame([[$this->tablet['product_id'], -3]], $this->movementsOf($forkDocument));
        $this->assertSame(['COGS'], $this->factCategories($forkDocument));
        $this->assertSame([1200], $this->cogsOf($fork));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 92, 36800, message: 'after the fork');

        // (b) A sequence above the mark that happened after counted_at: an ordinary later sale.
        // COGS round(36,800 x 2 / 92) = 800.
        $after = $this->sell($this->device, 3, $this->tablet, 2, envelope: $this->anHourFromNow());
        $afterDocument = $this->saleDocumentId($after);
        $this->assertSame([[$this->tablet['product_id'], -2]], $this->movementsOf($afterDocument));
        $this->assertSame(['COGS'], $this->factCategories($afterDocument));
        $this->assertSame([800], $this->cogsOf($after));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 90, 36000, message: 'after the later sale');

        $this->assertSame([], $this->adjustments());
        $this->assertSame([[$this->tablet['product_id'], 'COUNT_VARIANCE', 2000]], $this->productFactsOf($count));
        $this->assertSame(0, $this->fixture()->table('posting_facts')->where('category', 'OPENING_BALANCE')->count());
    }

    public function test_STK_10_late_bill_adjusts_only_latest_count(): void
    {
        // X: Q = 100, V = 40,000; Y: Q = 50, V = 20,000. W1 has posted nothing (mark 0).
        [$x, $y] = [$this->tablet, $this->other];
        $this->counted($this->acme, $x['product_id'], 100, 40000);
        $this->counted($this->acme, $y['product_id'], 50, 20000);

        // Count 1: X 98 (round(40,000 x 2 / 100) = 800), Y 48 (round(20,000 x 2 / 50) = 800).
        $count1 = $this->postCount($this->acme, $this->manager, 'stock_count', [[$x, 98], [$y, 48]]);
        // Count 2, of X only: 96 (round(39,200 x 2 / 98) = 800).
        $count2 = $this->postCount($this->acme, $this->manager, 'stock_count', [[$x, 96]]);
        $this->assertCostState($this->acme, $x['product_id'], 96, 38400, message: 'X after the counts');
        $this->assertCostState($this->acme, $y['product_id'], 48, 19200, message: 'Y after the counts');

        // Bill 1, made before both counts (occurred_at 2026-12-10), posts after them: X 4, Y 3.
        $lines = [
            $this->saleLine($x['product_id'], $x['pack_id'], 4, ['pack_units' => 20]),
            $this->saleLine($y['product_id'], $y['pack_id'], 3, ['pack_units' => 20]),
        ];
        $late = $this->sale($this->device, 1, $lines);
        $this->sendSale($this->device, $late)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertContains($this->postingOf($late['doc_id'])?->status, ['posted', 'posted_flagged']);
        $saleDocument = $this->saleDocumentId($late);

        // X adjusts count 2 only (its latest count it happened before); Y adjusts count 1, its latest.
        // COGS X round(38,400 x 4 / 96) = 1,600; Y round(19,200 x 3 / 48) = 1,200.
        $expected = [
            [$count2, $x['product_id'], $saleDocument, $lines[0]['line_id'], 4, 1600],
            [$count1, $y['product_id'], $saleDocument, $lines[1]['line_id'], 3, 1200],
        ];
        usort($expected, fn ($a, $b) => $a[3] <=> $b[3]);
        $this->assertSame($expected, $this->adjustments());

        $facts = [
            [$lines[0]['line_id'], $x['product_id'], 'COGS', 1600],
            [$lines[0]['line_id'], $x['product_id'], 'COUNT_VARIANCE', -1600],
            [$lines[1]['line_id'], $y['product_id'], 'COGS', 1200],
            [$lines[1]['line_id'], $y['product_id'], 'COUNT_VARIANCE', -1200],
        ];
        sort($facts);
        $this->assertSame($facts, $this->factsOf($saleDocument));
        $this->assertSame(
            [[$x['product_id'], -4], [$x['product_id'], 4], [$y['product_id'], -3], [$y['product_id'], 3]],
            $this->sortedMovementsOf($saleDocument),
        );

        // Net: both balances are their latest counts.
        $this->assertCostState($this->acme, $x['product_id'], 96, 38400, message: 'X after the late bill');
        $this->assertCostState($this->acme, $y['product_id'], 48, 19200, message: 'Y after the late bill');
    }

    public function test_STK_10_last_synced_at_set_on_push_and_state(): void
    {
        $w2 = $this->makeDevice($this->acme, 'W2');
        $syncedAt = fn (array $device) => $this->fixture()->selectOne('select last_synced_at from devices where id = ?', [$device['device_id']])->last_synced_at;
        $syncedSince = fn (array $device, string $since) => $this->fixture()->selectOne(
            "select last_synced_at >= ?::timestamptz - interval '1 second' and last_synced_at <= clock_timestamp() as ok from devices where id = ?",
            [$since, $device['device_id']],
        )->ok;
        $serverNow = fn () => $this->fixture()->selectOne('select clock_timestamp()::text as t')->t;

        $this->assertNull($syncedAt($this->device), 'null until the device first syncs');
        $this->assertNull($syncedAt($w2));

        // A push sets it to the server time, for that device only.
        $before = $serverNow();
        $this->sell($this->device, 1, $this->other, 1);
        $this->assertNotNull($syncedAt($this->device), 'set by a push');
        $this->assertTrue($syncedSince($this->device, $before), 'the server time of the push');
        $this->assertNull($syncedAt($w2), 'another device is untouched');

        // A state call sets it too, even with nothing to push.
        $this->fixture()->update("update devices set last_synced_at = '2026-01-01T00:00:00Z' where id = ?", [$this->device['device_id']]);
        $before = $serverNow();
        $this->state($this->device)->assertOk();
        $this->assertTrue($syncedSince($this->device, $before), 'the server time of the state call');

        $this->state($w2)->assertOk();
        $this->assertNotNull($syncedAt($w2), 'set by a state call');
        $this->assertTrue($syncedSince($w2, $before));

        // A later push moves it on again.
        $this->fixture()->update("update devices set last_synced_at = '2026-01-01T00:00:00Z' where id = ?", [$w2['device_id']]);
        $before = $serverNow();
        $this->sell($w2, 1, $this->other, 1);
        $this->assertTrue($syncedSince($w2, $before), 'moved on by the next push');
    }

    public function test_STK_10_count_requires_owner_or_manager(): void
    {
        $this->counted($this->acme, $this->tablet['product_id'], 50, 20000);
        $owner = $this->makeUser($this->acme, 'owner');
        $before = $this->countRows();

        foreach (['cashier', 'qp'] as $role) {
            $user = $this->makeUser($this->acme, $role);
            $attempts = [
                'stock count' => fn () => $this->postCount($this->acme, $user, 'stock_count', [[$this->tablet, 53]]),
                'opening stock' => fn () => $this->postCount($this->acme, $user, 'opening_stock', [[$this->other, 10]]),
            ];
            foreach ($attempts as $what => $attempt) {
                try {
                    $attempt();
                    $this->fail("A {$role} posted a {$what}.");
                } catch (AuthorizationException) {
                    // expected
                } catch (Throwable $e) {
                    $this->fail("A {$role} posting a {$what}: expected AuthorizationException, got ".$e::class.': '.$e->getMessage());
                }
            }
        }

        $this->assertSame($before, $this->countRows(), 'nothing written');

        // Owners and managers count.
        $this->postCount($this->acme, $owner, 'stock_count', [[$this->tablet, 53]]);
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->other, 10]]);
        $this->assertSame(53, $this->balance($this->acme, $this->tablet['product_id']));
        $this->assertSame(10, $this->balance($this->acme, $this->other['product_id']));
        $this->assertSame([$owner, $this->manager], array_map(
            fn ($r) => $r->created_by_user_id,
            $this->fixture()->select("select created_by_user_id from documents where doc_type in ('stock_count', 'opening_stock') order by id"),
        ));
    }

    public function test_STK_10_count_documents_immutable_for_app_role(): void
    {
        // A count with a late bill fills every count table.
        $this->counted($this->acme, $this->tablet['product_id'], 100, 40000);
        $count = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->tablet, 95]]);
        $this->sell($this->device, 1, $this->tablet, 3);
        $this->assertCount(1, $this->adjustments());

        $tables = ['stock_counts', 'stock_count_lines', 'stock_count_marks', 'stock_count_adjustments', 'documents'];
        foreach ($tables as $table) {
            $grants = DB::selectOne(
                "select has_table_privilege(?, 'SELECT') as s, has_table_privilege(?, 'INSERT') as i, has_table_privilege(?, 'UPDATE') as u,
                        has_table_privilege(?, 'DELETE') as d, has_table_privilege(?, 'TRUNCATE') as t",
                [$table, $table, $table, $table, $table],
            );
            $this->assertSame([true, true, false, false, false], [$grants->s, $grants->i, $grants->u, $grants->d, $grants->t], $table);
        }

        // As the app role, in the tenant's own transaction, a posted count cannot be changed or removed.
        $statements = [
            'update stock_counts set counted_at = now()',
            'update stock_count_lines set counted_units = 0',
            'update stock_count_marks set posted_through_sequence = 0',
            'update stock_count_adjustments set amount_paisa = 0',
            'delete from stock_count_adjustments',
            'delete from stock_count_marks',
            'delete from stock_count_lines',
            'delete from stock_counts',
        ];
        foreach ($statements as $sql) {
            try {
                $this->asUser($this->acme, $this->manager, fn () => DB::statement($sql));
                $this->fail("{$sql} was allowed");
            } catch (QueryException $e) {
                $this->assertStringContainsString('42501', $e->getMessage(), $sql);
            }
        }

        $this->assertSame([[$this->tablet['product_id'], 95, 100, false]], $this->countLinesOf($count));
        $this->assertSame([[$this->device['device_id'], 1, 0]], $this->marksOf($count));
        $this->assertCount(1, $this->adjustments());
    }

    public function test_STK_10_count_tables_isolated_per_tenant(): void
    {
        $bravo = $this->makeTenant('bravo');
        $bravoManager = $this->makeUser($bravo, 'manager');
        $bravoDevice = $this->makeDevice($bravo, 'W1');
        $this->activate($bravo, $this->tablet['product_id'], 9000, 20);

        // Each tenant: a count of a counted product, then a late bill that adjusts it.
        foreach ([[$this->acme, $this->manager, $this->device], [$bravo, $bravoManager, $bravoDevice]] as [$tenant, $user, $device]) {
            $this->counted($tenant, $this->tablet['product_id'], 100, 40000);
            $this->postCount($tenant, $user, 'stock_count', [[$this->tablet, 95]]);
            $this->sell($device, 1, $this->tablet, 3);
        }

        $tables = ['stock_counts', 'stock_count_lines', 'stock_count_marks', 'stock_count_adjustments'];
        foreach ($tables as $table) {
            $flags = $this->fixture()->selectOne(
                "select relrowsecurity, relforcerowsecurity from pg_class where oid = ('public.' || quote_ident(?))::regclass",
                [$table],
            );
            $this->assertTrue($flags->relrowsecurity && $flags->relforcerowsecurity, "{$table}: row-level security enabled and forced");

            $owners = $this->fixture()->select("select distinct tenant_id, legal_entity_id, branch_id from \"{$table}\" order by tenant_id");
            $this->assertSame(
                [[$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']], [$bravo['tenant_id'], $bravo['legal_entity_id'], $bravo['branch_id']]],
                array_map(fn ($r) => [$r->tenant_id, $r->legal_entity_id, $r->branch_id], $owners),
                "{$table}: one row set per tenant, with the user's tenancy",
            );

            // Without context, nothing.
            $this->assertSame([], DB::select("select * from \"{$table}\""), "{$table} returned rows without context");

            // Each tenant sees only its own rows.
            foreach ([[$this->acme, $this->manager], [$bravo, $bravoManager]] as [$tenant, $user]) {
                $visible = $this->asUser($tenant, $user, fn () => DB::select("select distinct tenant_id from \"{$table}\""));
                $this->assertEquals([(object) ['tenant_id' => $tenant['tenant_id']]], $visible, "{$table} leaks another tenant's rows");
            }
        }

        // A tenant's late bill adjusted only its own count.
        $adjusted = $this->fixture()->select(
            'select a.tenant_id as a, c.tenant_id as c, d.tenant_id as d from stock_count_adjustments a
             join stock_counts c on c.tenant_id = a.tenant_id and c.id = a.stock_count_id
             join documents d on d.tenant_id = a.tenant_id and d.id = a.sale_document_id order by a.tenant_id',
        );
        $this->assertSame([[$this->acme['tenant_id']], [$bravo['tenant_id']]], array_map(fn ($r) => array_values(array_unique([$r->a, $r->c, $r->d])), $adjusted));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 95, 38000);
        $this->assertCostState($bravo, $this->tablet['product_id'], 95, 38000);
    }
}

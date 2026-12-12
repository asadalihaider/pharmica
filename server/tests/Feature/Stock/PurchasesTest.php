<?php

namespace Tests\Feature\Stock;

use App\Modules\Stock\Exceptions\ReceivingRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;
use Throwable;

/**
 * Purchases and quick-receives, posted online by an owner or manager through plain services
 * (STK-6; Q-093, Q-095, Q-096). Figures (E8) to (E10) are the provisional worked examples in
 * docs/worked-examples/costing.md: a box of 20 tablets, last trade price Rs 85.00 a box.
 */
class PurchasesTest extends TestCase
{
    use CostingFixtures;
    use SalesFixtures;

    private array $acme;

    private array $device;

    private int $manager;

    private int $supplier;

    /** A box of 20 tablets. */
    private array $tablet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $this->tablet['product_id'], 8500, 20);
    }

    /** Q = 40, V = 16,000, then a quick-receive of 5 boxes at 8,500: Q = 140, V = 58,500. Returns the quick-receive line id. */
    private function quickReceivedFiveBoxes(?array $product = null): int
    {
        $product ??= $this->tablet;
        $this->counted($this->acme, $product['product_id'], 40, 16000);
        $document = $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($product, 5)]));
        $this->assertCostState($this->acme, $product['product_id'], 140, 58500, message: 'after the quick-receive');

        return (int) $this->quickReceiveLinesOf($document)[0]->id;
    }

    /** The invoice for E8 to E10: 5 boxes at Rs 90.00 (45,000), settling the quick-receive line. */
    private function settlingInvoice(int $quickReceiveLineId, string $number = 'INV-1001', ?array $product = null, int $boxes = 5): int
    {
        return $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine($product ?? $this->tablet, $boxes, 9000, quickReceiveLineId: $quickReceiveLineId),
        ], $number));
    }

    /** Calls $post and returns the ReceivingRefused reason; fails if it posts. */
    private function refusal(callable $post): string
    {
        try {
            $post();
        } catch (ReceivingRefused $e) {
            return $e->reason;
        }
        $this->fail('Posted, but should have been refused.');
    }

    /** @return array<string, int> row counts of what receiving writes */
    private function receivingRows(): array
    {
        $counts = [];
        foreach (['documents', 'supplier_invoices', 'supplier_invoice_lines', 'quick_receives', 'quick_receive_lines', 'stock_movements', 'posting_facts', 'document_flags'] as $table) {
            $counts[$table] = $this->fixture()->table($table)->count();
        }

        return $counts;
    }

    public function test_STK_6_quick_receive_at_last_trade_price(): void
    {
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);

        $document = $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->tablet, 5)]));

        $row = $this->fixture()->selectOne('select * from documents where id = ?', [$document]);
        $this->assertSame(['quick_receive', 'back_office', null, $this->manager], [$row->doc_type, $row->source, $row->inbox_id, $row->created_by_user_id]);
        $receive = $this->quickReceiveOf($document);
        $this->assertSame($this->supplier, $receive->supplier_id);
        $this->assertNotNull($receive->received_at);
        $this->assertNull($receive->unmatched_flagged_at);
        $lines = $this->quickReceiveLinesOf($document);
        $this->assertCount(1, $lines);
        $this->assertSame([$this->tablet['product_id'], $this->tablet['pack_id'], 5, 8500], [$lines[0]->product_id, $lines[0]->pack_id, $lines[0]->packs, $lines[0]->rate_paisa]);

        // E8: 100 tablets on the shelf at the last trade price, Rs 85.00 a box: cost 42,500.
        $this->assertSame([[$this->tablet['product_id'], 100]], $this->movementsOf($document));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 140, 58500);
        $this->assertSame([], $this->factCategories($document));

        // An invoice at Rs 92.00 makes that the last trade price for the next quick-receive.
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 1, 9200)]));
        $next = $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->tablet, 2)]));

        $this->assertSame(9200, (int) $this->quickReceiveLinesOf($next)[0]->rate_paisa);
        // 140 + 20 + 40 tablets; 58,500 + 9,200 + 18,400.
        $this->assertCostState($this->acme, $this->tablet['product_id'], 200, 86100);
    }

    public function test_STK_6_quick_receive_new_product_uses_catalog_trade_price(): void
    {
        $new = $this->makeProduct('Zinnat 500mg', 20, 40000);
        $this->fixture()->update('update packs set catalog_trade_price_paisa = 8800 where id = ?', [$new['pack_id']]);
        // Another tenant's trade price for the product is not this branch's.
        $bravo = $this->makeTenant('bravo');
        $this->activate($bravo, $new['product_id'], 7000, 20);

        $document = $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($new, 2)]));

        $this->assertSame(8800, (int) $this->quickReceiveLinesOf($document)[0]->rate_paisa);
        $this->assertSame([[$new['product_id'], 40]], $this->movementsOf($document));
        $this->assertSame(40, $this->balance($this->acme, $new['product_id']));
        // Uncounted: the rate is the receipt's (17,600, 40), no value kept (STK-7).
        $cost = $this->costRow($this->acme, $new['product_id']);
        $this->assertFalse($cost->counted);
        $this->assertSame([17600, 40], [(int) $cost->rate_amount_paisa, (int) $cost->rate_units]);
        $this->assertSame(0, (int) $cost->value_paisa);
    }

    public function test_STK_6_true_up_all_to_average_when_on_hand_covers(): void
    {
        $quickLine = $this->quickReceivedFiveBoxes();

        // E8: a sale of 30, COGS = round(58,500 x 30 / 140) = round(12,535.71) = 12,536.
        $sale = $this->sell($this->device, 1, $this->tablet, 30);
        $this->assertSame([12536], $this->cogsOf($sale));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 110, 45964, message: 'after the sale');

        $invoice = $this->settlingInvoice($quickLine);

        // D = 45,000 - 42,500 = 2,500; H = 110 >= 100: QUICK_RECEIVE_TRUE_UP = round(2,500 x 100 / 100) = 2,500; COST_VARIANCE 0.
        $this->assertSame([2500], $this->factAmounts($invoice, 'QUICK_RECEIVE_TRUE_UP'));
        $this->assertSame(['QUICK_RECEIVE_TRUE_UP'], $this->factCategories($invoice));
        $this->assertSame([], $this->movementsOf($invoice), 'the stock is already on the shelf');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 110, 48464, message: 'after the invoice');
        $this->assertSame($quickLine, $this->fixture()->selectOne(
            'select l.quick_receive_line_id from supplier_invoice_lines l join supplier_invoices i on i.tenant_id = l.tenant_id and i.id = l.supplier_invoice_id where i.document_id = ?',
            [$invoice],
        )->quick_receive_line_id);
    }

    public function test_STK_6_true_up_split_when_on_hand_below_quick_received(): void
    {
        $quickLine = $this->quickReceivedFiveBoxes();

        // E9: 80 sold first, COGS = round(58,500 x 80 / 140) = round(33,428.57) = 33,429.
        $sale = $this->sell($this->device, 1, $this->tablet, 80);
        $this->assertSame([33429], $this->cogsOf($sale));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 60, 25071, message: 'after the sale');

        $invoice = $this->settlingInvoice($quickLine);

        // D = 2,500, H = 60: QUICK_RECEIVE_TRUE_UP = round(2,500 x 60 / 100) = 1,500; COST_VARIANCE = 1,000.
        $this->assertSame([1500], $this->factAmounts($invoice, 'QUICK_RECEIVE_TRUE_UP'));
        $this->assertSame([1000], $this->factAmounts($invoice, 'COST_VARIANCE'));
        $this->assertCount(2, $this->factCategories($invoice));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 60, 26571, message: 'after the invoice');
    }

    public function test_STK_6_true_up_all_variance_when_nothing_on_hand(): void
    {
        $quickLine = $this->quickReceivedFiveBoxes();

        // E10: everything sold, H = 0. COGS = round(58,500 x 140 / 140) = 58,500.
        $sale = $this->sell($this->device, 1, $this->tablet, 140);
        $this->assertSame([58500], $this->cogsOf($sale));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 0, 0, message: 'after the sale');

        $invoice = $this->settlingInvoice($quickLine);

        // QUICK_RECEIVE_TRUE_UP = 0 (not written); COST_VARIANCE = 2,500.
        $this->assertSame([2500], $this->factAmounts($invoice, 'COST_VARIANCE'));
        $this->assertSame(['COST_VARIANCE'], $this->factCategories($invoice));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 0, 0, message: 'after the invoice');

        // H negative: the same. A second product sold 150 offline after its quick-receive: H = -10.
        $other = $this->makeProduct('Zinnat 500mg', 20, 40000);
        $this->activate($this->acme, $other['product_id'], 8500, 20);
        $otherLine = $this->quickReceivedFiveBoxes($other);
        $otherSale = $this->sell($this->device, 2, $other, 150, offline: true);
        $this->assertSame([62679], $this->cogsOf($otherSale), 'round(58,500 x 150 / 140) = round(62,678.57)');
        $this->assertSame(-10, $this->balance($this->acme, $other['product_id']));

        $otherInvoice = $this->settlingInvoice($otherLine, 'INV-1002', $other);

        $this->assertSame([2500], $this->factAmounts($otherInvoice, 'COST_VARIANCE'));
        $this->assertSame(['COST_VARIANCE'], $this->factCategories($otherInvoice));
        $this->assertSame(-10, $this->balance($this->acme, $other['product_id']));
    }

    public function test_STK_6_invoice_extra_units_received_normally(): void
    {
        $quickLine = $this->quickReceivedFiveBoxes();

        // 6 boxes at 9,000 settle the 5 quick-received: the 5 true up (45,000 - 42,500 = 2,500, H = 140),
        // the sixth (20 tablets, 9,000) is received as a normal receipt.
        $invoice = $this->settlingInvoice($quickLine, boxes: 6);

        $this->assertSame([[$this->tablet['product_id'], 20]], $this->movementsOf($invoice));
        $this->assertSame([2500], $this->factAmounts($invoice, 'QUICK_RECEIVE_TRUE_UP'));
        $this->assertSame(['QUICK_RECEIVE_TRUE_UP'], $this->factCategories($invoice));
        // 58,500 + 2,500 + 9,000.
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 70000);
    }

    public function test_STK_6_invoice_short_of_quick_receive_refused(): void
    {
        $quickLine = $this->quickReceivedFiveBoxes();
        $before = $this->receivingRows();

        // 4 boxes cannot settle 5 quick-received: correct the shelf with a count instead (Q-095).
        $this->assertSame('short_of_quick_receive', $this->refusal(fn () => $this->settlingInvoice($quickLine, boxes: 4)));

        $this->assertSame($before, $this->receivingRows(), 'nothing written');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 140, 58500);

        // The refused invoice did not use up the line.
        $invoice = $this->settlingInvoice($quickLine);
        $this->assertSame([2500], $this->factAmounts($invoice, 'QUICK_RECEIVE_TRUE_UP'));
    }

    public function test_STK_6_quick_receive_line_settled_once(): void
    {
        $quickLine = $this->quickReceivedFiveBoxes();
        $this->settlingInvoice($quickLine, 'INV-1001');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 140, 61000, message: 'after the first settlement');
        $before = $this->receivingRows();

        $this->assertSame('quick_receive_line_settled', $this->refusal(fn () => $this->settlingInvoice($quickLine, 'INV-1002')));

        $this->assertSame($before, $this->receivingRows(), 'nothing written');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 140, 61000, message: 'after the refusal');
        $this->assertSame(1, $this->fixture()->table('supplier_invoice_lines')->where('quick_receive_line_id', $quickLine)->count());
    }

    public function test_STK_6_unmatched_quick_receive_flagged_after_48_hours_once(): void
    {
        // The job is scheduled hourly (Q-095); inbox:sweep shows the schedule is loaded.
        $events = collect(app(Schedule::class)->events());
        $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e->command, 'inbox:sweep')), 'schedule loaded');
        $job = $events->filter(fn ($e) => str_contains((string) $e->command, 'stock:flag-unmatched-quick-receives'));
        $this->assertCount(1, $job, 'stock:flag-unmatched-quick-receives is scheduled');
        $this->assertMatchesRegularExpression('/^\d{1,2} \* \* \* \*$/', $job->first()->expression, 'hourly');

        $receive = fn (array $tenant, int $user, int $supplier, array $product) => $this->postQuickReceive($tenant, $user, $this->quickReceive($supplier, [$this->quickReceiveLine($product, 1)]));
        $age = fn (int $document, int $hours) => $this->fixture()->update(
            'update quick_receives set received_at = now() - make_interval(hours => ?) where document_id = ?',
            [$hours, $document],
        );

        $young = $receive($this->acme, $this->manager, $this->supplier, $this->tablet);
        $unmatched = $receive($this->acme, $this->manager, $this->supplier, $this->tablet);
        $settled = $receive($this->acme, $this->manager, $this->supplier, $this->tablet);
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine($this->tablet, 1, 8500, quickReceiveLineId: (int) $this->quickReceiveLinesOf($settled)[0]->id),
        ]));
        $bravo = $this->makeTenant('bravo');
        $this->activate($bravo, $this->tablet['product_id'], 8500, 20);
        $bravoUnmatched = $receive($bravo, $this->makeUser($bravo, 'owner'), $this->makeSupplier($bravo), $this->tablet);

        $age($young, 47);
        foreach ([$unmatched, $settled, $bravoUnmatched] as $document) {
            $age($document, 49);
        }

        $this->artisan('stock:flag-unmatched-quick-receives')->assertSuccessful();
        $this->artisan('stock:flag-unmatched-quick-receives')->assertSuccessful();

        $this->assertSame([], $this->flagsOfDocument($young), 'under 48 hours');
        $this->assertSame(['QUICK_RECEIVE_UNMATCHED'], $this->flagsOfDocument($unmatched), 'flagged once');
        $this->assertSame([], $this->flagsOfDocument($settled), 'matched by an invoice');
        $this->assertSame(['QUICK_RECEIVE_UNMATCHED'], $this->flagsOfDocument($bravoUnmatched), 'every tenant');
        $flag = $this->fixture()->selectOne('select * from document_flags where document_id = ?', [$unmatched]);
        $this->assertNull($flag->line_id, 'a document-level flag');
        $this->assertSame([$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']], [$flag->tenant_id, $flag->legal_entity_id, $flag->branch_id]);
        $this->assertNotNull($this->quickReceiveOf($unmatched)->unmatched_flagged_at);
        $this->assertNotNull($this->quickReceiveOf($bravoUnmatched)->unmatched_flagged_at);
        $this->assertNull($this->quickReceiveOf($young)->unmatched_flagged_at);
        $this->assertNull($this->quickReceiveOf($settled)->unmatched_flagged_at);

        // Once it is 48 hours old, the young one is flagged too; the others are not flagged again.
        $age($young, 49);
        $this->artisan('stock:flag-unmatched-quick-receives')->assertSuccessful();

        $this->assertSame(['QUICK_RECEIVE_UNMATCHED'], $this->flagsOfDocument($young));
        $this->assertSame(3, $this->fixture()->table('document_flags')->where('code', 'QUICK_RECEIVE_UNMATCHED')->count());
    }

    public function test_STK_6_duplicate_invoice_refused(): void
    {
        $line = fn () => [$this->invoiceLine($this->tablet, 1, 9000)];
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, $line(), 'INV-7', '2026-12-10'));
        $before = $this->receivingRows();

        // Same supplier, number and date (Q-096).
        $this->assertSame('duplicate_invoice', $this->refusal(
            fn () => $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, $line(), 'INV-7', '2026-12-10')),
        ));
        $this->assertSame($before, $this->receivingRows(), 'nothing written');
        $this->assertSame(20, $this->balance($this->acme, $this->tablet['product_id']));

        // A different date or a different supplier is not a duplicate.
        $other = $this->makeSupplier($this->acme, 'Premier Sales');
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, $line(), 'INV-7', '2026-12-11'));
        $this->postPurchase($this->acme, $this->manager, $this->invoice($other, $line(), 'INV-7', '2026-12-10'));
        $this->assertSame(3, $this->fixture()->table('supplier_invoices')->count());
        $this->assertSame(60, $this->balance($this->acme, $this->tablet['product_id']));
    }

    public function test_STK_6_reissue_confirmed_by_manager_accepted(): void
    {
        $owner = $this->makeUser($this->acme, 'owner');
        $line = fn () => [$this->invoiceLine($this->tablet, 1, 9000)];
        $original = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, $line(), 'INV-7', '2026-12-10'));

        $reissue = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, $line(), 'INV-7', '2026-12-10', reissue: true));
        $again = $this->postPurchase($this->acme, $owner, $this->invoice($this->supplier, $line(), 'INV-7', '2026-12-10', reissue: true));

        $confirmedBy = fn (int $document) => $this->fixture()->selectOne('select reissue_confirmed_by_user_id as u from supplier_invoices where document_id = ?', [$document])->u;
        $this->assertNull($confirmedBy($original));
        $this->assertSame($this->manager, $confirmedBy($reissue));
        $this->assertSame($owner, $confirmedBy($again));
        $this->assertSame([[$this->tablet['product_id'], 20]], $this->movementsOf($reissue), 'a re-issue posts like any invoice');
        $this->assertSame(60, $this->balance($this->acme, $this->tablet['product_id']));

        // Without the confirmation it is still a duplicate.
        $this->assertSame('duplicate_invoice', $this->refusal(
            fn () => $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, $line(), 'INV-7', '2026-12-10')),
        ));
    }

    public function test_STK_6_invoice_updates_trade_price(): void
    {
        $tradePrice = fn () => (array) $this->fixture()->selectOne(
            'select trade_price_paisa, trade_price_units from tenant_products where tenant_id = ? and branch_id = ? and product_id = ?',
            [$this->acme['tenant_id'], $this->acme['branch_id'], $this->tablet['product_id']],
        );
        $this->assertSame(['trade_price_paisa' => 8500, 'trade_price_units' => 20], $tradePrice());

        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 5, 9000, bonusPacks: 1, discountPaisa: 2250, taxPaisa: 427)]));

        // The billed rate per pack, before bonus, discount and tax (Q-093).
        $this->assertSame(['trade_price_paisa' => 9000, 'trade_price_units' => 20], $tradePrice());

        // Billed by the strip of 10: the trade price is that pack's rate for its units.
        $strip = $this->fixture()->selectOne(
            'insert into packs (product_id, pack_units, conversion_version, reference_mrp_paisa) values (?, 10, 1, 15000) returning id',
            [$this->tablet['product_id']],
        )->id;
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine(['product_id' => $this->tablet['product_id'], 'pack_id' => $strip], 3, 4600),
        ], 'INV-1002'));

        $this->assertSame(['trade_price_paisa' => 4600, 'trade_price_units' => 10], $tradePrice());
        $this->assertSame(150, $this->balance($this->acme, $this->tablet['product_id']), '120 + 30 tablets');
    }

    public function test_STK_6_receiving_requires_owner_or_manager(): void
    {
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);
        $owner = $this->makeUser($this->acme, 'owner');
        $before = $this->receivingRows();

        foreach (['cashier', 'qp'] as $role) {
            $user = $this->makeUser($this->acme, $role);
            $attempts = [
                'purchase' => fn () => $this->postPurchase($this->acme, $user, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 1, 9000)], "INV-{$role}")),
                'quick-receive' => fn () => $this->postQuickReceive($this->acme, $user, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->tablet, 1)])),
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

        $this->assertSame($before, $this->receivingRows(), 'nothing written');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 40, 16000);

        // Owners and managers receive.
        $this->postPurchase($this->acme, $owner, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 1, 9000)], 'INV-owner'));
        $this->postQuickReceive($this->acme, $owner, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->tablet, 1)]));
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 1, 9000)], 'INV-manager'));
        $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->tablet, 1)]));
        $this->assertSame(120, $this->balance($this->acme, $this->tablet['product_id']));
    }
}

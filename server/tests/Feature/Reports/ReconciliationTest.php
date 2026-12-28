<?php

namespace Tests\Feature\Reports;

use App\Modules\Returns\Quarantine;
use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Data\SupplierReturnLineData;
use App\Modules\Stock\SupplierPayments;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ReportFixtures;
use Tests\Support\ReturnFixtures;
use Tests\TestCase;

/**
 * Nightly reconciliation (slice 14; ACC-2, STK-1, STK-3; Q-037, Q-183; core-tables.md section
 * 19e).
 *
 * Service surface chosen for these tests: `App\Modules\Reconciliation\Reconciliation::run(string
 * $trigger, ?User $by = null)`, inside a tenant transaction, stores one `reconciliation_runs` row
 * per branch with its `reconciliation_differences` (check, subject, expected, found). The command
 * `reconcile:nightly` closes due days (Asia/Karachi), then reconciles every tenant, logs each
 * difference at error level and fails when there is any.
 *
 * Differences are corrupted through the fixture connection, which is not subject to the
 * application role's grants.
 */
class ReconciliationTest extends TestCase
{
    use CostingFixtures;
    use CountFixtures;
    use DeviceFixtures;
    use LedgerFixtures;
    use ReportFixtures;
    use ReturnFixtures;

    private array $acme;

    private array $device;

    private int $manager;

    private int $supplier;

    private int $customer;

    private array $brufen;

    private array $panadol;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->customer = $this->makeCustomer($this->acme);
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->panadol = $this->makeProduct('Panadol 500mg', 20, 600);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->activate($this->acme, $this->panadol['product_id'], 450, 20);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function asManager(\Closure $call): mixed
    {
        return $this->asUser($this->acme, $this->manager, $call);
    }

    private function sellNow(array $product, int $units, array $body = []): array
    {
        $line = $this->saleLine($product['product_id'], $product['pack_id'], $units);

        return $this->push($this->device, $this->sale($this->device, ++$this->sequence, [$line], [], $body));
    }

    /**
     * Stock built through documents only, so a replay starts from nothing: opening stock, a
     * purchase, a quick-receive settled by an invoice with extra units, sales (two lines of one
     * product in one bill), a return into quarantine released and another written off, an exchange,
     * a void, a return to the distributor part-cancelled and credited, a recount, and sales posted
     * after the count that move back against it. Panadol stays uncounted.
     */
    private function history(): void
    {
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine($this->brufen, 10, 900, bonusPacks: 1, discountPaisa: 50, taxPaisa: 33),
            $this->invoiceLine($this->panadol, 3, 470),
        ], 'INV-1'));
        $quick = $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->brufen, 5), $this->quickReceiveLine($this->panadol, 2)]));

        $twoLines = $this->sale($this->device, ++$this->sequence, [
            $this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], 7),
            $this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], 6),
        ]);
        $this->push($this->device, $twoLines);
        $panadolSale = $this->sellNow($this->panadol, 15);
        $toVoid = $this->sellNow($this->brufen, 9);

        [$released, $writtenOff] = [$twoLines['body']['lines'][0]['line_id'], $twoLines['body']['lines'][1]['line_id']];
        $return = $this->push($this->device, $this->returnDoc($this->device, ++$this->sequence, $twoLines, [
            $this->returnedLine($released, 3, 300),
            $this->returnedLine($writtenOff, 2, 200),
        ]));
        $this->push($this->device, $this->returnDoc($this->device, ++$this->sequence, $panadolSale, [$this->returnedLine($panadolSale['body']['lines'][0]['line_id'], 4, 120)], [
            'new_lines' => [$this->saleLine($this->panadol['product_id'], $this->panadol['pack_id'], 5, ['line_amount_paisa' => 150])],
        ]));
        $this->push($this->device, $this->reversalDoc($this->device, ++$this->sequence, 'sale_cancel', $toVoid, [['method' => 'cash', 'amount_paisa' => -900]]));

        $lots = $this->returnLinesOf($return['doc_id']);
        $this->asManager(function (User $u) use ($lots) {
            app(Quarantine::class)->release((int) $lots[0]->id, $u);
            app(Quarantine::class)->writeOff((int) $lots[1]->id, $u);
        });

        $quickLines = $this->quickReceiveLinesOf($quick);
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine($this->brufen, 7, 850, quickReceiveLineId: (int) $quickLines[0]->id),
            $this->invoiceLine($this->panadol, 2, 480, quickReceiveLineId: (int) $quickLines[1]->id),
        ], 'INV-2'));

        $this->asManager(function (User $u) {
            $returns = app(SupplierReturns::class);
            $document = $returns->send(new SupplierReturnData($this->supplier, [
                new SupplierReturnLineData(productId: $this->brufen['product_id'], reason: 'expired', packId: $this->brufen['pack_id'], packs: 3),
                new SupplierReturnLineData(productId: $this->panadol['product_id'], reason: 'damaged', packId: $this->panadol['pack_id'], packs: 1),
            ]), $u);
            $lines = DB::select('select l.id from supplier_return_lines l join supplier_returns r on r.id = l.supplier_return_id where r.document_id = ? order by l.id', [$document]);
            $returns->cancel((int) $lines[0]->id, 7, $u);
            $returns->credit((int) $lines[0]->id, 1_700, 0, 'CN-1', '2026-12-14', $u);
            $returns->cancel((int) $lines[1]->id, 20, $u);
        });

        $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->brufen, 150]]);
        // Bills from before the count, posted after it: they move back against the count.
        $this->sellNow($this->brufen, 4);
        $this->sellNow($this->brufen, 1);
    }

    public function test_ACC_2_stock_value_replay_matches_cost_state(): void
    {
        $this->history();

        $brufen = $this->costRow($this->acme, $this->brufen['product_id']);
        $this->assertTrue((bool) $brufen->counted);
        $this->assertGreaterThan(0, (int) $brufen->value_paisa);
        $this->assertNotNull($this->costRow($this->acme, $this->panadol['product_id']), 'Panadol has a rate from its receipts');

        $this->assertSame([], $this->reconcile($this->acme));
    }

    /** A first count keeps the rate it valued its units at, so a count of 0 replays too (Q-265). */
    public function test_ACC_2_first_count_of_zero_is_no_difference(): void
    {
        $count = $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 0], [$this->panadol, 40]]);

        $lines = $this->fixture()->select(
            'select l.product_id, l.rate_amount_paisa, l.rate_units from stock_count_lines l join stock_counts c on c.tenant_id = l.tenant_id and c.id = l.stock_count_id
             where c.document_id = ? order by l.product_id', [$count]);
        $this->assertSame([[800, 10], [450, 20]], array_map(fn ($l) => [(int) $l->rate_amount_paisa, (int) $l->rate_units], $lines));

        // The trade price changes afterwards: the count keeps the one it used.
        $this->fixture()->update('update tenant_products set trade_price_paisa = 999 where product_id = ?', [$this->brufen['product_id']]);
        $this->assertSame([], $this->checksWithDifferences($this->acme));

        // A later count keeps no rate, and stock arriving after the zero count still replays.
        $again = $this->postCount($this->acme, $this->manager, 'stock_count', [[$this->brufen, 30]]);
        $this->assertNull($this->fixture()->selectOne(
            'select l.rate_units from stock_count_lines l join stock_counts c on c.tenant_id = l.tenant_id and c.id = l.stock_count_id where c.document_id = ?', [$again])->rate_units);
        $this->assertSame([], $this->checksWithDifferences($this->acme));
    }

    /** A line from before the rate was kept: the replay uses the trade price today (Q-265). */
    public function test_ACC_2_first_count_without_a_kept_rate_uses_the_trade_price(): void
    {
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 0]]);
        $this->fixture()->update('update stock_count_lines set rate_amount_paisa = null, rate_units = null');

        $this->assertSame([], $this->checksWithDifferences($this->acme));
    }

    public function test_ACC_2_stock_value_difference_reported(): void
    {
        $this->history();
        $this->fixture()->update('update product_costs set value_paisa = value_paisa + 7 where product_id = ?', [$this->brufen['product_id']]);
        $this->fixture()->update('update product_costs set rate_amount_paisa = rate_amount_paisa + 1 where product_id = ?', [$this->panadol['product_id']]);

        $differences = $this->reconcile($this->acme);

        $this->assertSame(['stock_value'], $this->checksWithDifferences($this->acme));
        $this->assertSame(["product {$this->brufen['product_id']}", "product {$this->panadol['product_id']}"], array_column($differences, 1));
    }

    public function test_ACC_2_stock_quantity_difference_reported(): void
    {
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
        $this->fixture()->update("update stock_balances set quantity_base_units = 97 where product_id = ? and stock_state = 'saleable'", [$this->brufen['product_id']]);

        $differences = $this->reconcile($this->acme);

        $this->assertContains(['stock_quantity', "product {$this->brufen['product_id']} saleable", '100', '97'], $differences);
    }

    public function test_ACC_2_lot_difference_reported(): void
    {
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
        $sale = $this->sellNow($this->brufen, 5);
        $this->push($this->device, $this->returnDoc($this->device, ++$this->sequence, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 2, 200)]));
        $this->assertSame([], $this->reconcile($this->acme));

        // Quarantine stock that no lot holds: a movement and its balance, with no return line.
        $document = (int) $this->fixture()->selectOne("select id from documents where doc_type = 'return'")->id;
        $this->fixture()->insert(
            "insert into stock_movements (tenant_id, legal_entity_id, branch_id, product_id, stock_state, quantity_base_units, document_id, occurred_at, business_date, posted_at)
             values (?, ?, ?, ?, 'quarantine', 1, ?, now(), current_date, now())",
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $this->brufen['product_id'], $document],
        );
        $this->fixture()->update("update stock_balances set quantity_base_units = 3 where product_id = ? and stock_state = 'quarantine'", [$this->brufen['product_id']]);

        $this->assertSame([['lots', "product {$this->brufen['product_id']} quarantine", '3', '2']], $this->reconcile($this->acme));
    }

    public function test_ACC_2_khata_difference_reported(): void
    {
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
        $sale = $this->sellNow($this->brufen, 3, [
            'customer' => $this->existingCustomer($this->customer),
            'tenders' => [['method' => 'udhaar', 'amount_paisa' => 300]],
        ]);
        $this->push($this->device, $this->khataPayment($this->device, ++$this->sequence, $this->customer, 100));
        $this->assertSame([], $this->reconcile($this->acme));

        $this->fixture()->update('update khata_balances set balance_paisa = 250 where customer_id = ?', [$this->customer]);
        $this->assertSame([['khata', "customer {$this->customer}", '200', '250']], $this->reconcile($this->acme));

        // An entry that does not match its document.
        $this->fixture()->update('update khata_balances set balance_paisa = 210 where customer_id = ?', [$this->customer]);
        $this->fixture()->update('update khata_entries set amount_paisa = 310 where amount_paisa = 300');
        $document = $this->documentOf($sale['doc_id'])->id;
        $this->assertSame([['khata', "document {$document}", '300', '310']], $this->reconcile($this->acme));
    }

    public function test_ACC_2_distributor_difference_reported(): void
    {
        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->brufen, 10, 800)]));
        $this->asManager(fn (User $u) => app(SupplierPayments::class)->record($this->supplier, 3_000, '2026-12-14', 'cash', null, $u));
        $this->assertSame([], $this->reconcile($this->acme));

        $this->fixture()->update('update supplier_balances set balance_paisa = 4_000');
        $this->assertSame([['distributor', "supplier {$this->supplier}", '5000', '4000']], $this->reconcile($this->acme));

        $this->fixture()->update('update supplier_balances set balance_paisa = 4_900');
        $this->fixture()->update('update supplier_entries set amount_paisa = 7_900 where document_id = ?', [$purchase]);
        $this->assertSame([['distributor', "document {$purchase}", '8000', '7900']], $this->reconcile($this->acme));
    }

    public function test_ACC_2_shift_closing_difference_reported(): void
    {
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
        $shift = $this->newShift();
        $in = $this->inShift($shift, '2026-12-14');
        $this->push($this->device, $this->sale($this->device, 1, [$this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], 3)], $in));
        $this->push($this->device, $this->sale($this->device, 2, [$this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], 2)], $in, [
            'tenders' => [['method' => 'card', 'amount_paisa' => 200, 'reference' => 'C-1']],
        ]));
        $this->push($this->device, $this->payout($this->device, 3, ['amount_paisa' => 50], $in));
        // The counter's closing says card 250 and expects 10,300 cash; the posted documents say
        // card 200 and 10,250 (float 10,000 + 300 cash - 50 pay-out).
        $this->push($this->device, $this->shiftClose($this->device, 4, [
            'expected_cash_paisa' => 10_300, 'counted_cash_paisa' => 10_300,
            'tender_totals' => [['method' => 'cash', 'amount_paisa' => 300], ['method' => 'card', 'amount_paisa' => 250]],
            'sale_count' => 2, 'payout_total_paisa' => 50,
        ], $in));

        $this->assertSame([
            ['shift_closing', "shift {$shift} expected cash", '10250', '10300'],
            ['shift_closing', "shift {$shift} card", '200', '250'],
        ], $this->reconcile($this->acme));
    }

    public function test_ACC_2_clean_store_has_no_differences(): void
    {
        $this->history();
        $shift = $this->newShift();
        $in = $this->inShift($shift, '2026-12-14');
        $this->push($this->device, $this->sale($this->device, ++$this->sequence, [$this->saleLine($this->panadol['product_id'], $this->panadol['pack_id'], 2)], $in, [
            'customer' => $this->existingCustomer($this->customer),
            'tenders' => [['method' => 'cash', 'amount_paisa' => 50], ['method' => 'udhaar', 'amount_paisa' => 150]],
        ]));
        $this->push($this->device, $this->khataPayment($this->device, ++$this->sequence, $this->customer, 100, ['method' => 'easypaisa', 'reference' => 'E-1'], $in));
        $this->push($this->device, $this->shiftClose($this->device, ++$this->sequence, [
            'expected_cash_paisa' => 10_050, 'counted_cash_paisa' => 10_050,
            'tender_totals' => [['method' => 'cash', 'amount_paisa' => 50], ['method' => 'udhaar', 'amount_paisa' => 150]],
            'sale_count' => 1,
        ], $in));
        $this->asManager(fn (User $u) => app(SupplierPayments::class)->record($this->supplier, 1_000, '2026-12-14', 'bank', 'TRX-1', $u));

        $this->assertSame([], $this->reconcile($this->acme));
        $run = $this->fixture()->selectOne('select * from reconciliation_runs');
        $this->assertSame(['nightly', 0], [$run->trigger, (int) $run->difference_count]);
    }

    public function test_ACC_2_never_corrects_and_exits_non_zero(): void
    {
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
        $this->fixture()->update("update stock_balances set quantity_base_units = 97 where product_id = ? and stock_state = 'saleable'", [$this->brufen['product_id']]);
        $bravo = $this->makeTenant('bravo');

        Log::spy();
        $this->artisan('reconcile:nightly')->assertFailed();

        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => str_contains($message, 'Reconciliation difference')
            && $context['tenant_id'] === $this->acme['tenant_id'] && $context['check'] === 'stock_quantity');
        $this->assertSame(97, $this->balance($this->acme, $this->brufen['product_id']), 'reported, never corrected');
        $this->assertSame(1, (int) $this->fixture()->selectOne('select difference_count from reconciliation_runs where tenant_id = ?', [$this->acme['tenant_id']])->difference_count);
        $this->assertSame(0, (int) $this->fixture()->selectOne('select difference_count from reconciliation_runs where tenant_id = ?', [$bravo['tenant_id']])->difference_count);
    }

    public function test_ACC_2_nightly_closes_days_then_reconciles(): void
    {
        $shift = $this->newShift();
        $this->push($this->device, $this->payout($this->device, 1, ['amount_paisa' => 50], $this->inShift($shift, '2026-12-14')));
        $this->push($this->device, $this->shiftClose($this->device, 2, [
            'expected_cash_paisa' => 9_950, 'counted_cash_paisa' => 9_950, 'tender_totals' => [], 'sale_count' => 0, 'payout_total_paisa' => 50,
        ], $this->inShift($shift, '2026-12-14', '22:00:00')));

        $this->artisan('reconcile:nightly')->assertSuccessful();

        $this->assertSame([['business_date' => '2026-12-14', 'closed_by' => 'all_shifts_closed', 'open_shifts' => []]], $this->closedDays($this->acme));
        $this->assertSame(1, (int) $this->fixture()->selectOne('select count(*) as n from reconciliation_runs')->n);
        $this->assertSame('nightly', $this->fixture()->selectOne('select trigger from reconciliation_runs')->trigger);
    }
}

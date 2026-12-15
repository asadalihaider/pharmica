<?php

namespace Tests\Feature\Stock;

use App\Modules\Ledger\SupplierLedger;
use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Data\SupplierReturnLineData;
use App\Modules\Stock\SupplierPayments;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\ReportFixtures;
use Tests\TestCase;

/**
 * The distributor sub-ledger and payments to distributors (slice 14; ACC-1, D9; Q-177, Q-182;
 * core-tables.md section 19e).
 *
 * Service surface chosen for these tests:
 * - `App\Modules\Stock\SupplierPayments::record(int $supplierId, int $amountPaisa, string $paidOn,
 *   string $method, ?string $reference, User $by): int` posts a `supplier_payment` document and
 *   returns its id; an amount of 0 or less, or a date after today, throws InvalidArgumentException;
 *   a user other than an owner or manager gets AuthorizationException;
 * - `App\Modules\Reports\Reports::dues(User)` (supplier, balance_paisa, last_payment_on,
 *   last_payment_paisa) and `statement(int $supplierId, User)` (date, kind, reference,
 *   amount_paisa, balance_paisa);
 * - `App\Modules\Ledger\SupplierLedger::BACKFILL_SQL`, the migration's back-fill of entries for
 *   purchases and credits posted before it.
 */
class SupplierLedgerTest extends TestCase
{
    use CostingFixtures;
    use CountFixtures;
    use DeviceFixtures;
    use ReportFixtures;

    private array $acme;

    private int $manager;

    private int $supplier;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function balanceOf(int $supplierId): ?int
    {
        $row = $this->fixture()->selectOne('select balance_paisa from supplier_balances where supplier_id = ?', [$supplierId]);

        return $row === null ? null : (int) $row->balance_paisa;
    }

    /** @return list<array{0: string, 1: int}> (doc_type, amount) of the supplier's entries */
    private function entriesOf(int $supplierId): array
    {
        return array_map(fn ($e) => [$e->doc_type, (int) $e->amount_paisa], $this->fixture()->select(
            'select d.doc_type, e.amount_paisa from supplier_entries e join documents d on d.id = e.document_id where e.supplier_id = ? order by e.id',
            [$supplierId],
        ));
    }

    private function pay(int $amount, string $paidOn = '2026-12-14', string $method = 'cheque', ?string $reference = 'CHQ-118', ?int $userId = null): int
    {
        return $this->asUser($this->acme, $userId ?? $this->manager, fn (User $u) => app(SupplierPayments::class)->record($this->supplier, $amount, $paidOn, $method, $reference, $u));
    }

    /** 10 boxes at Rs 8.00 less 100 discount plus 45 tax, 1 bonus box: billed 7,945. */
    private function purchase(string $number = 'INV-1'): int
    {
        return $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine($this->brufen, 10, 800, bonusPacks: 1, discountPaisa: 100, taxPaisa: 45),
        ], $number));
    }

    private function creditedReturn(int $credit): int
    {
        return $this->asUser($this->acme, $this->manager, function (User $u) use ($credit) {
            $returns = app(SupplierReturns::class);
            $document = $returns->send(new SupplierReturnData($this->supplier, [new SupplierReturnLineData(productId: $this->brufen['product_id'], reason: 'expired', packId: $this->brufen['pack_id'], packs: 2)]), $u);
            $lineId = (int) DB::selectOne('select l.id from supplier_return_lines l join supplier_returns r on r.id = l.supplier_return_id where r.document_id = ?', [$document])->id;

            return $returns->credit($lineId, $credit, 0, 'CN-9', '2026-12-14', $u);
        });
    }

    public function test_ACC_1_invoice_adds_to_distributor_balance(): void
    {
        $this->purchase();

        $this->assertSame([['purchase', 7_945]], $this->entriesOf($this->supplier));
        $this->assertSame(7_945, $this->balanceOf($this->supplier));

        // A registered store owes the same bill: the tax is recoverable, but still billed.
        $this->setTaxProfile($this->acme, 'registered');
        $this->purchase('INV-2');
        $this->assertSame(15_890, $this->balanceOf($this->supplier));
    }

    public function test_ACC_1_credit_takes_off_distributor_balance(): void
    {
        $this->purchase();
        $credit = $this->creditedReturn(1_500);

        $this->assertSame([['purchase', 7_945], ['supplier_return_credit', -1_500]], $this->entriesOf($this->supplier));
        $this->assertSame(6_445, $this->balanceOf($this->supplier));
        $this->assertSame($credit, (int) $this->fixture()->selectOne('select document_id from supplier_entries order by id desc limit 1')->document_id);

        // A credit of zero writes no entry.
        $this->creditedReturn(0);
        $this->assertCount(2, $this->entriesOf($this->supplier));
    }

    public function test_ACC_1_supplier_payment_takes_off_balance(): void
    {
        $this->purchase();
        $document = $this->pay(5_000);

        $this->assertSame('supplier_payment', $this->fixture()->selectOne('select doc_type from documents where id = ?', [$document])->doc_type);
        $payment = $this->fixture()->selectOne('select * from supplier_payments where document_id = ?', [$document]);
        $this->assertSame([5_000, '2026-12-14', 'cheque', 'CHQ-118', $this->manager], [(int) $payment->amount_paisa, (string) $payment->paid_on, $payment->method, $payment->reference, (int) $payment->created_by_user_id]);
        $this->assertSame([['purchase', 7_945], ['supplier_payment', -5_000]], $this->entriesOf($this->supplier));
        $this->assertSame(2_945, $this->balanceOf($this->supplier));

        // Refusals post nothing.
        foreach ([[0, '2026-12-14'], [-5, '2026-12-14'], [100, '2026-12-16']] as [$amount, $date]) {
            try {
                $this->pay($amount, $date);
                $this->fail("{$amount} on {$date} should be refused");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(1, (int) $this->fixture()->selectOne('select count(*) as n from supplier_payments')->n);

        // Dues and the statement.
        $dues = $this->report($this->acme, $this->manager, 'dues');
        $this->assertSame([['supplier_id' => $this->supplier, 'supplier' => 'Muller & Phipps', 'balance_paisa' => 2_945, 'last_payment_on' => '2026-12-14', 'last_payment_paisa' => 5_000]], $dues);
        $statement = $this->report($this->acme, $this->manager, 'statement', $this->supplier);
        $this->assertSame([['invoice', 'INV-1', 7_945, 7_945], ['payment', 'CHQ-118', -5_000, 2_945]], array_map(fn ($r) => [$r['kind'], $r['reference'], $r['amount_paisa'], $r['balance_paisa']], $statement));
    }

    public function test_ACC_1_quick_receive_owes_nothing_until_invoice(): void
    {
        $quick = $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->brufen, 5)]));

        $this->assertSame([], $this->entriesOf($this->supplier));
        $this->assertNull($this->balanceOf($this->supplier));

        $line = $this->quickReceiveLinesOf($quick)[0];
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine($this->brufen, 5, 800, quickReceiveLineId: (int) $line->id),
        ]));
        $this->assertSame([['purchase', 4_000]], $this->entriesOf($this->supplier));
    }

    public function test_ACC_1_supplier_payment_needs_owner_or_manager(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        $this->expectException(AuthorizationException::class);
        $this->pay(100, userId: $cashier);
    }

    public function test_ACC_1_existing_invoices_and_credits_back_filled(): void
    {
        $this->purchase();
        $this->creditedReturn(1_500);
        $this->pay(1_000);
        $before = $this->fixture()->select('select supplier_id, document_id, amount_paisa, occurred_at, business_date, posted_at from supplier_entries order by document_id');

        // As before slice 14: no entries for purchases and credits.
        $this->fixture()->delete("delete from supplier_entries where document_id in (select id from documents where doc_type <> 'supplier_payment')");
        $this->fixture()->update('update supplier_balances set balance_paisa = -1000');

        $this->fixture()->unprepared(SupplierLedger::BACKFILL_SQL);

        $after = $this->fixture()->select('select supplier_id, document_id, amount_paisa, occurred_at, business_date, posted_at from supplier_entries order by document_id');
        $this->assertEquals($before, $after);
        $this->assertSame(5_445, $this->balanceOf($this->supplier));

        // Running it again adds nothing.
        $this->fixture()->unprepared(SupplierLedger::BACKFILL_SQL);
        $this->assertCount(3, $this->entriesOf($this->supplier));
    }
}

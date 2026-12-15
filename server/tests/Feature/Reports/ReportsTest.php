<?php

namespace Tests\Feature\Reports;

use Illuminate\Support\Carbon;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\ReportFixtures;
use Tests\Support\ReturnFixtures;
use Tests\TestCase;

/**
 * Daily, returns and khata reports by business date (slice 14; ACC-5, ACC-1; Q-167, Q-181).
 *
 * Service surface chosen for these tests: `App\Modules\Reports\Reports`, for an owner or manager
 * inside the back-office tenant transaction, for the user's branch:
 * - `daily(string $date, User $user): array` with `status` (open, closed), `closed_by`,
 *   `open_shifts`, `sales` (count, gross_paisa, discount_paisa, net_paisa), `tenders` (sale tenders
 *   by method, udhaar included), `returns` (count, cash_paisa, khata_paisa), `khata` (given_paisa,
 *   received_paisa), `payouts_paisa`, `net_takings_paisa`, `cost_of_sales_paisa`, `margin_paisa`,
 *   `by_counter` (counter, cashier, sales, net_paisa), `shifts` (counter, cashier,
 *   expected_cash_paisa, counted_cash_paisa, variance_paisa), `flagged` (doc_type,
 *   receipt_number, codes) and `late` (the same totals over the late documents, with `count` and
 *   `documents`);
 * - `returns(string $from, string $to, User $user): array` with `rows`, `by_day`, `by_cashier`
 *   and `total`;
 * - `khata(string $from, string $to, User $user): array` with `rows` and `totals`.
 *
 * Brufen: 100 units of opening stock at 80 paisa a unit, sold at 100 paisa a unit.
 */
class ReportsTest extends TestCase
{
    use CostingFixtures;
    use CountFixtures;
    use DeviceFixtures;
    use HardeningFixtures;
    use LedgerFixtures;
    use ProfileFixtures;
    use ReportFixtures;
    use ReturnFixtures;

    private array $acme;

    private array $w1;

    private array $w2;

    private int $manager;

    private int $owner;

    private int $customer;

    private array $brufen;

    private string $shiftA;

    private string $shiftB;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->w1 = $this->makeDevice($this->acme, 'W1');
        $this->w2 = $this->makeDevice($this->acme, 'W2');
        $this->manager = $this->userWithPin($this->acme, 'sana@acme.example', '4321', 'manager');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->fixture()->update("update users set name = 'Sana' where id = ?", [$this->manager]);
        $this->fixture()->update("update users set name = 'Imran' where id = ?", [$this->owner]);
        $this->customer = $this->makeCustomer($this->acme, 'Bilal');
        $this->setCreditLimit($this->customer, 100_000);
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$this->brufen, 100]]);
        [$this->shiftA, $this->shiftB] = [$this->newShift(), $this->newShift()];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function line(int $units, int $discount = 0): array
    {
        return $this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], $units, ['discount_paisa' => $discount]);
    }

    private function saleIn(array $device, int $sequence, string $shift, array $lines, int $cashier, array $body = [], string $date = '2026-12-10'): array
    {
        return $this->push($device, $this->sale($device, $sequence, $lines, $this->inShift($shift, $date), ['cashier_user_id' => $cashier] + $body));
    }

    /**
     * W1 (Sana, shift A): a sale of 10 with a 50 discount (cash 950); a sale of 5 to Bilal (cash 200,
     * udhaar 300); a return of 2 from the first sale (190 cash); Bilal pays 100 cash; a pay-out of
     * 250; the shift closes 10 short. W2 (Imran, shift B, still open): a sale of 3 by card.
     *
     * @return array{0: array, 1: array, 2: array}
     */
    private function dayOfTrade(): array
    {
        $first = $this->saleIn($this->w1, 1, $this->shiftA, [$this->line(10, 50)], $this->manager);
        $this->saleIn($this->w1, 2, $this->shiftA, [$this->line(5)], $this->manager, [
            'customer' => $this->existingCustomer($this->customer),
            'tenders' => [['method' => 'cash', 'amount_paisa' => 200], ['method' => 'udhaar', 'amount_paisa' => 300]],
        ]);
        $return = $this->push($this->w1, $this->returnDoc($this->w1, 3, $first, [$this->returnedLine($first['body']['lines'][0]['line_id'], 2, 190)], ['cashier_user_id' => $this->manager], $this->inShift($this->shiftA, '2026-12-10')));
        $this->push($this->w1, $this->khataPayment($this->w1, 4, $this->customer, 100, envelope: $this->inShift($this->shiftA, '2026-12-10')));
        $this->push($this->w1, $this->payout($this->w1, 5, ['amount_paisa' => 250, 'cashier_user_id' => $this->manager], $this->inShift($this->shiftA, '2026-12-10')));
        $this->push($this->w1, $this->shiftClose($this->w1, 6, [
            'cashier_user_id' => $this->manager,
            'expected_cash_paisa' => 10810, 'counted_cash_paisa' => 10800, 'variance_paisa' => -10,
            'tender_totals' => [['method' => 'cash', 'amount_paisa' => 1150], ['method' => 'udhaar', 'amount_paisa' => 300]],
            'sale_count' => 2, 'payout_total_paisa' => 250, 'refund_total_paisa' => 190,
            'closed_at' => '2026-12-10T22:00:00+05:00', 'clock_confirmation' => null,
            'khata_payment_count' => 1, 'khata_payment_totals' => [['method' => 'cash', 'amount_paisa' => 100]],
            'return_count' => 1, 'void_count' => 0, 'cancel_count' => 0, 'khata_refund_total_paisa' => 0,
        ], ['schema_version' => 4] + $this->inShift($this->shiftA, '2026-12-10', '22:00:00')));
        $card = $this->saleIn($this->w2, 1, $this->shiftB, [$this->line(3)], $this->owner, ['tenders' => [['method' => 'card', 'amount_paisa' => 300, 'reference' => 'C-77']]]);

        return [$first, $return, $card];
    }

    public function test_ACC_5_daily_report_sales_tenders_returns_khata_payouts_margin(): void
    {
        $this->dayOfTrade();

        $day = $this->report($this->acme, $this->manager, 'daily', '2026-12-10');

        $this->assertSame('open', $day['status']);
        $this->assertSame(['count' => 3, 'gross_paisa' => 1800, 'discount_paisa' => 50, 'net_paisa' => 1750], $day['sales']);
        $this->assertSame(['card' => 300, 'cash' => 1150, 'udhaar' => 300], $day['tenders']);
        $this->assertSame(['count' => 1, 'cash_paisa' => 190, 'khata_paisa' => 0, 'paid_paisa' => 0], $day['returns']);
        $this->assertSame(['given_paisa' => 300, 'received_paisa' => 100], $day['khata']);
        $this->assertSame(250, $day['payouts_paisa']);
        $this->assertSame(1560, $day['net_takings_paisa'], 'sales less refunds');
        // COGS 800 + 400 + 240, less 160 reversed for the 2 returned units.
        $this->assertSame(1280, $day['cost_of_sales_paisa']);
        $this->assertSame(280, $day['margin_paisa']);
        $this->assertSame([[
            'counter' => 'W1', 'cashier' => 'Sana', 'expected_cash_paisa' => 10810, 'counted_cash_paisa' => 10800, 'variance_paisa' => -10,
        ]], $day['shifts']);
        $this->assertSame(0, $day['late']['count']);
    }

    public function test_ACC_5_daily_report_by_counter_and_cashier(): void
    {
        $this->dayOfTrade();

        $day = $this->report($this->acme, $this->owner, 'daily', '2026-12-10');

        $this->assertSame([
            ['counter' => 'W1', 'cashier' => 'Sana', 'sales' => 2, 'net_paisa' => 1450],
            ['counter' => 'W2', 'cashier' => 'Imran', 'sales' => 1, 'net_paisa' => 300],
        ], $day['by_counter']);

        // A flagged document is listed with its codes.
        $this->saleIn($this->w2, 2, $this->shiftB, [$this->line(1)], $this->owner, ['tenders' => [['method' => 'cash', 'amount_paisa' => 50]]]);
        $flagged = $this->report($this->acme, $this->owner, 'daily', '2026-12-10')['flagged'];
        $this->assertSame([['doc_type' => 'sale', 'receipt_number' => 'B1-W1-E1-000002', 'codes' => ['TENDER_MISMATCH']]], $flagged);
    }

    public function test_ACC_5_open_day_report_is_live(): void
    {
        $this->dayOfTrade();
        $this->assertSame(3, $this->report($this->acme, $this->manager, 'daily', '2026-12-10')['sales']['count']);

        $this->saleIn($this->w2, 2, $this->shiftB, [$this->line(1)], $this->owner);

        $day = $this->report($this->acme, $this->manager, 'daily', '2026-12-10');
        $this->assertSame('open', $day['status']);
        $this->assertSame(4, $day['sales']['count']);
        $this->assertSame(0, $day['late']['count'], 'nothing is late on an open day');
    }

    public function test_ACC_5_closed_day_report_excludes_late_documents_and_lists_them(): void
    {
        $this->dayOfTrade();
        // Second night: W2's shift is still open, so the day closes by timeout.
        $this->closeDays($this->acme, '2026-12-12');

        $late = $this->saleIn($this->w2, 2, $this->shiftB, [$this->line(2)], $this->owner);
        $this->push($this->w2, $this->payout($this->w2, 3, ['amount_paisa' => 75], $this->inShift($this->shiftB, '2026-12-10')));

        $day = $this->report($this->acme, $this->manager, 'daily', '2026-12-10');

        $this->assertSame('closed', $day['status']);
        $this->assertSame('timeout', $day['closed_by']);
        $this->assertSame([['counter' => 'W2', 'shift_id' => $this->shiftB]], $day['open_shifts']);
        $this->assertSame(3, $day['sales']['count'], 'the closed day keeps its figures');
        $this->assertSame(1750, $day['sales']['net_paisa']);
        $this->assertSame(250, $day['payouts_paisa']);

        $this->assertSame(2, $day['late']['count']);
        $this->assertSame(['count' => 1, 'gross_paisa' => 200, 'discount_paisa' => 0, 'net_paisa' => 200], $day['late']['sales']);
        $this->assertSame(75, $day['late']['payouts_paisa']);
        $this->assertSame([$late['receipt_number'], 'B1-W1-E1-000003'], array_column($day['late']['documents'], 'receipt_number'));
    }

    public function test_ACC_5_returns_report_lists_documents_with_flags_and_totals(): void
    {
        [$first] = $this->dayOfTrade();

        // 11 December: an over-return of the first sale (DOUBLE_REFUND), a void that Sana approves
        // herself (SELF_APPROVAL), and a cancel by Imran.
        $shift = $this->newShift();
        $on11 = $this->inShift($shift, '2026-12-11');
        $second = $this->saleIn($this->w1, 7, $shift, [$this->line(4)], $this->manager, date: '2026-12-11');
        $third = $this->saleIn($this->w1, 8, $shift, [$this->line(1)], $this->owner, date: '2026-12-11');
        $this->push($this->w1, $this->returnDoc($this->w1, 9, $first, [$this->returnedLine($first['body']['lines'][0]['line_id'], 9, 855)], ['cashier_user_id' => $this->manager], $on11));
        $approval = $this->approvalId($this->w1, 'void_bill', $this->manager, '4321', $this->manager);
        $this->push($this->w1, array_replace($this->reversalDoc($this->w1, 10, 'sale_void', $second, [['method' => 'cash', 'amount_paisa' => -400]], $approval, ['cashier_user_id' => $this->manager]), $on11));
        $this->push($this->w1, array_replace($this->reversalDoc($this->w1, 11, 'sale_cancel', $third, [['method' => 'cash', 'amount_paisa' => -100]], body: ['cashier_user_id' => $this->owner, 'reason' => 'Customer left']), $on11));

        $report = $this->report($this->acme, $this->owner, 'returns', '2026-12-10', '2026-12-11');

        $rows = array_map(fn ($r) => [$r['business_date'], $r['kind'], $r['counter'], $r['cashier'], $r['approver'], $r['refund_cash_paisa'], $r['refund_khata_paisa'], $r['flags']], $report['rows']);
        $this->assertSame([
            ['2026-12-10', 'return', 'W1', 'Sana', null, 190, 0, []],
            ['2026-12-11', 'return', 'W1', 'Sana', null, 855, 0, ['DOUBLE_REFUND']],
            ['2026-12-11', 'void', 'W1', 'Sana', 'Sana', 400, 0, ['SELF_APPROVAL']],
            ['2026-12-11', 'cancel', 'W1', 'Imran', null, 100, 0, []],
        ], $rows);
        $this->assertSame('Customer left', $report['rows'][3]['reason']);
        $this->assertSame($first['receipt_number'], $report['rows'][1]['original_receipt']);

        $this->assertSame(['2026-12-10' => ['count' => 1, 'refund_paisa' => 190], '2026-12-11' => ['count' => 3, 'refund_paisa' => 1355]], $report['by_day']);
        $this->assertSame(['Imran' => ['count' => 1, 'refund_paisa' => 100], 'Sana' => ['count' => 3, 'refund_paisa' => 1445]], $report['by_cashier']);
        $this->assertSame(['count' => 4, 'refund_paisa' => 1545, 'paid_paisa' => 0], $report['total']);

        // The date range is by business date.
        $this->assertCount(1, $this->report($this->acme, $this->owner, 'returns', '2026-12-10', '2026-12-10')['rows']);
    }

    public function test_ACC_5_exchange_where_customer_pays_is_not_a_refund(): void
    {
        [$first] = $this->dayOfTrade();

        // 11 December: 1 back from the first sale (95) for 3 new (300). The customer pays 205 in cash.
        $exchange = $this->push($this->w1, $this->returnDoc($this->w1, 7, $first, [$this->returnedLine($first['body']['lines'][0]['line_id'], 1, 95)],
            ['cashier_user_id' => $this->manager, 'new_lines' => [$this->line(3)]], $this->inShift($this->newShift(), '2026-12-11')));
        $this->assertSame(205, $exchange['body']['total_paisa']);

        $report = $this->report($this->acme, $this->owner, 'returns', '2026-12-11', '2026-12-11');
        $this->assertSame([['exchange', 0, 0, 205]], array_map(fn ($r) => [$r['kind'], $r['refund_cash_paisa'], $r['refund_khata_paisa'], $r['paid_paisa']], $report['rows']));
        $this->assertSame(['count' => 1, 'refund_paisa' => 0, 'paid_paisa' => 205], $report['total']);
        $this->assertSame(['2026-12-11' => ['count' => 1, 'refund_paisa' => 0]], $report['by_day']);

        $day = $this->report($this->acme, $this->manager, 'daily', '2026-12-11');
        $this->assertSame(['count' => 1, 'cash_paisa' => 0, 'khata_paisa' => 0, 'paid_paisa' => 205], $day['returns']);
    }

    public function test_ACC_5_khata_report_opening_given_received_closing(): void
    {
        $this->dayOfTrade();
        $ayesha = $this->makeCustomer($this->acme, 'Ayesha');
        // 11 December: Ayesha buys 4 on udhaar, Bilal pays 150 by JazzCash.
        $this->saleIn($this->w1, 7, $this->newShift(), [$this->line(4)], $this->manager, [
            'customer' => $this->existingCustomer($ayesha),
            'tenders' => [['method' => 'udhaar', 'amount_paisa' => 400]],
        ], '2026-12-11');
        $this->push($this->w1, $this->khataPayment($this->w1, 8, $this->customer, 150, ['method' => 'jazzcash', 'reference' => 'J-1'], $this->inShift($this->newShift(), '2026-12-11')));

        $report = $this->report($this->acme, $this->manager, 'khata', '2026-12-11', '2026-12-11');

        $this->assertSame([
            ['customer' => 'Ayesha', 'opening_paisa' => 0, 'given_paisa' => 400, 'received_paisa' => 0, 'closing_paisa' => 400],
            ['customer' => 'Bilal', 'opening_paisa' => 200, 'given_paisa' => 0, 'received_paisa' => 150, 'closing_paisa' => 50],
        ], $report['rows']);
        $this->assertSame(['opening_paisa' => 200, 'given_paisa' => 400, 'received_paisa' => 150, 'closing_paisa' => 450], $report['totals']);
    }
}

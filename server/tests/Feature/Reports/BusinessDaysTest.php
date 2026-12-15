<?php

namespace Tests\Feature\Reports;

use Illuminate\Support\Carbon;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\ReportFixtures;
use Tests\TestCase;

/**
 * Closing business days and late documents (slice 14; ACC-5; Q-181; core-tables.md section 19e;
 * flags.md LATE_DOCUMENT).
 *
 * Service surface chosen for these tests: `App\Modules\Reports\BusinessDays`, inside a tenant
 * transaction: `closeDue(string $today)` closes every due business date of the tenant's branches
 * before $today (Asia/Karachi), oldest first, and returns what it closed.
 */
class BusinessDaysTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use ReportFixtures;

    private array $acme;

    private array $w1;

    private array $w2;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 10:00:00');
        $this->acme = $this->makeTenant('acme');
        $this->w1 = $this->makeDevice($this->acme, 'W1');
        $this->w2 = $this->makeDevice($this->acme, 'W2');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A pay-out of $amount in a shift on $date. */
    private function payoutIn(array $device, int $sequence, string $shift, string $date, int $amount = 500): array
    {
        return $this->push($device, $this->payout($device, $sequence, ['amount_paisa' => $amount], $this->inShift($shift, $date)));
    }

    private function closeIn(array $device, int $sequence, string $shift, string $date): array
    {
        return $this->push($device, $this->shiftClose($device, $sequence, [
            'expected_cash_paisa' => 9500, 'counted_cash_paisa' => 9500, 'tender_totals' => [], 'sale_count' => 0, 'payout_total_paisa' => 500,
        ], $this->inShift($shift, $date, '22:00:00')));
    }

    public function test_ACC_5_day_closes_when_all_its_shifts_closed(): void
    {
        [$a, $b, $c] = [$this->newShift(), $this->newShift(), $this->newShift()];
        $this->payoutIn($this->w1, 1, $a, '2026-12-10');
        $this->closeIn($this->w1, 2, $a, '2026-12-10');
        $this->payoutIn($this->w2, 1, $b, '2026-12-10');

        // W2's shift is still open: 10 December stays open on the first night.
        $this->assertSame([], $this->closeDays($this->acme, '2026-12-11'));
        $this->assertSame([], $this->closedDays($this->acme));

        $this->closeIn($this->w2, 2, $b, '2026-12-10');
        // W1 opens today's shift; today never closes.
        $this->payoutIn($this->w1, 3, $c, '2026-12-11');

        $this->closeDays($this->acme, '2026-12-11');
        $this->assertSame([
            ['business_date' => '2026-12-10', 'closed_by' => 'all_shifts_closed', 'open_shifts' => []],
        ], $this->closedDays($this->acme));

        // Closing again changes nothing.
        $this->assertSame([], $this->closeDays($this->acme, '2026-12-11'));
        $this->assertCount(1, $this->closedDays($this->acme));
    }

    public function test_ACC_5_day_closes_on_second_night_with_open_shifts_listed(): void
    {
        [$a, $b] = [$this->newShift(), $this->newShift()];
        $this->payoutIn($this->w1, 1, $a, '2026-12-09');
        $this->closeIn($this->w1, 2, $a, '2026-12-09');
        $this->payoutIn($this->w2, 1, $b, '2026-12-10');

        // Night of the 11th: the 9th closes (its shifts closed); the 10th waits for W2.
        $this->closeDays($this->acme, '2026-12-11');
        $this->assertSame(['2026-12-09'], array_column($this->closedDays($this->acme), 'business_date'));

        // Second night after the 10th: it closes anyway, listing W2's open shift.
        $this->closeDays($this->acme, '2026-12-12');
        $this->assertSame([
            ['business_date' => '2026-12-09', 'closed_by' => 'all_shifts_closed', 'open_shifts' => []],
            ['business_date' => '2026-12-10', 'closed_by' => 'timeout', 'open_shifts' => [['device_id' => $this->w2['device_id'], 'shift_id' => $b]]],
        ], $this->closedDays($this->acme));
    }

    public function test_ACC_5_document_for_closed_day_flagged_late(): void
    {
        $b = $this->newShift();
        $this->payoutIn($this->w2, 1, $b, '2026-12-10');
        $this->closeDays($this->acme, '2026-12-12');

        // W2 comes back online: the rest of its 10 December shift arrives after the day closed.
        $late = $this->payoutIn($this->w2, 2, $b, '2026-12-10');
        $close = $this->closeIn($this->w2, 3, $b, '2026-12-10');
        $today = $this->payoutIn($this->w2, 4, $this->newShift(), '2026-12-12');

        $this->assertSame(['LATE_DOCUMENT'], $this->flagsOf($late['doc_id']));
        $this->assertSame(['LATE_DOCUMENT'], $this->flagsOf($close['doc_id']));
        $this->assertSame('posted_flagged', $this->postingOf($late['doc_id'])->status, 'a late document still posts');
        $this->assertSame([], $this->flagsOf($today['doc_id']));

        $details = json_decode($this->fixture()->selectOne("select details from document_flags where code = 'LATE_DOCUMENT' limit 1")->details, true);
        $this->assertArrayHasKey('closed_at', $details);
    }

    public function test_ACC_5_today_never_closes_so_back_office_documents_are_not_late(): void
    {
        $a = $this->newShift();
        $this->payoutIn($this->w1, 1, $a, '2026-12-11');
        $this->closeIn($this->w1, 2, $a, '2026-12-11');

        $this->assertSame([], $this->closeDays($this->acme, '2026-12-11'));

        // A back-office document takes today's date, which is never closed.
        $supplier = $this->makeSupplier($this->acme);
        $product = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $product['product_id'], 800, 10);
        $document = $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [$this->invoiceLine($product, 1, 800)]));
        $this->assertSame([], $this->flagsOfDocument($document));
        $this->assertSame([], $this->closedDays($this->acme));
    }
}

<?php

namespace Tests\Feature\Register;

use App\Filament\Pages\RegisterPage;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\PrescriptionFixtures;
use Tests\Support\RegisterFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/** Slice 22c: the Controlled register page and its printout (SAF-4, SAF-5, STK-7, PRM-3, PRM-5; Q-245, Q-246). */
class RegisterScreenTest extends TestCase
{
    use AuditFixtures, CostingFixtures, CountFixtures, DeviceFixtures, LedgerFixtures, PrescriptionFixtures, RegisterFixtures, ReturnFixtures, StoreSetupFixtures;

    private const PAGE = '/admin/controlled-register';

    private array $acme;

    private array $device;

    private int $owner;

    private int $qp;

    private array $xanax;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->qp = $this->makeUser($this->acme, 'qp');
        $this->device = $this->makeDevice($this->acme);
        $this->xanax = $this->controlledStock($this->acme, $this->owner, 'Xanax 0.5mg', 100);
    }

    private function today(int $daysAgo = 0): string
    {
        return now('Asia/Karachi')->subDays($daysAgo)->format('Y-m-d');
    }

    private function printUrl(string $from, string $to, ?array $product = null): string
    {
        return self::PAGE."/print?from={$from}&to={$to}".($product === null ? '' : "&product={$product['product_id']}");
    }

    private function printed(?array $product = null, int $from = 0, int $to = 0): string
    {
        return $this->pageText($this->acme, $this->qp, $this->printUrl($this->today($from), $this->today($to), $product));
    }

    public function test_PRM_5_register_page_and_printout_only_for_qp_manager_and_owner(): void
    {
        $print = $this->printUrl($this->today(), $this->today());
        foreach (['qp' => $this->qp, 'owner' => $this->owner, 'manager' => $this->makeUser($this->acme, 'manager')] as $role => $user) {
            $this->assertSame([200, 200], [$this->statusFor($this->acme, $user, self::PAGE), $this->statusFor($this->acme, $user, $print)], $role);
        }
        $cashier = $this->makeUser($this->acme, 'cashier');
        $this->assertSame([403, 403], [$this->statusFor($this->acme, $cashier, self::PAGE), $this->statusFor($this->acme, $cashier, $print)]);
    }

    public function test_SAF_5_register_list_shows_no_patient_details(): void
    {
        $sale = $this->sellLines($this->device, 1, [$this->controlledLine($this->xanax, 5, $this->qp)]);
        $text = $this->pageText($this->acme, $this->qp, self::PAGE);

        foreach (['Xanax 0.5mg', $sale['receipt_number'], 'Opening balance', '95'] as $shown) {
            $this->assertStringContainsString($shown, $text);
        }
        foreach (['Zubaida', 'Canal Road'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text);
        }
        $this->assertSame([], $this->auditEvents($this->acme, 'register.print'));
    }

    public function test_SAF_4_list_filtered_by_medicine(): void
    {
        $valium = $this->controlledStock($this->acme, $this->owner, 'Valium 5mg', 40);
        $id = fn (int $number) => (int) $this->registerEntries($this->acme)[$number - 1]->id;

        $this->onPanel($this->acme, $this->qp, fn () => Livewire::test(RegisterPage::class)
            ->assertCanSeeTableRecords([$id(2), $id(4)])
            ->filterTable('medicine', $valium['product_id'])
            ->assertCanSeeTableRecords([$id(4)])->assertCanNotSeeTableRecords([$id(2)]));
    }

    public function test_SAF_4_printout_has_what_the_paper_register_has(): void
    {
        $this->fixture()->update("update products set manufacturer = 'Pfizer' where id = ?", [$this->xanax['product_id']]);
        $supplier = $this->makeSupplier($this->acme);
        $this->postPurchase($this->acme, $this->owner, $this->invoice($supplier, [$this->invoiceLine($this->xanax, 5, 800)], 'INV-77'));
        $batch = $this->makeBatch($this->acme, $this->xanax['product_id'], 'LOT-9');
        $sale = $this->sellLines($this->device, 1, [
            $this->controlledLine($this->xanax, 7, $this->qp, ['batch' => ['batch_id' => $batch], 'batch_source' => 'picked']),
            // Typed from the pack; the server has no such batch (Q-239).
            $this->controlledLine($this->xanax, 2, $this->qp, ['batch' => ['number' => 'TYPED-1', 'expiry' => '2029-01-31'], 'batch_source' => 'picked']),
        ]);

        $text = $this->printed();

        foreach (['Xanax 0.5mg', 'Pfizer', 'LOT-9', 'TYPED-1', 'Muller & Phipps', 'INV-77', $sale['receipt_number'], 'Dr Saima Akhtar', '12345-P',
            'Zubaida Khatoon', '14 Canal Road, Lahore', 'REG-88', 'qp@acme.example', '143', '141', 'Acme Pharmacy'] as $shown) {
            $this->assertStringContainsString($shown, $text);
        }
    }

    public function test_SAF_5_each_printout_is_logged_without_patient_details(): void
    {
        $this->sellLines($this->device, 1, [$this->controlledLine($this->xanax, 5, $this->qp)]);
        session()->invalidate();
        Auth::forgetGuards();
        $response = $this->withSession([Auth::guard('web')->getName() => $this->qp])
            ->get($this->tenantUrl('acme', $this->printUrl($this->today(), $this->today(), $this->xanax)))->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $events = $this->auditEvents($this->acme, 'register.print');
        $this->assertCount(1, $events);
        $this->assertSame($this->qp, (int) $events[0]->actor_user_id);
        $this->assertEquals(['from' => $this->today(), 'to' => $this->today(), 'product_id' => $this->xanax['product_id'], 'entries' => 3], $this->decoded($events[0]->after));
    }

    public function test_SAF_4_a_printed_day_never_changes(): void
    {
        // Yesterday's page: the two entries of the count, numbered then.
        $this->fixture()->update("update register_entries set numbered_at = numbered_at - interval '1 day', occurred_at = occurred_at - interval '1 day'");
        $this->sellLines($this->device, 1, [$this->controlledLine($this->xanax, 5, $this->qp)], ['occurred_at' => now('Asia/Karachi')->subMinutes(5)->format('Y-m-d\TH:i:sP')]);
        $rows = fn (string $text) => substr($text, (int) strpos($text, 'Opening balance'));
        $before = $rows($this->printed(from: 1, to: 1));

        // It happened two days ago and arrives now: on today's page, marked late with its own date.
        $happened = now('Asia/Karachi')->subDays(2);
        $late = $this->sellLines($this->device, 2, [$this->controlledLine($this->xanax, 3, $this->qp)], ['occurred_at' => $happened->format('Y-m-d\TH:i:sP')]);

        $this->assertSame($before, $rows($this->printed(from: 1, to: 1)));
        $today = $this->printed();
        $this->assertStringContainsString($late['receipt_number'], $today);
        $this->assertStringContainsString('Late', $today);
        $this->assertStringContainsString($happened->format('j M Y'), $today);
        $this->assertStringNotContainsString('Opening balance', $today);
    }

    public function test_SAF_4_printout_marks_reissued_and_discrepancy_entries(): void
    {
        $this->assertStringNotContainsString('eissued', $this->printed());
        config()->set('sync.server_epoch_started_at', now()->subMinutes(15)->toRfc3339String());
        $this->sellLines($this->device, 1, [$this->controlledLine($this->xanax, 104, $this->qp)]);

        $text = $this->printed();
        $this->assertStringContainsString('Reissued', $text);
        $this->assertStringContainsString('4 units sold that the stock did not show', $text);
    }

    public function test_SAF_4_print_action_opens_the_print_page(): void
    {
        $this->onPanel($this->acme, $this->qp, fn () => Livewire::test(RegisterPage::class)
            ->callAction('printRegister', ['from' => $this->today(40), 'to' => $this->today()])->assertHasActionErrors(['to']));
        $this->onPanel($this->acme, $this->qp, fn () => Livewire::test(RegisterPage::class)
            ->callAction('printRegister', ['from' => $this->today(1), 'to' => $this->today(), 'product' => $this->xanax['product_id']])->assertHasNoActionErrors()
            ->assertRedirect(url($this->printUrl($this->today(1), $this->today(), $this->xanax))));
    }

    public function test_SAF_4_printout_refuses_a_bad_range(): void
    {
        $valid = $this->today();
        foreach ([['', $valid], ['2026-13-01', $valid], [$valid, $this->today(1)], [$this->today(31), $valid], [$valid, $this->today(-1)]] as [$from, $to]) {
            $this->assertSame(404, $this->statusFor($this->acme, $this->qp, $this->printUrl($from, $to)), "{$from} to {$to}");
        }
        $this->assertSame(200, $this->statusFor($this->acme, $this->qp, $this->printUrl($this->today(30), $valid)));
        $this->assertSame(404, $this->statusFor($this->acme, $this->qp, self::PAGE."/print?from={$valid}&to={$valid}&product=abc"));

        // Another store's register is never printed.
        $bravo = $this->makeTenant('bravo');
        $this->assertStringNotContainsString('Xanax', $this->pageText($bravo, $this->makeUser($bravo, 'owner'), $this->printUrl($valid, $valid, $this->xanax)));
    }

    public function test_STK_7_controlled_medicines_never_counted_are_listed(): void
    {
        $this->assertStringNotContainsString('never counted', $this->pageText($this->acme, $this->qp, self::PAGE));
        $this->classified($this->acme, 'Valium 5mg', 'full_record');
        $this->classified($this->acme, 'Panadol 500mg', 'none');

        $text = $this->pageText($this->acme, $this->qp, self::PAGE);
        $this->assertStringContainsString('never counted', $text);
        $this->assertStringContainsString('Valium 5mg', $text);
        $this->assertStringNotContainsString('Panadol', $text);
    }
}

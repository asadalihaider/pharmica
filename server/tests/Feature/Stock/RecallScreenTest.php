<?php

namespace Tests\Feature\Stock;

use App\Filament\Pages\RecallsPage;
use App\Filament\Resources\Quarantine\Pages\ListQuarantine;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 25: the Recalls page (RX-5; Q-222, Q-225 to Q-227), /admin/recalls, permission `recalls`.
 *
 * Header action `record`: product_id, numbers (one per line), issued_by, issued_on, reference,
 * reason. Per number, with the argument `batch` (recall_batches.id): `pull` (units) and `bills`
 * (read-only). Per recall, with the argument `recall`: `withdraw` (reason).
 */
class RecallScreenTest extends TestCase
{
    use CostingFixtures, DeviceFixtures, StoreSetupFixtures;

    private array $acme;

    private int $manager;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->counted($this->acme, $this->brufen['product_id'], 100, 8_000);
    }

    private function page(\Closure $test): mixed
    {
        return $this->onPanel($this->acme, $this->manager, fn () => $test(Livewire::test(RecallsPage::class)));
    }

    private function record(): int
    {
        $this->page(fn ($page) => $page->callAction('record', [
            'product_id' => $this->brufen['product_id'],
            'numbers' => "B-101\nB-102\n",
            'issued_by' => 'manufacturer',
            'issued_on' => '2026-12-01',
            'reference' => 'ABB-7',
            'reason' => 'Wrong strength printed',
        ])->assertHasNoActionErrors());

        return (int) $this->fixture()->selectOne('select id from recalls')->id;
    }

    private function recallBatch(string $number): int
    {
        return (int) $this->fixture()->selectOne('select id from recall_batches where number = ?', [$number])->id;
    }

    public function test_RX_5_recalls_screen_records_pulls_and_withdraws(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        $this->assertSame(403, $this->statusFor($this->acme, $cashier, '/admin/recalls'));

        $recall = $this->record();
        $text = $this->pageText($this->acme, $this->manager, '/admin/recalls');
        foreach (['Brufen 400mg', 'B-101', 'B-102', 'Wrong strength printed', 'Manufacturer', 'ABB-7', 'To pull'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }

        // The same number again is refused on the form.
        $this->page(fn ($page) => $page->callAction('record', [
            'product_id' => $this->brufen['product_id'], 'numbers' => 'b-101', 'issued_by' => 'drap', 'issued_on' => '2026-12-01', 'reason' => 'Again',
        ])->assertHasActionErrors(['numbers']));

        // More than the stock on record: count first.
        $this->page(fn ($page) => $page->callAction('pull', ['units' => 101], ['batch' => $this->recallBatch('B-101')])->assertHasActionErrors(['units']));
        $this->page(fn ($page) => $page->callAction('pull', ['units' => 12], ['batch' => $this->recallBatch('B-101')])->assertHasNoActionErrors());
        $this->assertSame(12, $this->balance($this->acme, $this->brufen['product_id'], 'quarantine'));
        $this->assertStringContainsString('12 units pulled', $this->pageText($this->acme, $this->manager, '/admin/recalls'));

        $this->page(fn ($page) => $page->mountAction('bills', ['batch' => $this->recallBatch('B-101')])->assertMountedActionModalSee('No bill names this batch'));

        $this->page(fn ($page) => $page->callAction('withdraw', ['reason' => ''], ['recall' => $recall])->assertHasActionErrors(['reason']));
        $this->page(fn ($page) => $page->callAction('withdraw', ['reason' => 'Notice cancelled'], ['recall' => $recall])->assertHasNoActionErrors());
        $text = $this->pageText($this->acme, $this->manager, '/admin/recalls');
        $this->assertStringContainsString('Withdrawn', $text);
        $this->assertStringContainsString('Notice cancelled', $text);
    }

    public function test_RX_5_quarantine_screen_refuses_release_of_recalled_lot(): void
    {
        $this->record();
        $this->page(fn ($page) => $page->callAction('pull', ['units' => 12], ['batch' => $this->recallBatch('B-101')])->assertHasNoActionErrors());
        $lot = (int) $this->fixture()->selectOne('select id from return_lines')->id;

        $this->onPanel($this->acme, $this->manager, function () use ($lot) {
            Livewire::test(ListQuarantine::class)->assertCanSeeTableRecords([$lot])->callTableAction('release', $lot);
            $this->assertStringContainsString('recall', strtolower(implode(' ', $this->notificationTexts())));
        });
        $this->assertSame('quarantine', $this->fixture()->selectOne('select state from return_lines where id = ?', [$lot])->state);
        $this->assertSame(88, $this->balance($this->acme, $this->brufen['product_id']));
    }
}

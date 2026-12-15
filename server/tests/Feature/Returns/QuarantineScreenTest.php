<?php

namespace Tests\Feature\Returns;

use App\Filament\Pages\StoreSettings;
use App\Filament\Resources\Quarantine\Pages\ListQuarantine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 12: returned stock in quarantine on the web back office, and the offline refund cap
 * (RET-1, STK-4, PRM-2; Q-162; core-tables.md section 19b `return_lines` and `tenants`).
 *
 * Back-office surface chosen for these tests (Filament, like the other resources):
 * `App\Filament\Resources\Quarantine\QuarantineResource` at /admin/quarantine, for users whose role
 * has `release_quarantine` (owner and manager), with list page `Pages\ListQuarantine` showing the
 * lots still in quarantine (product, units, cost, return receipt number) and two table actions
 * per lot: `release` (to saleable, into the average at the lot's cost, back-office document
 * `quarantine_release`) and `writeOff` (to written off, a `WRITE_OFF` fact, back-office document
 * `quarantine_write_off`). A whole lot at a time.
 *
 * The store screen (`StoreSettings`, owner only) gains `offline_refund_cap_rupees`, whole rupees,
 * default 5,000, sent to devices as `offline_refund_cap_paisa`.
 */
class QuarantineScreenTest extends TestCase
{
    use CostingFixtures, DeviceFixtures, LedgerFixtures, ReturnFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    private array $product;

    private int $owner;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->product = $this->makeProduct('Augmentin 625mg', 10, 1000);
        $this->counted($this->acme, $this->product['product_id'], 100, 10_000);
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    /** A sale of 10 units then a return of $units of them; returns the return document. */
    private function returned(int $units, int $sequence = 1): array
    {
        $sale = $this->sale($this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 10, ['line_amount_paisa' => 1000])]);
        $this->sendSale($this->device, $sale)->assertOk();
        $return = $this->returnDoc($this->device, $sequence + 1, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], $units, $units * 100)]);
        $this->sendSale($this->device, $return)->assertOk();
        $this->assertSame('posted', $this->postingOf($return['doc_id'])->status);

        return $return;
    }

    private function lotOf(array $return): object
    {
        return $this->returnLinesOf($return['doc_id'])[0];
    }

    private function resolvedDocument(object $lot): object
    {
        $row = $this->fixture()->selectOne('select r.resolved_document_id, d.doc_type, d.source, d.created_by_user_id from return_lines r
            join documents d on d.tenant_id = r.tenant_id and d.id = r.resolved_document_id where r.id = ?', [$lot->id]);
        $this->assertNotNull($row, 'the lot names the document that resolved it');

        return $row;
    }

    public function test_RET_1_quarantine_screen_needs_permission(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        $qp = $this->makeUser($this->acme, 'qp');

        foreach ([$this->owner => 200, $this->manager => 200, $cashier => 403, $qp => 403] as $userId => $status) {
            $this->assertSame($status, $this->statusFor($this->acme, $userId, '/admin/quarantine'), "user {$userId}");
        }
        $this->onPanel($this->acme, $cashier, fn () => Livewire::test(ListQuarantine::class)->assertForbidden());

        // The list shows this store's lots still in quarantine.
        $return = $this->returned(3);
        $text = $this->pageText($this->acme, $this->manager, '/admin/quarantine');
        $this->assertStringContainsString('Augmentin 625mg', $text);
        $this->assertStringContainsString($return['receipt_number'], $text);
        $bravo = $this->makeTenant('bravo');
        $this->assertStringNotContainsString('Augmentin 625mg', $this->pageText($bravo, $this->makeUser($bravo, 'owner'), '/admin/quarantine'));
    }

    public function test_RET_1_quarantine_release_moves_stock_to_saleable_at_lot_cost(): void
    {
        $return = $this->returned(3);
        $lot = $this->lotOf($return);
        $this->assertCostState($this->acme, $this->product['product_id'], 90, 9_000);

        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListQuarantine::class)
            ->callTableAction('release', $lot->id)
            ->assertHasNoTableActionErrors());

        $this->assertSame('released', $this->lotOf($return)->state);
        $document = $this->resolvedDocument($lot);
        $this->assertSame(['quarantine_release', 'back_office', $this->manager], [$document->doc_type, $document->source, (int) $document->created_by_user_id]);
        $this->assertSame(0, $this->balance($this->acme, $this->product['product_id'], 'quarantine'));
        $this->assertSame(93, $this->balance($this->acme, $this->product['product_id']));
        $this->assertCostState($this->acme, $this->product['product_id'], 93, 9_300, message: 'into the average at the lot cost (300)');

        // A released lot leaves the list and cannot be released again.
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListQuarantine::class)
            ->assertCanNotSeeTableRecords([$lot->id]));
        $this->assertSame(93, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_RET_1_quarantine_write_off_posts_write_off_fact(): void
    {
        $return = $this->returned(4);
        $lot = $this->lotOf($return);

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(ListQuarantine::class)
            ->callTableAction('writeOff', $lot->id)
            ->assertHasNoTableActionErrors());

        $this->assertSame('written_off', $this->lotOf($return)->state);
        $document = $this->resolvedDocument($lot);
        $this->assertSame('quarantine_write_off', $document->doc_type);
        $this->assertSame(0, $this->balance($this->acme, $this->product['product_id'], 'quarantine'));
        $this->assertSame(4, $this->balance($this->acme, $this->product['product_id'], 'written_off'));
        $this->assertSame(90, $this->balance($this->acme, $this->product['product_id']));
        $this->assertSame([400], array_map(fn ($r) => (int) $r->amount_paisa, $this->fixture()->select(
            "select amount_paisa from posting_facts where document_id = ? and category = 'WRITE_OFF'",
            [$document->resolved_document_id],
        )));
        $this->assertCostState($this->acme, $this->product['product_id'], 90, 9_000, message: 'the average is untouched');

        // The application role cannot move a lot back out of written_off.
        $this->expectException(QueryException::class);
        $this->asUser($this->acme, $this->owner, fn () => DB::update(
            "update return_lines set state = 'quarantine' where id = ?",
            [$lot->id],
        ));
    }

    public function test_RET_1_offline_refund_cap_set_in_store_settings_and_sent_to_devices(): void
    {
        $shown = fn () => $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)->get('data.offline_refund_cap_rupees'));
        $save = fn (mixed $value) => $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->fillForm(['offline_refund_cap_rupees' => $value])
            ->call('save'));

        $this->assertSame('5000', (string) $shown());
        $this->assertSame(500_000, $this->state($this->device)->json('offline_refund_cap_paisa'));

        $save(8000)->assertHasNoFormErrors();
        $this->assertSame('8000', (string) $shown());
        $this->assertSame(800_000, $this->state($this->device)->json('offline_refund_cap_paisa'));

        foreach ([-1, '12.5', 'ten', ''] as $bad) {
            $save($bad)->assertHasFormErrors(['offline_refund_cap_rupees']);
            $this->assertSame('8000', (string) $shown());
        }
        $save(0)->assertHasNoFormErrors();
        $this->assertSame(0, $this->state($this->device)->json('offline_refund_cap_paisa'), '0: no cash refunds while offline');
    }
}

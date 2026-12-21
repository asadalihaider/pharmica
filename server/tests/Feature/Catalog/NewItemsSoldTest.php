<?php

namespace Tests\Feature\Catalog;

use App\Mail\AuditDigest;
use Illuminate\Support\Facades\Mail;
use Tests\Support\AuditFixtures;
use Tests\Support\CatalogFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 18: provisional items listed for the owner (CAT-3; Q-215). The page "New items sold"
 * (/admin/new-items-sold, `App\Filament\Pages\NewItemsSold`) is for owners and managers (managers:
 * their own branch). One row per provisional line, newest business day first, with the receipt
 * number, counter code, scan code or name, "Name only" for a name-only item, MRP and quantity. The
 * owners' digest email (AuditDigest, public `nameOnlyItems`) counts the name-only items sold on its
 * days.
 */
class NewItemsSoldTest extends TestCase
{
    use AuditFixtures, CatalogFixtures, CostingFixtures, DeviceFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
        $this->owner = $this->makeUser($this->acme, 'owner');
    }

    private function sellOn(array $device, int $sequence, string $date, array $lines): array
    {
        $sale = $this->sale($device, $sequence, $lines, ['occurred_at' => "{$date}T11:00:00+05:00", 'business_date' => $date]);
        $this->sendSale($device, $sale)->assertOk();

        return $sale;
    }

    public function test_CAT_3_new_items_page_lists_provisional_lines_by_day(): void
    {
        $older = $this->sellOn($this->device, 1, '2026-12-19', [$this->provisionalLine('8961234567890', 'Imported cream', 2, 25000)]);
        $newer = $this->sellOn($this->device, 2, '2026-12-20', [$this->provisionalLine(null, 'Desi ghutti', 1, 12000)]);
        $linked = $this->makeProduct('Panadol 500mg');
        $this->activateProduct($this->acme, $linked);
        $this->sellOn($this->device, 3, '2026-12-20', [$this->saleLine($linked['product_id'], $linked['pack_id'], 1)]);

        $text = $this->pageText($this->acme, $this->owner, '/admin/new-items-sold');

        foreach (['8961234567890', 'Imported cream', 'Rs 250.00', 'Desi ghutti', 'Name only', 'Rs 120.00', 'W1', $older['receipt_number'], $newer['receipt_number']] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringNotContainsString('Panadol', $text, 'catalog products are not listed');
        $this->assertLessThan(strpos($text, 'Imported cream'), strpos($text, 'Desi ghutti'), 'newest day first');
        $this->assertSame(1, substr_count($text, 'Name only'), 'only the name-only item is marked');
    }

    public function test_CAT_3_manager_sees_own_branch_new_items_only(): void
    {
        $north = $this->makeBranch($this->acme, 'B2');
        $northDevice = $this->makeDevice($north, 'W2');
        $manager = $this->makeUser($this->acme, 'manager');
        $this->sellOn($this->device, 1, '2026-12-20', [$this->provisionalLine(null, 'Main branch item')]);
        $this->sellOn($northDevice, 1, '2026-12-20', [$this->provisionalLine(null, 'North branch item')]);

        $managerText = $this->pageText($this->acme, $manager, '/admin/new-items-sold');
        $ownerText = $this->pageText($this->acme, $this->owner, '/admin/new-items-sold');

        $this->assertStringContainsString('Main branch item', $managerText);
        $this->assertStringNotContainsString('North branch item', $managerText);
        $this->assertStringContainsString('Main branch item', $ownerText);
        $this->assertStringContainsString('North branch item', $ownerText);
    }

    public function test_CAT_3_cashier_cannot_open_new_items_page(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');

        $this->assertSame(403, $this->statusFor($this->acme, $cashier, '/admin/new-items-sold'));
    }

    public function test_CAT_3_digest_counts_yesterdays_name_only_items(): void
    {
        Mail::fake();
        $this->fixture()->update("update tenants set activity_summary = 'daily' where id = ?", [$this->acme['tenant_id']]);
        $this->sellOn($this->device, 1, '2026-12-20', [$this->provisionalLine(null, 'One'), $this->provisionalLine(null, 'Two'), $this->provisionalLine('8961234567890', null)]);
        $this->sellOn($this->device, 2, '2026-12-19', [$this->provisionalLine(null, 'Day before')]);
        $this->backdateInbox($this->acme, '2026-12-20 11:00:00+05');

        $this->artisan('audit:chain', ['--today' => '2026-12-21'])->assertSuccessful();

        Mail::assertSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('owner@acme.example')
            && array_column($mail->days, 'date') === ['2026-12-20']
            && $mail->nameOnlyItems === 2);
    }
}

<?php

namespace Tests\Feature\Billing;

use App\Filament\Resources\SupplierInvoices\Pages\CreateSupplierInvoice;
use App\Modules\Customers\CustomerAdmin;
use App\Modules\Stock\SupplierPayments;
use App\Modules\Tenancy\Exceptions\StoreUnpaid;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\StoreBilling;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 20: unpaid stores (PRM-6; Q-218 to Q-221; core-tables.md tenants; sync-api.yaml
 * store_unpaid). A store is unpaid from the end of paid_through_date + LICENCE_GRACE_DAYS (7) in
 * Asia/Karachi, the instant its leases end; a null date is never unpaid.
 * `App\Modules\Tenancy\StoreBilling::unpaid()` answers for the current tenant (inside its
 * transaction). While unpaid every back-office document is refused with
 * `App\Modules\Tenancy\Exceptions\StoreUnpaid`, master data stays editable, every counter document
 * still syncs and posts, /approvals answers 403 store_unpaid and both sync responses carry
 * store_unpaid. Owners and managers see a banner while payment is due and once unpaid.
 */
class UnpaidStoreTest extends TestCase
{
    use CostingFixtures, CountFixtures, DeviceFixtures, HardeningFixtures, ProfileFixtures, ReturnFixtures, SalesFixtures, StoreSetupFixtures;

    private const REFUSAL = 'This store is unpaid: new entries are blocked. Viewing and export still work.';

    private array $acme;

    private int $owner;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner', 'owner@acme.example');
        $this->manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example');
    }

    /** Today in Asia/Karachi, moved by $days. */
    private static function today(int $days = 0): string
    {
        return CarbonImmutable::now('Asia/Karachi')->addDays($days)->toDateString();
    }

    private function setPaidThrough(?string $date): void
    {
        $this->fixture()->update('update tenants set paid_through_date = ? where id = ?', [$date, $this->acme['tenant_id']]);
    }

    /** Paid through 8 days ago: the 7 grace days ended at the start of today. */
    private function makeUnpaid(): void
    {
        $this->setPaidThrough(self::today(-8));
    }

    private function unpaid(): bool
    {
        return $this->asUser($this->acme, $this->owner, fn () => app(StoreBilling::class)->unpaid());
    }

    private function assertRefusedAsUnpaid(\Closure $action, string $what): void
    {
        try {
            $action();
            $this->fail("{$what} was accepted while the store is unpaid");
        } catch (StoreUnpaid $e) {
            $this->assertSame(self::REFUSAL, $e->getMessage(), $what);
        }
    }

    private function documentCount(): int
    {
        return (int) $this->fixture()->selectOne("select count(*) as n from documents where tenant_id = ? and source = 'back_office'", [$this->acme['tenant_id']])->n;
    }

    public function test_PRM_6_unpaid_from_end_of_paid_through_plus_grace(): void
    {
        $this->setPaidThrough(self::today(-7));
        $this->assertFalse($this->unpaid(), 'the last grace day is today: still paid');

        $this->setPaidThrough(self::today(-8));
        $this->assertTrue($this->unpaid(), 'the grace ended at the start of today');

        $this->setPaidThrough(self::today(30));
        $this->assertFalse($this->unpaid());
    }

    public function test_PRM_6_null_paid_through_is_never_unpaid(): void
    {
        $this->setPaidThrough(null);

        $this->assertFalse($this->unpaid(), 'no billing recorded yet (Q-083)');
    }

    public function test_PRM_6_unpaid_store_refuses_back_office_documents(): void
    {
        $product = $this->makeProduct();
        $this->activateProduct($this->acme, $product);
        $supplier = $this->makeSupplier($this->acme);
        $this->makeUnpaid();

        $this->assertRefusedAsUnpaid(fn () => $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [$this->invoiceLine($product, 2, 800)])), 'a supplier invoice');
        $this->assertRefusedAsUnpaid(fn () => $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($supplier, [$this->quickReceiveLine($product, 2)])), 'a quick-receive');
        $this->assertRefusedAsUnpaid(fn () => $this->postCount($this->acme, $this->manager, 'opening_stock', [[$product, 20]]), 'opening stock');
        $this->assertRefusedAsUnpaid(fn () => $this->asUser($this->acme, $this->manager, fn (User $user) => app(SupplierPayments::class)->record($supplier, 5000, self::today(), 'cash', null, $user)), 'a supplier payment');

        $this->assertSame(0, $this->documentCount(), 'nothing was written');
        $this->assertSame(0, (int) $this->balance($this->acme, $product['product_id']));
    }

    public function test_PRM_6_refusal_shown_on_supplier_invoice_page(): void
    {
        $product = $this->makeProduct();
        $this->activateProduct($this->acme, $product);
        $supplier = $this->makeSupplier($this->acme);
        $this->makeUnpaid();

        $restoreRepeater = Repeater::fake();
        try {
            $texts = $this->onPanel($this->acme, $this->manager, function () use ($supplier, $product) {
                Livewire::test(CreateSupplierInvoice::class)
                    ->fillForm([
                        'supplier_id' => $supplier,
                        'invoice_number' => 'INV-3001',
                        'invoice_date' => self::today(),
                        'reissue_confirmed' => false,
                        'lines' => [[
                            'product_id' => $product['product_id'],
                            'pack_id' => $product['pack_id'],
                            'billed_packs' => 2,
                            'bonus_packs' => 0,
                            'rate_paisa' => 800,
                            'discount_paisa' => 0,
                            'tax_paisa' => 0,
                            'quick_receive_line_id' => null,
                        ]],
                    ])
                    ->call('create');

                return $this->notificationTexts();
            });
        } finally {
            $restoreRepeater();
        }

        $this->assertContains(self::REFUSAL, $texts);
        $this->assertSame(0, $this->documentCount());
    }

    public function test_PRM_6_master_data_stays_editable(): void
    {
        $customer = $this->makeCustomer($this->acme);
        $this->makeUnpaid();

        $this->asUser($this->acme, $this->manager, fn (User $user) => app(CustomerAdmin::class)->update($user, $customer, 'Bilal Ahmed', '', 0));

        $this->assertSame('Bilal Ahmed', $this->fixture()->selectOne('select name from customers where id = ?', [$customer])->name);
    }

    public function test_PRM_6_new_paid_through_date_lifts_read_only(): void
    {
        $product = $this->makeProduct();
        $this->activateProduct($this->acme, $product);
        $this->makeUnpaid();
        $this->assertTrue($this->unpaid());

        [$exit] = $this->paidThroughCommand('acme', self::today(30));
        $this->assertSame(0, $exit);

        $this->assertFalse($this->unpaid());
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$product, 20]]);
        $this->assertSame(20, $this->balance($this->acme, $product['product_id']));
    }

    public function test_PRM_6_pending_bills_still_sync_and_post(): void
    {
        $product = $this->makeProduct();
        $this->activateProduct($this->acme, $product);
        $device = $this->makeDevice($this->acme);
        $this->makeUnpaid();

        $sale = $this->sale($device, 1, [$this->saleLine($product['product_id'], $product['pack_id'], 2)]);
        $response = $this->sendSale($device, $sale)->assertOk();

        $this->assertSame('acknowledged', $response->json('results.0.status'));
        $this->assertContains($this->postingOf($sale['doc_id'])->status, ['posted', 'posted_flagged']);
        $this->assertSame(-2, $this->balance($this->acme, $product['product_id']));
    }

    public function test_PRM_6_sync_responses_carry_store_unpaid(): void
    {
        $product = $this->makeProduct();
        $this->activateProduct($this->acme, $product);
        $device = $this->makeDevice($this->acme);

        $this->setPaidThrough(self::today(30));
        $this->assertFalse($this->state($device)->assertOk()->json('store_unpaid'));
        $this->assertFalse($this->sendSale($device, $this->sale($device, 1, [$this->saleLine($product['product_id'], $product['pack_id'], 1)]))->assertOk()->json('store_unpaid'));

        $this->makeUnpaid();
        $this->assertTrue($this->state($device)->assertOk()->json('store_unpaid'));
        $this->assertTrue($this->sendSale($device, $this->sale($device, 2, [$this->saleLine($product['product_id'], $product['pack_id'], 1)]))->assertOk()->json('store_unpaid'));

        $this->setPaidThrough(null);
        $this->assertFalse($this->state($device)->assertOk()->json('store_unpaid'));
    }

    public function test_PRM_6_approvals_refused_when_unpaid(): void
    {
        $device = $this->makeDevice($this->acme);
        $approver = $this->userWithPin($this->acme, 'm2@acme.example', '4321', 'manager');
        $cashier = $this->userWithPin($this->acme, 'c@acme.example', '1111', 'cashier');
        $this->makeUnpaid();

        $refused = $this->approve($device, 'void_bill', $approver, '4321', $cashier);

        $refused->assertStatus(403);
        $this->assertSame('store_unpaid', $refused->json('error'));
        $this->assertSame(0, (int) $this->fixture()->selectOne('select count(*) as n from approvals where tenant_id = ?', [$this->acme['tenant_id']])->n);

        $this->setPaidThrough(self::today(30));
        $this->approve($device, 'void_bill', $approver, '4321', $cashier)->assertCreated();
    }

    public function test_PRM_6_payment_due_banner_during_grace(): void
    {
        $this->setPaidThrough(self::today(30));
        $this->assertStringNotContainsString('Payment due', $this->pageText($this->acme, $this->owner, '/admin'));

        $this->setPaidThrough(self::today(-1));
        $readOnlyOn = CarbonImmutable::parse(self::today(7))->format('j M Y');
        $banner = "Payment due: this store becomes read-only for new entries on {$readOnlyOn}.";

        $this->assertStringContainsString($banner, $this->pageText($this->acme, $this->owner, '/admin'));
        $this->assertStringContainsString($banner, $this->pageText($this->acme, $this->manager, '/admin'));
        $this->assertStringNotContainsString('This store is unpaid', $this->pageText($this->acme, $this->owner, '/admin'));
    }

    public function test_PRM_6_unpaid_banner_once_unpaid(): void
    {
        $this->makeUnpaid();

        $text = $this->pageText($this->acme, $this->owner, '/admin');

        $this->assertStringContainsString('This store is unpaid: new entries are blocked. You can still view, export and sync.', $text);
        $this->assertStringNotContainsString('Payment due', $text);
    }
}

<?php

namespace Tests\Feature\Stock;

use App\Filament\Pages\StoreSettings;
use App\Filament\Resources\QuickReceives\Pages\CreateQuickReceive;
use App\Filament\Resources\ReceiptLots\Pages\ListReceiptLots;
use App\Filament\Resources\SupplierInvoices\Pages\CreateSupplierInvoice;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * The back-office receiving screens in the Filament admin panel: owner and manager only, posting
 * through the Stock services (STK-6, Q-093). Resource, page and field names: CostingFixtures.
 */
class ReceivingScreensTest extends TestCase
{
    use CostingFixtures;
    use SalesFixtures;

    private array $acme;

    private int $manager;

    private int $supplier;

    private array $tablet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $this->tablet['product_id'], 8500, 20);
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);
    }

    /** Runs a Livewire test of a panel page as the user, inside the tenant transaction a request would have. */
    private function onPanel(int $userId, \Closure $test): void
    {
        $restoreRepeater = Repeater::fake();

        try {
            $this->asUser($this->acme, $userId, function (User $user) use ($test) {
                $this->actingAs($user);
                Filament::setCurrentPanel('admin');
                $test();
            });
        } finally {
            $restoreRepeater();
        }
    }

    public function test_STK_6_purchase_invoice_screen_posts_invoice(): void
    {
        $this->onPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->fillForm([
                'supplier_id' => $this->supplier,
                'invoice_number' => 'INV-1001',
                'invoice_date' => '2026-12-10',
                'reissue_confirmed' => false,
                'lines' => [[
                    'product_id' => $this->tablet['product_id'],
                    'pack_id' => $this->tablet['pack_id'],
                    'billed_packs' => 5,
                    'bonus_packs' => 1,
                    'rate' => '90',
                    'discount' => '22.50',
                    'tax' => '4.27',
                    'quick_receive_line_id' => null,
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors());

        $invoice = $this->fixture()->selectOne('select * from supplier_invoices');
        $this->assertNotNull($invoice, 'the invoice was posted');
        $this->assertSame([$this->supplier, 'INV-1001', '2026-12-10'], [$invoice->supplier_id, $invoice->invoice_number, $invoice->invoice_date]);
        $document = $this->fixture()->selectOne('select * from documents where id = ?', [$invoice->document_id]);
        $this->assertSame(['purchase', 'back_office', $this->manager], [$document->doc_type, $document->source, $document->created_by_user_id]);
        $this->assertSame([[$this->tablet['product_id'], 120]], $this->movementsOf($invoice->document_id));
        // Posted by the service: E1's figures.
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 59177);
    }

    public function test_STK_6_purchase_invoice_amounts_are_rupees_and_a_rate_above_mrp_is_pointed_out(): void
    {
        // Typed in rupees (Q-264): "1,290.50" is an amount, "1.2.3" is not.
        $line = ['product_id' => $this->tablet['product_id'], 'pack_id' => $this->tablet['pack_id'], 'billed_packs' => 1, 'bonus_packs' => 0, 'discount' => '0', 'tax' => '0', 'quick_receive_line_id' => null];
        $mrp = (int) $this->fixture()->selectOne('select reference_mrp_paisa from packs where id = ?', [$this->tablet['pack_id']])->reference_mrp_paisa;
        $above = (string) (intdiv($mrp, 100) + 1);

        $this->onPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->fillForm(['supplier_id' => $this->supplier, 'invoice_number' => 'INV-RS', 'invoice_date' => '2026-12-10', 'lines' => [$line + ['rate' => '1']]])
            ->assertDontSee("above the pack's MRP")
            ->fillForm(['lines' => [$line + ['rate' => $above]]])
            ->assertSee("above the pack's MRP")
            ->fillForm(['lines' => [$line + ['rate' => '1.2.3']]])
            ->call('create')
            ->assertHasFormErrors(['lines.0.rate'])
            ->fillForm(['lines' => [$line + ['rate' => '1,290.50']]])
            ->call('create')
            ->assertHasNoFormErrors());

        // The warning does not stop the invoice; the amount is stored in paisa.
        $this->assertSame(129050, (int) $this->fixture()->selectOne('select rate_paisa from supplier_invoice_lines')->rate_paisa);
    }

    public function test_STK_6_quick_receive_screen_posts_quick_receive(): void
    {
        $this->onPanel($this->manager, fn () => Livewire::test(CreateQuickReceive::class)
            ->fillForm([
                'supplier_id' => $this->supplier,
                'lines' => [[
                    'product_id' => $this->tablet['product_id'],
                    'pack_id' => $this->tablet['pack_id'],
                    'packs' => 5,
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors());

        $receive = $this->fixture()->selectOne('select * from quick_receives');
        $this->assertNotNull($receive, 'the quick-receive was posted');
        $document = $this->fixture()->selectOne('select * from documents where id = ?', [$receive->document_id]);
        $this->assertSame(['quick_receive', 'back_office', $this->manager], [$document->doc_type, $document->source, $document->created_by_user_id]);
        $this->assertSame(8500, (int) $this->quickReceiveLinesOf($receive->document_id)[0]->rate_paisa, 'the last trade price');
        $this->assertSame([[$this->tablet['product_id'], 100]], $this->movementsOf($receive->document_id));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 140, 58500);
    }

    /** @return list<array{0: ?string, 1: int, 2: ?int}> live lots as [batch number, units, MRP], oldest first */
    private function lots(): array
    {
        return array_map(fn ($l) => [$l->number, (int) $l->units_base_units, $l->printed_mrp_paisa === null ? null : (int) $l->printed_mrp_paisa], $this->fixture()->select(
            'select b.number, l.units_base_units, l.printed_mrp_paisa from receipt_lots l
             left join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             where l.replaced_by_correction_id is null order by l.received_at, l.id'
        ));
    }

    /** One batch row of the invoice screen: expiry as MM/YYYY, MRP in rupees (Q-175). */
    private static function row(int $packs, ?string $number = null, ?string $expiry = null, ?string $mrp = null, bool $notPrinted = false): array
    {
        return ['not_printed' => $notPrinted, 'number' => $number, 'expiry' => $expiry, 'mrp' => $mrp, 'packs' => $packs, 'update_batch_mrp' => false];
    }

    private function invoiceForm(array $rows, string $number = 'INV-1001', bool $checked = false): array
    {
        return [
            'supplier_id' => $this->supplier,
            'invoice_number' => $number,
            'invoice_date' => '2026-12-10',
            'reissue_confirmed' => false,
            'warnings_checked' => $checked,
            'lines' => [[
                'product_id' => $this->tablet['product_id'],
                'pack_id' => $this->tablet['pack_id'],
                'billed_packs' => 5,
                'bonus_packs' => 1,
                'rate' => '90.00',
                'discount' => '0',
                'tax' => '0',
                'quick_receive_line_id' => null,
                'batches' => $rows,
            ]],
        ];
    }

    public function test_STK_2_store_switch_and_invoice_screen_take_batches(): void
    {
        $owner = $this->makeUser($this->acme, 'owner');
        $this->onPanel($owner, fn () => Livewire::test(StoreSettings::class)
            ->fillForm(['batches_at_receiving' => true])
            ->call('save')
            ->assertHasNoFormErrors());
        $this->assertTrue((bool) $this->fixture()->selectOne('select batches_at_receiving from tenants where id = ?', [$this->acme['tenant_id']])->batches_at_receiving);

        // Within six months of today: a warning until the tick is given.
        $soon = now()->addMonths(3)->format('m/Y');
        $this->onPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->fillForm($this->invoiceForm([self::row(6, 'S1', $soon, '300.00')]))
            ->call('create')
            ->assertHasFormErrors(['warnings_checked']));

        $this->onPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->fillForm($this->invoiceForm([self::row(4, 'A1', '06/2028', '300.00'), self::row(2, notPrinted: true)]))
            ->call('create')
            ->assertHasNoFormErrors());

        $this->assertSame([['A1', 80, 30000], [null, 40, null]], $this->lots());
        $this->assertSame('2028-06-30', $this->fixture()->selectOne("select expiry::text as e from batches where number = 'A1'")->e);

        $this->onPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->fillForm($this->invoiceForm([self::row(6, 'B1', '06/2028', '300.505')], 'INV-1002'))
            ->call('create')
            ->assertHasFormErrors());
    }

    public function test_STK_2_quick_receive_screen_takes_mrp_and_batch(): void
    {
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);

        $this->onPanel($this->manager, fn () => Livewire::test(CreateQuickReceive::class)
            ->fillForm([
                'supplier_id' => $this->supplier,
                'warnings_checked' => false,
                'lines' => [[
                    'product_id' => $this->tablet['product_id'],
                    'pack_id' => $this->tablet['pack_id'],
                    'packs' => 5,
                    'mrp' => '300',
                    'batch_number' => 'Q1',
                    'expiry' => '06/2028',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors());

        $this->assertSame([['Q1', 100, 30000]], $this->lots());
    }

    public function test_STK_2_receipt_lots_screen_corrects_lot_and_batch_mrp(): void
    {
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);
        $this->onPanel($this->manager, fn () => Livewire::test(CreateSupplierInvoice::class)
            ->fillForm($this->invoiceForm([self::row(6, notPrinted: true)]))
            ->call('create')
            ->assertHasNoFormErrors());
        $lot = (int) $this->fixture()->selectOne('select id from receipt_lots')->id;

        $this->onPanel($this->manager, fn () => Livewire::test(ListReceiptLots::class)
            ->assertCanSeeTableRecords([$lot])
            ->callTableAction('correct', $lot, data: ['rows' => [self::row(6, 'Z1', '06/2028', '30.00')]])
            ->assertHasNoTableActionErrors());
        $this->assertSame([['Z1', 120, 3000]], $this->lots(), 'a mistyped MRP');

        $fixed = (int) $this->fixture()->selectOne('select id from receipt_lots where replaced_by_correction_id is null')->id;
        $this->onPanel($this->manager, fn () => Livewire::test(ListReceiptLots::class)
            ->callTableAction('correctMrp', $fixed, data: ['mrp' => '300.00'])
            ->assertHasNoTableActionErrors());
        $this->assertSame(30000, (int) $this->fixture()->selectOne("select printed_mrp_paisa from batches where number = 'Z1'")->printed_mrp_paisa);
    }

    public function test_STK_6_cashier_cannot_open_receiving_screens(): void
    {
        $owner = $this->makeUser($this->acme, 'owner');
        $cashier = $this->makeUser($this->acme, 'cashier');
        $qp = $this->makeUser($this->acme, 'qp');
        $sessionKey = Auth::guard('web')->getName();
        $paths = ['/admin/supplier-invoices/create', '/admin/quick-receives/create', '/admin/suppliers', '/admin/receipt-lots'];

        foreach ([[$owner, 200], [$this->manager, 200], [$cashier, 403], [$qp, 403]] as [$userId, $status]) {
            // A fresh session per user: AuthenticateSession logs out a session whose user changes (Q-100).
            session()->invalidate();
            foreach ($paths as $path) {
                Auth::forgetGuards();
                $this->withSession([$sessionKey => $userId])
                    ->get($this->tenantUrl('acme', $path))
                    ->assertStatus($status);
            }
        }

        // The page itself refuses a cashier, not only the menu.
        Auth::forgetGuards();
        foreach ([CreateSupplierInvoice::class, CreateQuickReceive::class] as $page) {
            $this->onPanel($cashier, fn () => Livewire::test($page)->assertForbidden());
        }

        $this->assertSame(0, $this->fixture()->table('documents')->count());
    }
}

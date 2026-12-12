<?php

namespace Tests\Feature\Stock;

use App\Filament\Resources\QuickReceives\Pages\CreateQuickReceive;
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
                    'rate_paisa' => 9000,
                    'discount_paisa' => 2250,
                    'tax_paisa' => 427,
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

    public function test_STK_6_cashier_cannot_open_receiving_screens(): void
    {
        $owner = $this->makeUser($this->acme, 'owner');
        $cashier = $this->makeUser($this->acme, 'cashier');
        $qp = $this->makeUser($this->acme, 'qp');
        $sessionKey = Auth::guard('web')->getName();
        $paths = ['/admin/supplier-invoices/create', '/admin/quick-receives/create', '/admin/suppliers'];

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

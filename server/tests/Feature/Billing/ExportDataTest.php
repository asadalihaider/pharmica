<?php

namespace Tests\Feature\Billing;

use App\Filament\Pages\ExportData;
use App\Modules\Tenancy\DataExport;
use App\Modules\Tenancy\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 20: the owner's Export data page (PRM-6, Q-220; core-tables.md tenants). Paid or unpaid,
 * the owner downloads CSVs through `App\Modules\Tenancy\DataExport::csv(User $by, string $dataset,
 * ?string $from = null, ?string $to = null): string`; datasets `products` (stock on hand per
 * branch), `customers` (khata balances), `suppliers` (dues), `sales` (sale lines by business date)
 * and `purchases` (supplier invoice lines by invoice date). Amounts in paisa, quantities in base
 * units. Each download is an audit event `export.<dataset>`. The page is /admin/export-data,
 * action `download` with data `dataset`, `from`, `to`.
 */
class ExportDataTest extends TestCase
{
    use AuditFixtures, CostingFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private int $owner;

    private string $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner', 'owner@acme.example');
        $this->branch = $this->fixture()->selectOne('select code from branches where id = ?', [$this->acme['branch_id']])->code;
    }

    private function csv(string $dataset, ?string $from = null, ?string $to = null, ?int $userId = null): string
    {
        return $this->asUser($this->acme, $userId ?? $this->owner, fn (User $user) => app(DataExport::class)->csv($user, $dataset, $from, $to));
    }

    /** @return list<list<string>> the CSV's rows, header first */
    private function rows(string $csv): array
    {
        return array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", $csv), fn ($l) => $l !== '')));
    }

    private static function today(): string
    {
        return CarbonImmutable::now('Asia/Karachi')->toDateString();
    }

    public function test_PRM_6_export_products_with_stock(): void
    {
        $product = $this->makeProduct('Panadol 500mg');
        $this->activateProduct($this->acme, $product);
        $this->counted($this->acme, $product['product_id'], 120, 9600);

        $rows = $this->rows($this->csv('products'));

        $this->assertSame(['branch', 'product_id', 'product', 'counted', 'on_hand_units', 'quarantine_units', 'with_supplier_units'], $rows[0]);
        $this->assertSame([$this->branch, (string) $product['product_id'], 'Panadol 500mg', 'yes', '120', '0', '0'], $rows[1]);
        $this->assertCount(2, $rows);
    }

    public function test_PRM_6_export_customers_with_khata_balances(): void
    {
        $device = $this->makeDevice($this->acme);
        $customer = $this->makeCustomer($this->acme, 'Bilal');
        $this->send($device, [$this->item($device, $this->khataPayment($device, 1, $customer, 50000))])->assertOk();

        $rows = $this->rows($this->csv('customers'));

        $this->assertSame(['branch', 'customer_id', 'name', 'phone', 'credit_limit_paisa', 'khata_balance_paisa'], $rows[0]);
        $this->assertContains([$this->branch, (string) $customer, 'Bilal', '', '0', '-50000'], $rows);
        foreach (array_slice($rows, 1) as $row) {
            $this->assertNotSame((string) $this->suspenseCustomerIdOf(), $row[1], 'the suspense customer is left out');
        }
    }

    private function suspenseCustomerIdOf(): ?int
    {
        return $this->fixture()->selectOne('select id from customers where tenant_id = ? and is_suspense', [$this->acme['tenant_id']])?->id;
    }

    public function test_PRM_6_export_suppliers_with_dues(): void
    {
        $product = $this->makeProduct();
        $this->activateProduct($this->acme, $product);
        $supplier = $this->makeSupplier($this->acme, 'Muller & Phipps');
        $this->postPurchase($this->acme, $this->owner, $this->invoice($supplier, [$this->invoiceLine($product, 3, 800)]));

        $rows = $this->rows($this->csv('suppliers'));

        $this->assertSame(['branch', 'supplier_id', 'supplier', 'balance_paisa', 'last_payment_on', 'last_payment_paisa'], $rows[0]);
        $this->assertSame([$this->branch, (string) $supplier, 'Muller & Phipps', '2400', '', ''], $rows[1]);
    }

    public function test_PRM_6_export_sales_lines_for_date_range(): void
    {
        $product = $this->makeProduct('Panadol 500mg');
        $this->activateProduct($this->acme, $product);
        $this->counted($this->acme, $product['product_id'], 100, 8000);
        $device = $this->makeDevice($this->acme);
        $sale = $this->sale($device, 1, [$this->saleLine($product['product_id'], $product['pack_id'], 2)]);
        $this->sendSale($device, $sale)->assertOk();
        $bill = $this->fixture()->selectOne(
            "select b.receipt_number, d.business_date::text as business_date, l.quantity_base_units, l.paid_paisa, l.cost_paisa
               from sale_bills b join documents d on d.tenant_id = b.tenant_id and d.id = b.document_id
               join sale_lines l on l.tenant_id = b.tenant_id and l.sale_bill_id = b.id
              where b.doc_id = ?",
            [$sale['doc_id']],
        );

        $rows = $this->rows($this->csv('sales', $bill->business_date, $bill->business_date));

        $this->assertSame(['business_date', 'branch', 'receipt_number', 'occurred_at', 'product_id', 'product', 'quantity_base_units', 'paid_paisa', 'cost_paisa', 'returned_base_units', 'voided'], $rows[0]);
        $this->assertCount(2, $rows);
        $line = array_combine($rows[0], $rows[1]);
        $this->assertSame($bill->business_date, $line['business_date']);
        $this->assertSame($bill->receipt_number, $line['receipt_number']);
        $this->assertSame('Panadol 500mg', $line['product']);
        $this->assertSame((string) $bill->quantity_base_units, $line['quantity_base_units']);
        $this->assertSame((string) $bill->paid_paisa, $line['paid_paisa']);
        $this->assertSame((string) $bill->cost_paisa, $line['cost_paisa']);
        $this->assertSame('no', $line['voided']);

        $dayAfter = CarbonImmutable::parse($bill->business_date)->addDay()->toDateString();
        $this->assertCount(1, $this->rows($this->csv('sales', $dayAfter, $dayAfter)), 'outside the range: the header only');
    }

    public function test_PRM_6_export_purchase_lines_for_date_range(): void
    {
        $product = $this->makeProduct('Panadol 500mg', 10);
        $this->activateProduct($this->acme, $product);
        $supplier = $this->makeSupplier($this->acme, 'Muller & Phipps');
        $this->postPurchase($this->acme, $this->owner, $this->invoice($supplier, [$this->invoiceLine($product, 3, 800, bonusPacks: 1)], 'INV-7', '2026-12-10'));

        $rows = $this->rows($this->csv('purchases', '2026-12-01', '2026-12-31'));

        $this->assertSame(['invoice_date', 'branch', 'supplier', 'invoice_number', 'product_id', 'product', 'pack_units', 'billed_packs', 'bonus_packs', 'rate_paisa', 'discount_paisa', 'tax_paisa'], $rows[0]);
        $this->assertSame(['2026-12-10', $this->branch, 'Muller & Phipps', 'INV-7', (string) $product['product_id'], 'Panadol 500mg', '10', '3', '1', '800', '0', '0'], $rows[1]);
        $this->assertCount(1, $this->rows($this->csv('purchases', '2026-12-11', '2026-12-31')));
    }

    public function test_PRM_6_export_works_when_unpaid(): void
    {
        $product = $this->makeProduct('Panadol 500mg');
        $this->activateProduct($this->acme, $product);
        $this->fixture()->update('update tenants set paid_through_date = ? where id = ?', [CarbonImmutable::now('Asia/Karachi')->subDays(30)->toDateString(), $this->acme['tenant_id']]);

        $this->assertCount(2, $this->rows($this->csv('products')));
        $this->assertSame(200, $this->statusFor($this->acme, $this->owner, '/admin/export-data'));
    }

    public function test_PRM_6_only_owner_can_export(): void
    {
        $manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example');

        $this->assertSame(200, $this->statusFor($this->acme, $this->owner, '/admin/export-data'));
        $this->assertSame(403, $this->statusFor($this->acme, $manager, '/admin/export-data'));

        $this->expectException(AuthorizationException::class);
        $this->csv('products', userId: $manager);
    }

    public function test_PRM_6_each_export_is_audited(): void
    {
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(ExportData::class)
            ->callAction('download', data: ['dataset' => 'products'])
            ->assertFileDownloaded('acme-products-'.self::today().'.csv'));
        $this->csv('sales', '2026-12-01', '2026-12-31');

        $this->assertCount(1, $this->auditEvents($this->acme, 'export.products'));
        $sales = $this->auditEvents($this->acme, 'export.sales');
        $this->assertCount(1, $sales);
        $this->assertSame($this->owner, (int) $sales[0]->actor_user_id);
    }
}

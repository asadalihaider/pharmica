<?php

namespace Tests\Feature\Stock;

use App\Filament\Pages\StoreSettings;
use App\Modules\Stock\Data\PurchaseLineData;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 21: tax profiles (ACC-3, D10; Q-094, Q-195). What is built: the unregistered default (no
 * output tax on bills, purchase tax into cost) and input tax on purchases for a registered store.
 * Each line keeps a snapshot of its tax treatment, and changing the profile never changes posted
 * lines. Output tax on sales for a registered store is slice 26: until then the store screen warns
 * when "registered" is chosen.
 *
 * Numbers from docs/worked-examples (E1, E2): 5 boxes of 20 at Rs 90.00, 1 bonus box, discount
 * 2,250, tax 427, onto 40 counted tablets worth 16,000.
 */
class TaxProfilesTest extends TestCase
{
    use CostingFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    private int $owner;

    private int $manager;

    private int $supplier;

    private array $tablet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $this->tablet['product_id'], 9000, 20);
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);
    }

    private function e1Line(): PurchaseLineData
    {
        return $this->invoiceLine($this->tablet, billedPacks: 5, ratePaisa: 9000, bonusPacks: 1, discountPaisa: 2250, taxPaisa: 427);
    }

    public function test_ACC_3_unregistered_sale_posts_no_output_tax(): void
    {
        $sale = $this->sell($this->device, 1, $this->tablet, 10);

        $document = (int) $this->documentOf($sale['doc_id'])->id;
        $this->assertSame(['COGS'], $this->factCategories($document), 'no tax amount on a bill');
        $this->assertSame(0, (int) $this->fixture()->selectOne(
            "select count(*) as n from posting_facts where category like '%TAX%' and document_id = ?",
            [$document],
        )->n);
    }

    public function test_ACC_3_unregistered_purchase_tax_goes_into_cost(): void
    {
        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->e1Line()]));

        // E1: 45,000 - 2,250 + 427 = 43,177 added to 16,000.
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 59177);
        $this->assertSame([], $this->factCategories($purchase));
        $this->assertSame('unregistered', $this->fixture()->selectOne('select tax_profile from supplier_invoices where document_id = ?', [$purchase])->tax_profile);
    }

    public function test_ACC_3_registered_purchase_records_input_tax(): void
    {
        $this->setTaxProfile($this->acme, 'registered');
        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->e1Line()]));

        // E2: the 427 is recoverable, left out of cost.
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 58750);
        $this->assertSame([427], $this->factAmounts($purchase, 'INPUT_TAX'));
    }

    public function test_ACC_3_profile_change_never_changes_posted_lines(): void
    {
        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->e1Line()], number: 'INV-1'));
        $sale = $this->sell($this->device, 1, $this->tablet, 10);
        $invoice = fn () => $this->fixture()->selectOne('select tax_profile from supplier_invoices where document_id = ?', [$purchase])->tax_profile;
        $line = fn () => (array) $this->fixture()->selectOne(
            'select l.* from supplier_invoice_lines l join supplier_invoices i on i.tenant_id = l.tenant_id and i.id = l.supplier_invoice_id where i.document_id = ?',
            [$purchase],
        );
        $before = [$invoice(), $line(), $this->cogsOf($sale)];

        $this->setTaxProfile($this->acme, 'registered');
        $later = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->e1Line()], number: 'INV-2'));

        $this->assertSame($before, [$invoice(), $line(), $this->cogsOf($sale)], 'the earlier invoice and sale are unchanged');
        $this->assertSame([], $this->factCategories($purchase), 'no INPUT_TAX added to the earlier invoice');
        $this->assertSame([427], $this->factAmounts($later, 'INPUT_TAX'), 'only the later one is registered');

        $bytes = $this->fixture()->selectOne("select convert_from(raw_bytes, 'UTF8') as b from inbox where doc_id = ?", [$sale['doc_id']])->b;
        $this->assertSame(['profile' => 'unregistered_retailer', 'output_tax_paisa' => 0], json_decode($bytes, true)['body']['lines'][0]['tax_treatment'], "the sale line's snapshot");
    }

    public function test_ACC_3_choosing_registered_warns_no_output_tax(): void
    {
        $warning = 'Sales still record no output tax';

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->assertDontSee($warning)
            ->fillForm(['tax_profile' => 'registered'])
            ->assertSee($warning)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSee($warning));
        $this->assertSame('registered', $this->fixture()->selectOne('select tax_profile from tenants where id = ?', [$this->acme['tenant_id']])->tax_profile);
    }
}

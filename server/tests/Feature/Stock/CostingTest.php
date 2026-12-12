<?php

namespace Tests\Feature\Stock;

use App\Modules\Stock\Data\PurchaseLineData;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Weighted average cost, COGS at posting and uncounted products (STK-3, STK-7 uncounted costing;
 * Q-092, Q-094, Q-097). Figures (E1) to (E11) are the provisional worked examples in
 * docs/worked-examples/costing.md: a tablet sold in boxes of 20, money in paisa.
 */
class CostingTest extends TestCase
{
    use CostingFixtures;
    use SalesFixtures;

    private array $acme;

    private array $device;

    private int $manager;

    private int $supplier;

    /** A box of 20 tablets. */
    private array $tablet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $this->tablet['product_id'], 9000, 20);
    }

    /** E1's invoice line: 5 boxes at Rs 90.00, bonus 1 box, discount 2,250, further tax 427. */
    private function e1Line(): PurchaseLineData
    {
        return $this->invoiceLine($this->tablet, billedPacks: 5, ratePaisa: 9000, bonusPacks: 1, discountPaisa: 2250, taxPaisa: 427);
    }

    public function test_STK_3_receipt_with_bonus_discount_and_tax_updates_average(): void
    {
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);

        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->e1Line()]));

        // Receipt cost 45,000 - 2,250 + 427 = 43,177 (unregistered: tax is cost); units 100 + 20 bonus.
        $this->assertSame([[$this->tablet['product_id'], 120]], $this->movementsOf($purchase));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 59177, message: 'after the receipt');
        $this->assertSame([], $this->factCategories($purchase), 'a receipt into positive stock derives no amount');

        $document = $this->fixture()->selectOne('select * from documents where id = ?', [$purchase]);
        $this->assertSame(['purchase', 'back_office', null, $this->manager], [$document->doc_type, $document->source, $document->inbox_id, $document->created_by_user_id]);
        $invoice = $this->fixture()->selectOne('select * from supplier_invoices where document_id = ?', [$purchase]);
        $this->assertSame([$this->supplier, 'INV-1001', '2026-12-10', 'unregistered', null], [
            $invoice->supplier_id, $invoice->invoice_number, $invoice->invoice_date, $invoice->tax_profile, $invoice->reissue_confirmed_by_user_id,
        ]);
        $line = $this->fixture()->selectOne('select * from supplier_invoice_lines where supplier_invoice_id = ?', [$invoice->id]);
        $this->assertSame([$this->tablet['product_id'], $this->tablet['pack_id'], 5, 1, 9000, 2250, 427, null], [
            $line->product_id, $line->pack_id, $line->billed_packs, $line->bonus_packs, $line->rate_paisa, $line->discount_paisa, $line->tax_paisa, $line->quick_receive_line_id,
        ]);

        // A sale of 30: COGS = round(59,177 x 30 / 160) = round(11,095.69) = 11,096.
        $sale = $this->sell($this->device, 1, $this->tablet, 30);

        $this->assertSame([11096], $this->cogsOf($sale));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 130, 48081, message: 'after the sale');
    }

    public function test_STK_3_registered_profile_records_input_tax_outside_cost(): void
    {
        $this->setTaxProfile($this->acme, 'registered');
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);

        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->e1Line()]));

        // E2: the 427 is recoverable input tax, left out of cost: receipt cost 42,750.
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 58750);
        $this->assertSame([427], $this->factAmounts($purchase, 'INPUT_TAX'));
        $this->assertSame(['INPUT_TAX'], $this->factCategories($purchase));
        $fact = $this->fixture()->selectOne("select * from posting_facts where document_id = ? and category = 'INPUT_TAX'", [$purchase]);
        $this->assertSame($this->tablet['product_id'], $fact->product_id);
        $this->assertSame([$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']], [$fact->tenant_id, $fact->legal_entity_id, $fact->branch_id]);
        $this->assertSame('registered', $this->fixture()->selectOne('select tax_profile from supplier_invoices where document_id = ?', [$purchase])->tax_profile);
    }

    public function test_STK_3_receipt_into_zero_stock_resets_average(): void
    {
        // E3: Q = 0, V = 0, rate (4,000, 10). Receipt: 5 boxes at 9,000 = 100 tablets costing 45,000.
        $this->counted($this->acme, $this->tablet['product_id'], 0, 0, 4000, 10);

        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 5, 9000)]));

        $this->assertCostState($this->acme, $this->tablet['product_id'], 100, 45000, [45000, 100]);
        $this->assertSame([], $this->factAmounts($purchase, 'COST_VARIANCE'), 'a variance of 0 is not written');

        // The new average is the receipt cost: Rs 4.50 a tablet, not the old Rs 4.00.
        $sale = $this->sell($this->device, 1, $this->tablet, 10);
        $this->assertSame([4500], $this->cogsOf($sale));
    }

    public function test_STK_3_receipt_into_negative_stock_posts_cost_variance(): void
    {
        // E4: Q = -10, V = -4,000 (10 tablets sold at Rs 4.00 before stock arrived).
        $this->counted($this->acme, $this->tablet['product_id'], -10, -4000, 4000, 10);

        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 5, 9000)]));

        // V' = round(45,000 x 90 / 100) = 40,500; COST_VARIANCE = (-4,000 + 45,000) - 40,500 = 500.
        $this->assertSame([[$this->tablet['product_id'], 100]], $this->movementsOf($purchase));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 90, 40500);
        $this->assertSame([500], $this->factAmounts($purchase, 'COST_VARIANCE'));
        $this->assertSame(['COST_VARIANCE'], $this->factCategories($purchase));
        $this->assertSame($this->tablet['product_id'], $this->fixture()->selectOne('select product_id from posting_facts where document_id = ?', [$purchase])->product_id);
    }

    public function test_STK_3_receipt_smaller_than_negative_stock(): void
    {
        // E5: Q = -30, V = -12,000. Receipt: 1 box, 20 tablets costing 9,000.
        $this->counted($this->acme, $this->tablet['product_id'], -30, -12000, 4000, 10);

        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 1, 9000)]));

        // V' = round(9,000 x -10 / 20) = -4,500; COST_VARIANCE = (-12,000 + 9,000) - (-4,500) = 1,500; rate (9,000, 20).
        $this->assertCostState($this->acme, $this->tablet['product_id'], -10, -4500, [9000, 20]);
        $this->assertSame([1500], $this->factAmounts($purchase, 'COST_VARIANCE'));

        // Still negative: a further sale costs at the receipt's rate, Rs 4.50.
        $sale = $this->sell($this->device, 1, $this->tablet, 2, offline: true);
        $this->assertSame([900], $this->cogsOf($sale));
        $this->assertCostState($this->acme, $this->tablet['product_id'], -12, -5400);
    }

    public function test_STK_3_sale_beyond_stock_then_from_negative_stock(): void
    {
        // E6: Q = 20, V = 8,000, rate (8,000, 20).
        $this->counted($this->acme, $this->tablet['product_id'], 20, 8000);

        $first = $this->sell($this->device, 1, $this->tablet, 30, offline: true);

        // COGS = round(8,000 x 30 / 20) = 12,000.
        $this->assertSame([12000], $this->cogsOf($first));
        $this->assertCostState($this->acme, $this->tablet['product_id'], -10, -4000, [8000, 20], 'after the first sale');

        $second = $this->sell($this->device, 2, $this->tablet, 5, offline: true);

        // From negative stock, at the rate: round(8,000 x 5 / 20) = 2,000.
        $this->assertSame([2000], $this->cogsOf($second));
        $this->assertCostState($this->acme, $this->tablet['product_id'], -15, -6000, message: 'after the second sale');
    }

    public function test_STK_3_rounding_leaves_no_remainder(): void
    {
        // E7: Q = 3, V = 1,000; three sales of 1 tablet each.
        $this->counted($this->acme, $this->tablet['product_id'], 3, 1000);

        $sales = [];
        foreach ([1, 2, 3] as $sequence) {
            $sales[] = $this->sell($this->device, $sequence, $this->tablet, 1);
        }

        $this->assertSame([[333], [334], [333]], array_map(fn ($s) => $this->cogsOf($s), $sales));
        $this->assertCostState($this->acme, $this->tablet['product_id'], 0, 0);
    }

    public function test_STK_3_cogs_uses_average_when_sale_posts(): void
    {
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);
        $other = $this->makeProduct('Brufen 400mg', 20, 5000);
        $this->activate($this->acme, $other['product_id'], 2000, 20);
        $this->counted($this->acme, $other['product_id'], 10, 1234);

        // Posts before the receipt: the old average, Rs 4.00.
        $before = $this->sell($this->device, 1, $this->tablet, 10);
        $this->assertSame([4000], $this->cogsOf($before));

        // Q = 30, V = 12,000; the E1 receipt (43,177 for 120) makes Q = 150, V = 55,177.
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->e1Line()]));

        // A two-line sale that happened before the receipt (occurred_at 2026-12-10) but posts after it:
        // the average when it posts, round(55,177 x 30 / 150) = round(11,035.4) = 11,035, not 12,000.
        $lines = [
            $this->saleLine($this->tablet['product_id'], $this->tablet['pack_id'], 30, ['pack_units' => 20]),
            $this->saleLine($other['product_id'], $other['pack_id'], 3, ['pack_units' => 20]),
        ];
        $after = $this->sale($this->device, 2, $lines, ['occurred_at' => '2026-12-10T09:00:00+05:00']);
        $this->sendSale($this->device, $after)->assertOk();
        $this->assertContains($this->postingOf($after['doc_id'])->status, ['posted', 'posted_flagged']);

        // One COGS fact per line, on the line and its product: round(1,234 x 3 / 10) = round(370.2) = 370.
        $documentId = $this->documentOf($after['doc_id'])->id;
        $facts = $this->fixture()->select("select line_id, product_id, amount_paisa from posting_facts where document_id = ? and category = 'COGS' order by line_id", [$documentId]);
        $expected = [
            [$lines[0]['line_id'], $this->tablet['product_id'], 11035],
            [$lines[1]['line_id'], $other['product_id'], 370],
        ];
        usort($expected, fn ($a, $b) => $a[0] <=> $b[0]);
        $this->assertSame($expected, array_map(fn ($f) => [$f->line_id, $f->product_id, (int) $f->amount_paisa], $facts));

        $this->assertCostState($this->acme, $this->tablet['product_id'], 120, 44142);
        $this->assertCostState($this->acme, $other['product_id'], 7, 864);
    }

    public function test_STK_3_posting_facts_immutable_for_app_role(): void
    {
        $this->counted($this->acme, $this->tablet['product_id'], -10, -4000, 4000, 10);
        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 5, 9000)]));
        $sale = $this->sell($this->device, 1, $this->tablet, 3);
        $this->assertSame([500], $this->factAmounts($purchase, 'COST_VARIANCE'));
        $this->assertCount(1, $this->cogsOf($sale));

        // Insert-only: posting facts and the purchase documents (core-tables.md sections 11 and 17).
        foreach (['posting_facts', 'supplier_invoices', 'supplier_invoice_lines', 'quick_receive_lines'] as $table) {
            $grants = DB::selectOne(
                "select has_table_privilege(?, 'SELECT') as s, has_table_privilege(?, 'INSERT') as i, has_table_privilege(?, 'UPDATE') as u,
                        has_table_privilege(?, 'DELETE') as d, has_table_privilege(?, 'TRUNCATE') as t",
                [$table, $table, $table, $table, $table],
            );
            $this->assertSame([true, true, false, false, false], [$grants->s, $grants->i, $grants->u, $grants->d, $grants->t], $table);
        }

        // quick_receives: insert-only except unmatched_flagged_at (Q-095).
        $quick = DB::selectOne(
            "select has_table_privilege('quick_receives', 'INSERT') as i, has_table_privilege('quick_receives', 'DELETE') as d,
                    has_column_privilege('quick_receives', 'unmatched_flagged_at', 'UPDATE') as flag,
                    has_column_privilege('quick_receives', 'received_at', 'UPDATE') as received,
                    has_column_privilege('quick_receives', 'supplier_id', 'UPDATE') as supplier,
                    has_column_privilege('quick_receives', 'document_id', 'UPDATE') as document"
        );
        $this->assertSame([true, false, true, false, false, false], [$quick->i, $quick->d, $quick->flag, $quick->received, $quick->supplier, $quick->document]);

        // The cost state is updated in place by posting, never deleted.
        $costs = DB::selectOne("select has_table_privilege('product_costs', 'UPDATE') as u, has_table_privilege('product_costs', 'DELETE') as d");
        $this->assertSame([true, false], [$costs->u, $costs->d]);

        // As the app role, in the tenant's own transaction, a stored fact cannot be changed or removed.
        foreach (['update posting_facts set amount_paisa = 0', 'delete from posting_facts'] as $sql) {
            try {
                $this->asUser($this->acme, $this->manager, fn () => DB::statement($sql));
                $this->fail("{$sql} was allowed");
            } catch (QueryException $e) {
                $this->assertStringContainsString('42501', $e->getMessage(), $sql);
            }
        }
        $this->assertSame([500], $this->factAmounts($purchase, 'COST_VARIANCE'));
    }

    public function test_STK_3_zero_amount_fact_not_written(): void
    {
        $this->setTaxProfile($this->acme, 'registered');
        // Receipt into zero stock: COST_VARIANCE (0 + 45,000) - 45,000 = 0 (E3).
        $this->counted($this->acme, $this->tablet['product_id'], 0, 0, 4000, 10);
        // A product on hand at no value: its COGS is 0.
        $free = $this->makeProduct('Sample sachet', 20, 0);
        $this->activate($this->acme, $free['product_id'], 0, 20);
        $this->counted($this->acme, $free['product_id'], 10, 0, 0, 10);

        // Registered profile, no tax on the line: INPUT_TAX 0.
        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 5, 9000, taxPaisa: 0)]));
        $sale = $this->sell($this->device, 1, $free, 4);

        $this->assertSame([[$this->tablet['product_id'], 100]], $this->movementsOf($purchase), 'the purchase posted');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 100, 45000);
        $this->assertSame([], $this->factCategories($purchase));
        $saleDocument = (int) $this->documentOf($sale['doc_id'])->id;
        $this->assertSame([[$free['product_id'], -4]], $this->movementsOf($saleDocument), 'the sale posted');
        $this->assertSame([], $this->factCategories($saleDocument));
        $this->assertSame(0, $this->fixture()->table('posting_facts')->where('amount_paisa', 0)->count());
    }

    public function test_STK_3_cost_state_isolated_per_branch_and_tenant(): void
    {
        // A second legal entity and branch of acme, and another tenant, each with the same product.
        $legalEntity2 = $this->fixture()->selectOne('insert into legal_entities (tenant_id) values (?) returning id', [$this->acme['tenant_id']])->id;
        $branch2 = $this->fixture()->selectOne(
            "insert into branches (tenant_id, legal_entity_id, code) values (?, ?, 'B2') returning id",
            [$this->acme['tenant_id'], $legalEntity2],
        )->id;
        $b2 = array_replace($this->acme, ['legal_entity_id' => $legalEntity2, 'branch_id' => $branch2]);
        $b2Manager = $this->makeUser($b2, 'manager', 'manager2@acme.example');
        $b2Device = $this->makeDevice($b2, 'W1');
        $bravo = $this->makeTenant('bravo');
        $bravoManager = $this->makeUser($bravo, 'manager');
        $bravoDevice = $this->makeDevice($bravo);
        $bravoSupplier = $this->makeSupplier($bravo);

        $this->activate($b2, $this->tablet['product_id'], 9000, 20);
        $this->activate($bravo, $this->tablet['product_id'], 9000, 20);
        $this->counted($this->acme, $this->tablet['product_id'], 40, 16000);
        $this->counted($b2, $this->tablet['product_id'], 10, 5000);
        $this->counted($bravo, $this->tablet['product_id'], 40, 20000);

        // A receipt in acme's first branch changes only that branch's cost state.
        $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->e1Line()]));

        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 59177, message: 'acme B1');
        $this->assertCostState($b2, $this->tablet['product_id'], 10, 5000, message: 'acme B2');
        $this->assertCostState($bravo, $this->tablet['product_id'], 40, 20000, message: 'bravo');

        // A receipt by B2's manager lands in B2 (the user's branch, TEN-3): 1 box at 12,000 into Q 10, V 5,000.
        $this->postPurchase($b2, $b2Manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 1, 12000)], 'INV-2001'));
        $this->assertCostState($b2, $this->tablet['product_id'], 30, 17000, message: 'acme B2 after its receipt');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 59177, message: 'acme B1 unchanged');

        // Sales cost at their own branch's and tenant's average.
        $b2Sale = $this->sell($b2Device, 1, $this->tablet, 10);
        $bravoSale = $this->sell($bravoDevice, 1, $this->tablet, 10);
        $this->postPurchase($bravo, $bravoManager, $this->invoice($bravoSupplier, [$this->invoiceLine($this->tablet, 1, 6000)]));

        $this->assertSame([5667], $this->cogsOf($b2Sale), 'round(17,000 x 10 / 30)');
        $this->assertSame([5000], $this->cogsOf($bravoSale), 'round(20,000 x 10 / 40)');
        $this->assertCostState($bravo, $this->tablet['product_id'], 50, 21000, message: 'bravo after its sale and receipt');
        $this->assertCostState($this->acme, $this->tablet['product_id'], 160, 59177, message: 'acme B1 at the end');

        foreach ([[$this->acme, $this->acme['legal_entity_id']], [$b2, $legalEntity2], [$bravo, $bravo['legal_entity_id']]] as [$tenant, $legalEntity]) {
            $row = $this->costRow($tenant, $this->tablet['product_id']);
            $this->assertSame([$tenant['tenant_id'], $legalEntity, $tenant['branch_id']], [$row->tenant_id, $row->legal_entity_id, $row->branch_id]);
        }
        $this->assertSame(3, $this->fixture()->table('product_costs')->count());
    }

    public function test_STK_7_uncounted_sale_costs_at_last_receipt_cost(): void
    {
        // E11: activated at Rs 90.00 a box of 20, never counted (no product_costs row yet).
        $first = $this->sell($this->device, 1, $this->tablet, 6, offline: true);

        // round(9,000 x 6 / 20) = 2,700; no NEGATIVE_STOCK: the quantity is unknown, not negative.
        $this->assertSame([2700], $this->cogsOf($first));
        $this->assertNotContains('NEGATIVE_STOCK', $this->flagsOf($first['doc_id']));
        $this->assertSame(-6, $this->balance($this->acme, $this->tablet['product_id']));

        // A receipt of 100 tablets costing 45,000: no variance; the rate becomes (45,000, 100).
        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 5, 9000)]));
        $this->assertSame([], $this->factCategories($purchase));
        $this->assertSame(94, $this->balance($this->acme, $this->tablet['product_id']));
        $cost = $this->costRow($this->acme, $this->tablet['product_id']);
        $this->assertFalse($cost->counted);
        $this->assertSame([45000, 100], [(int) $cost->rate_amount_paisa, (int) $cost->rate_units]);

        // A sale of 10: round(45,000 x 10 / 100) = 4,500.
        $second = $this->sell($this->device, 2, $this->tablet, 10);
        $this->assertSame([4500], $this->cogsOf($second));
        $this->assertSame(84, $this->balance($this->acme, $this->tablet['product_id']));

        // Left out of stock value until counted.
        $cost = $this->costRow($this->acme, $this->tablet['product_id']);
        $this->assertFalse($cost->counted);
        $this->assertSame(0, (int) $cost->value_paisa);
    }

    public function test_STK_7_uncounted_sale_before_any_receipt_uses_activation_trade_price(): void
    {
        $other = $this->makeProduct('Flagyl 400mg', 10, 2000);
        $this->activate($this->acme, $other['product_id'], 1999, 10);

        // At the activation trade price (STK-7, Q-097): round(9,000 x 3 / 20) = 1,350, and for a pack
        // of 10 at 1,999, round(1,999 x 1 / 10) = round(199.9) = 200 and round(1,999 x 5 / 10) = round(999.5) = 1,000.
        $a = $this->sell($this->device, 1, $this->tablet, 3);
        $b = $this->sell($this->device, 2, $other, 1);
        $c = $this->sell($this->device, 3, $other, 5, offline: true);

        $this->assertSame([1350], $this->cogsOf($a));
        $this->assertSame([200], $this->cogsOf($b));
        $this->assertSame([1000], $this->cogsOf($c), 'still the trade price: no receipt yet');
        $this->assertSame(-6, $this->balance($this->acme, $other['product_id']));
        foreach ([$this->tablet, $other] as $product) {
            $cost = $this->costRow($this->acme, $product['product_id']);
            $this->assertTrue($cost === null || $cost->counted === false, 'still uncounted');
        }
    }

    public function test_STK_7_uncounted_receipt_posts_no_variance(): void
    {
        // Uncounted, ledger quantity -30 after sales at the trade price (Rs 4.50 a tablet).
        $this->sell($this->device, 1, $this->tablet, 30, offline: true);

        // A receipt at a different cost (Rs 5.00): a counted product would post a variance (E5); an uncounted one does not.
        $purchase = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [$this->invoiceLine($this->tablet, 1, 10000)]));

        $this->assertSame([[$this->tablet['product_id'], 20]], $this->movementsOf($purchase));
        $this->assertSame([], $this->factCategories($purchase));
        $this->assertSame(-10, $this->balance($this->acme, $this->tablet['product_id']));
        $cost = $this->costRow($this->acme, $this->tablet['product_id']);
        $this->assertFalse($cost->counted);
        $this->assertSame(0, (int) $cost->value_paisa);
        $this->assertSame([10000, 20], [(int) $cost->rate_amount_paisa, (int) $cost->rate_units]);
        $this->assertSame(0, $this->fixture()->table('posting_facts')->where('category', 'COST_VARIANCE')->count());
    }

    public function test_STK_7_uncounted_product_not_flagged_negative_stock(): void
    {
        // Sold offline with nothing on the ledger: the quantity is unknown, not negative (flags.md, Q-097).
        $sale = $this->sell($this->device, 1, $this->tablet, 12, offline: true);

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($sale['doc_id']));
        $this->assertSame(-12, $this->balance($this->acme, $this->tablet['product_id']));
        $this->assertSame([5400], $this->cogsOf($sale), 'round(9,000 x 12 / 20)');

        // Further below zero, still not flagged.
        $again = $this->sell($this->device, 2, $this->tablet, 8, offline: true);
        $this->assertSame('posted', $this->postingOf($again['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($again['doc_id']));
        $this->assertSame(0, $this->fixture()->table('document_flags')->where('code', 'NEGATIVE_STOCK')->count());
    }

    public function test_STK_3_sale_without_any_cost_flagged_no_cost(): void
    {
        // Not activated in the branch: no receipt, no trade price, no rate (Q-101, method rule 9).
        $unpriced = $this->makeProduct('Unpriced syrup', 1, 25000);
        $lines = [
            $this->saleLine($unpriced['product_id'], $unpriced['pack_id'], 2, ['pack_units' => 1]),
            $this->saleLine($this->tablet['product_id'], $this->tablet['pack_id'], 4, ['pack_units' => 20]),
        ];
        $sale = $this->sale($this->device, 1, $lines);

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status, 'the sale posts');
        $documentId = (int) $this->documentOf($sale['doc_id'])->id;
        $flags = $this->fixture()->select('select line_id, code from document_flags where document_id = ? order by id', [$documentId]);
        $this->assertSame([[$lines[0]['line_id'], 'NO_COST']], array_map(fn ($f) => [$f->line_id, $f->code], $flags), 'a line-level NO_COST on the unpriced line only');

        // No COGS fact for the unpriced line; the priced line costs at the trade price: round(9,000 x 4 / 20) = 1,800.
        $facts = $this->fixture()->select("select line_id, product_id, amount_paisa from posting_facts where document_id = ? and category = 'COGS'", [$documentId]);
        $this->assertSame([[$lines[1]['line_id'], $this->tablet['product_id'], 1800]], array_map(fn ($f) => [$f->line_id, $f->product_id, (int) $f->amount_paisa], $facts));
        $this->assertSame(-2, $this->balance($this->acme, $unpriced['product_id']));

        // A product with a cost is never flagged NO_COST.
        $priced = $this->sell($this->device, 2, $this->tablet, 1);
        $this->assertSame('posted', $this->postingOf($priced['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($priced['doc_id']));
        $this->assertSame([450], $this->cogsOf($priced));
    }

    public function test_STK_7_uncounted_invoice_settling_quick_receive_posts_variance(): void
    {
        // E13: uncounted, rate (9,000, 20) from activation. Quick-receive 5 boxes at Rs 90.00: cost 45,000, rate (45,000, 100).
        $receive = $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->tablet, 5)]));
        $quickLine = (int) $this->quickReceiveLinesOf($receive)[0]->id;
        $this->assertSame(9000, (int) $this->quickReceiveLinesOf($receive)[0]->rate_paisa);

        // A sale of 30: round(45,000 x 30 / 100) = 13,500.
        $first = $this->sell($this->device, 1, $this->tablet, 30);
        $this->assertSame([13500], $this->cogsOf($first));

        // The invoice: 6 boxes at Rs 95.00 = 57,000, settling the 100 quick-received tablets; the extra 20 received normally.
        $invoice = $this->postPurchase($this->acme, $this->manager, $this->invoice($this->supplier, [
            $this->invoiceLine($this->tablet, 6, 9500, quickReceiveLineId: $quickLine),
        ]));

        // Settled part round(57,000 x 100 / 120) = 47,500; D = 2,500, all COST_VARIANCE (on-hand unknown).
        $this->assertSame([2500], $this->factAmounts($invoice, 'COST_VARIANCE'));
        $this->assertSame([], $this->factAmounts($invoice, 'QUICK_RECEIVE_TRUE_UP'));
        $this->assertSame(['COST_VARIANCE'], $this->factCategories($invoice));
        $this->assertSame([[$this->tablet['product_id'], 20]], $this->movementsOf($invoice));
        $this->assertSame(90, $this->balance($this->acme, $this->tablet['product_id']));
        $cost = $this->costRow($this->acme, $this->tablet['product_id']);
        $this->assertFalse($cost->counted);
        $this->assertSame(0, (int) $cost->value_paisa);
        $this->assertSame([57000, 120], [(int) $cost->rate_amount_paisa, (int) $cost->rate_units], 'the whole invoice line');

        // A later sale of 10: round(57,000 x 10 / 120) = 4,750.
        $later = $this->sell($this->device, 2, $this->tablet, 10);
        $this->assertSame([4750], $this->cogsOf($later));
    }
}

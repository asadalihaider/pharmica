<?php

namespace Tests\Feature\Setup;

use Illuminate\Support\Facades\DB;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * `catalog:import {file}`: the operator's CSV import of products and packs into the global catalog
 * by GTIN, unlinked until the catalog slice links them (STK-7, CAT-1, CAT-3; core-tables.md section
 * 3 products and packs; sync-api.yaml ProductItem.linked; Q-113). CSV format: StoreSetupFixtures.
 */
class CatalogImportTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use StoreSetupFixtures;

    private const HEADER = 'gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa';

    /** @return list<object> catalog products (not the suspense product) with their packs, by GTIN */
    private function catalog(): array
    {
        return $this->fixture()->select(
            'select p.id as product_id, p.brand_name, p.manufacturer, p.registration_number, p.concept_id, p.is_suspense,
                    k.id as pack_id, k.gtin, k.pack_units, k.conversion_version, k.reference_mrp_paisa, k.catalog_trade_price_paisa
             from products p join packs k on k.product_id = p.id
             where not p.is_suspense order by k.gtin',
        );
    }

    private function productCount(): int
    {
        return (int) $this->fixture()->selectOne('select count(*) as n from products where not is_suspense')->n;
    }

    public function test_STK_7_catalog_import_adds_unlinked_products_and_packs_by_gtin(): void
    {
        // Global catalog rows are written only by the import, as the owner role (Q-113).
        $grants = DB::selectOne("select has_table_privilege('products', 'INSERT') as p, has_table_privilege('packs', 'INSERT') as k");
        $this->assertSame([false, false], [$grants->p, $grants->k]);

        $augmentin = self::gtin13('896000100001');
        $brufen = self::gtin13('896000100002');
        $file = $this->csvFile(implode("\n", [
            self::HEADER,
            "{$augmentin},Augmentin 625mg,GSK,012345,20,30000,25500",
            "{$brufen},Brufen 400mg,Abbott,,30,9000,",
        ])."\n");

        [$exit, $output] = $this->catalogImportCommand($file);

        $this->assertSame(0, $exit, "catalog:import failed: {$output}");
        $rows = $this->catalog();
        $this->assertCount(2, $rows);
        [$a, $b] = $rows;
        $this->assertSame(
            [$augmentin, 'Augmentin 625mg', 'GSK', '012345', null, false, 20, 1, 30000, 25500],
            [$a->gtin, $a->brand_name, $a->manufacturer, $a->registration_number, $a->concept_id, $a->is_suspense, $a->pack_units, $a->conversion_version, $a->reference_mrp_paisa, $a->catalog_trade_price_paisa],
        );
        $this->assertSame(
            [$brufen, 'Brufen 400mg', 'Abbott', null, null, false, 30, 1, 9000, null],
            [$b->gtin, $b->brand_name, $b->manufacturer, $b->registration_number, $b->concept_id, $b->is_suspense, $b->pack_units, $b->conversion_version, $b->reference_mrp_paisa, $b->catalog_trade_price_paisa],
        );
        $this->assertNotSame($a->product_id, $b->product_id, 'one product per line');

        // Nothing is activated in any store: activation needs the store's own trade price (STK-7).
        $this->assertSame(0, $this->fixture()->table('tenant_products')->count());

        // The imported products reach every device's catalog, unlinked (CAT-3, sync-api.yaml ProductItem).
        $acme = $this->makeTenant('acme');
        $state = $this->state($this->makeDevice($acme))->assertOk();
        $products = collect($state->json('changes.products'))->keyBy('id');
        $this->assertTrue($products->has($a->product_id) && $products->has($b->product_id), 'both products in /sync/state');
        $this->assertFalse($products[$a->product_id]['linked']);
        $this->assertSame('Augmentin 625mg', $products[$a->product_id]['name']);
        $packs = collect($state->json('changes.packs'))->keyBy('id');
        $this->assertSame([$augmentin, 20, $a->product_id], [$packs[$a->pack_id]['gtin'], $packs[$a->pack_id]['pack_units'], $packs[$a->pack_id]['product_id']]);
    }

    public function test_STK_7_catalog_import_is_idempotent_and_reports_bad_rows(): void
    {
        $augmentin = self::gtin13('896000100001');
        $brufen = self::gtin13('896000100002');
        $first = $this->csvFile(implode("\n", [
            self::HEADER,
            "{$augmentin},Augmentin 625mg,GSK,012345,20,30000,25500",
            "{$brufen},Brufen 400mg,Abbott,,30,9000,",
        ])."\n");

        [$exit, $output] = $this->catalogImportCommand($first);
        $this->assertSame(0, $exit, "catalog:import failed: {$output}");
        $once = $this->catalog();
        $this->assertCount(2, $once);

        // The same file again changes nothing.
        [$exit, $output] = $this->catalogImportCommand($first);
        $this->assertSame(0, $exit, "catalog:import (again) failed: {$output}");
        $this->assertEquals($once, $this->catalog());
        $this->assertSame(2, $this->productCount());

        // A file with a known GTIN (different details: skipped, unchanged), one new good line and
        // bad lines. Line numbers count the header as line 1.
        $flagyl = self::gtin13('896000100003');
        $second = $this->csvFile(implode("\n", [
            self::HEADER,                                                   // 1
            "{$augmentin},Augmentin changed,Other,999,10,1,1",              // 2 known GTIN
            "{$flagyl},Flagyl 400mg,Sanofi,R-77,10,2000,1800",              // 3 good
            ',No GTIN,Sanofi,,10,2000,1800',                                // 4 empty gtin
            'ABC1234567890,Letters,Sanofi,,10,2000,1800',                   // 5 gtin not digits
            self::gtin13('896000100004').',,Sanofi,,10,2000,1800',          // 6 empty brand_name
            self::gtin13('896000100005').',Zero units,Sanofi,,0,2000,1800', // 7 pack_units 0
            self::gtin13('896000100006').',Word units,Sanofi,,ten,2000,',   // 8 pack_units not a number
            self::gtin13('896000100007').',Rupees MRP,Sanofi,,10,300.50,',  // 9 MRP not integer paisa
            self::gtin13('896000100008').',Minus TP,Sanofi,,10,2000,-5',    // 10 negative trade price
            self::gtin13('896000100009').',No maker,,,10,2000,',            // 11 empty manufacturer
        ])."\n");

        [, $output] = $this->catalogImportCommand($second);

        foreach ([4, 5, 6, 7, 8, 9, 10, 11] as $line) {
            $this->assertMatchesRegularExpression("/\\bline {$line}\\b/i", $output, "bad line {$line} is reported");
        }
        // Only the good new line was added; the known GTIN kept its pack and product as they were.
        $this->assertSame(3, $this->productCount());
        $rows = collect($this->catalog())->keyBy('gtin');
        $this->assertSame([$augmentin, $brufen, $flagyl], collect($this->catalog())->pluck('gtin')->sort()->values()->all());
        $this->assertEquals($once[0], $rows[$augmentin]);
        $this->assertSame(['Flagyl 400mg', 'Sanofi', 'R-77', 10, 2000, 1800], [
            $rows[$flagyl]->brand_name, $rows[$flagyl]->manufacturer, $rows[$flagyl]->registration_number,
            $rows[$flagyl]->pack_units, $rows[$flagyl]->reference_mrp_paisa, $rows[$flagyl]->catalog_trade_price_paisa,
        ]);
        $this->assertSame(3, (int) $this->fixture()->selectOne('select count(*) as n from packs k join products p on p.id = k.product_id where not p.is_suspense')->n);

        // A file with another header, or no file at all, is refused as a whole.
        $wrongHeader = $this->csvFile("gtin,name,maker,reg,units,mrp,tp\n".self::gtin13('896000100010').",Panadol,GSK,,10,1000,800\n");
        [$exit] = $this->catalogImportCommand($wrongHeader);
        $this->assertNotSame(0, $exit, 'a file with another header was accepted');
        [$exit] = $this->catalogImportCommand(sys_get_temp_dir().'/pharmica-no-such-file-'.bin2hex(random_bytes(4)).'.csv');
        $this->assertNotSame(0, $exit, 'a missing file was accepted');
        $this->assertSame(3, $this->productCount());
    }

    public function test_STK_7_catalog_import_groups_packs_of_one_product(): void
    {
        $g = fn (int $n) => self::gtin13(sprintf('8960004%05d', $n));
        $file = $this->csvFile(implode("\n", [
            self::HEADER,
            "{$g(1)},Augmentin 625mg,GSK,R-100,10,3000,2500",   // product A
            "{$g(2)},Augmentin 625mg,GSK,R-100,100,30000,25000", // A again: another pack of A
            "{$g(3)},Augmentin 625mg,GSK,,10,3000,",            // empty registration: not A (product B)
            "{$g(4)},Augmentin 625mg,GSK,,20,6000,",            // empty matches empty: B again
            "{$g(5)},Augmentin 625mg,Abbott,R-100,10,3000,",    // another manufacturer (product C)
            "{$g(6)},Augmentin 1g,GSK,R-100,10,4000,",          // another brand (product D)
            "{$g(7)},Augmentin 625mg,GSK,R-101,10,3000,",       // another registration (product E)
        ])."\n");

        [$exit, $output] = $this->catalogImportCommand($file);

        $this->assertSame(0, $exit, "catalog:import failed: {$output}");
        $productOf = collect($this->catalog())->mapWithKeys(fn ($r) => [$r->gtin => $r->product_id]);
        $this->assertCount(7, $productOf, 'one pack per line');
        $this->assertSame($productOf[$g(1)], $productOf[$g(2)], 'same brand, manufacturer and registration: one product (Q-118)');
        $this->assertSame($productOf[$g(3)], $productOf[$g(4)], 'an empty registration matches an empty one');
        $distinct = [$productOf[$g(1)], $productOf[$g(3)], $productOf[$g(5)], $productOf[$g(6)], $productOf[$g(7)]];
        $this->assertCount(5, array_unique($distinct), 'every other difference is another product');
        $this->assertSame(5, $this->productCount());

        // The product's packs keep their own units and prices.
        $packs = collect($this->catalog())->keyBy('gtin');
        $this->assertSame([10, 3000, 2500, 'R-100'], [$packs[$g(1)]->pack_units, $packs[$g(1)]->reference_mrp_paisa, $packs[$g(1)]->catalog_trade_price_paisa, $packs[$g(1)]->registration_number]);
        $this->assertSame([100, 30000, 25000], [$packs[$g(2)]->pack_units, $packs[$g(2)]->reference_mrp_paisa, $packs[$g(2)]->catalog_trade_price_paisa]);
        $this->assertNull($packs[$g(3)]->registration_number);

        // Importing the file again changes nothing.
        $before = $this->catalog();
        [$exit] = $this->catalogImportCommand($file);
        $this->assertSame(0, $exit);
        $this->assertEquals($before, $this->catalog());
    }

    public function test_STK_7_later_import_joins_existing_product(): void
    {
        $g = fn (int $n) => self::gtin13(sprintf('8960005%05d', $n));
        // Already in the catalog: a product from an earlier import, and one with no registration.
        [$exit, $output] = $this->catalogImportCommand($this->csvFile(self::HEADER."\n{$g(1)},Augmentin 625mg,GSK,R-100,10,3000,2500\n"));
        $this->assertSame(0, $exit, "catalog:import failed: {$output}");
        $augmentin = (int) $this->fixture()->selectOne('select product_id from packs where gtin = ?', [$g(1)])->product_id;
        $panadol = $this->makeProduct('Panadol 500mg', 10, 1000); // manufacturer GSK, no registration

        $file = $this->csvFile(implode("\n", [
            self::HEADER,
            "{$g(2)},Augmentin 625mg,GSK,R-100,100,30000,25000", // a new pack of Augmentin (Q-120)
            "{$g(3)},Panadol 500mg,GSK,,100,9000,",              // a new pack of Panadol: empty matches empty
            "{$g(4)},Augmentin 625mg,GSK,R-200,10,3000,",        // another registration: a new product
        ])."\n");
        [$exit, $output] = $this->catalogImportCommand($file);

        $this->assertSame(0, $exit, "catalog:import failed: {$output}");
        $productOf = fn (string $gtin) => (int) $this->fixture()->selectOne('select product_id from packs where gtin = ?', [$gtin])->product_id;
        $this->assertSame($augmentin, $productOf($g(2)), 'joins the existing product as a new pack');
        $this->assertSame($panadol['product_id'], $productOf($g(3)));
        $this->assertNotContains($productOf($g(4)), [$augmentin, $panadol['product_id']]);
        $this->assertSame(3, $this->productCount());
        $this->assertSame(
            [[10, 3000], [100, 30000]],
            array_map(fn ($r) => [(int) $r->pack_units, (int) $r->reference_mrp_paisa], $this->fixture()->select(
                'select pack_units, reference_mrp_paisa from packs where product_id = ? order by pack_units',
                [$augmentin],
            )),
        );
        $this->assertSame(
            ['Augmentin 625mg', 'GSK', 'R-100'],
            array_values((array) $this->fixture()->selectOne('select brand_name, manufacturer, registration_number from products where id = ?', [$augmentin])),
            'the existing product is unchanged',
        );
    }
}

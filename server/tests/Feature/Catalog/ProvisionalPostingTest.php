<?php

namespace Tests\Feature\Catalog;

use Tests\Support\CatalogFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 18: unlinked products and provisional items at posting (CAT-3; Q-038, Q-040, Q-214, Q-215;
 * flags.md `UNLINKED_PRODUCT`, `PROVISIONAL_ITEM`, `PROVISIONAL_NAME_ONLY`; core-tables.md section
 * 19h `queue_provisional_item`).
 */
class ProvisionalPostingTest extends TestCase
{
    use CatalogFixtures, CostingFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
    }

    /** @return array<string, list<array{0: string, 1: ?array}>> flags by line, as [code, details] */
    private function flagsByLine(string $docId): array
    {
        $byLine = [];
        foreach ($this->flagRowsOf($docId) as $flag) {
            if ($flag->code !== 'NO_COST') {
                $byLine[$flag->line_id][] = [$flag->code, $flag->details];
            }
        }

        return $byLine;
    }

    public function test_CAT_3_unlinked_product_line_flagged(): void
    {
        $unlinked = $this->makeProduct('Herbal syrup', linked: false);
        $this->activateProduct($this->acme, $unlinked);
        $line = $this->saleLine($unlinked['product_id'], $unlinked['pack_id'], 2);
        $sale = $this->sale($this->device, 1, [$line]);

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame([$line['line_id'] => [['UNLINKED_PRODUCT', ['product_id' => $unlinked['product_id']]]]], $this->flagsByLine($sale['doc_id']));
        $this->assertSame(-2, $this->balance($this->acme, $unlinked['product_id']), 'it sells as itself');
    }

    public function test_CAT_3_linked_product_line_not_flagged(): void
    {
        $linked = $this->makeProduct('Panadol 500mg');
        $this->activateProduct($this->acme, $linked);
        $sale = $this->sale($this->device, 1, [$this->saleLine($linked['product_id'], $linked['pack_id'], 2)]);

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($sale['doc_id']));
    }

    public function test_CAT_3_provisional_scan_line_flagged_against_suspense(): void
    {
        $line = $this->provisionalLine('8961234567890', 'Imported cream', 2, 25000);
        $sale = $this->sale($this->device, 1, [$line]);

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status);
        // details is jsonb, which keeps no key order: compare as maps.
        $this->assertEquals([$line['line_id'] => [['PROVISIONAL_ITEM', [
            'client_uuid' => $line['item']['client_uuid'],
            'scan_code' => '8961234567890',
            'name' => 'Imported cream',
            'quantity_base_units' => 2,
            'pack_mrp_paisa' => 25000,
            'matches_product_id' => null,
        ]]]], $this->flagsByLine($sale['doc_id']));
        $this->assertSame(-2, $this->balance($this->acme, $this->suspenseProductId()), 'stock against the suspense product (Q-038)');
    }

    public function test_CAT_3_provisional_name_only_line_flagged_twice(): void
    {
        $line = $this->provisionalLine(null, 'Desi ghutti', 1, 12000);
        $sale = $this->sale($this->device, 1, [$line]);

        $this->sendSale($this->device, $sale)->assertOk();

        $flags = $this->flagsByLine($sale['doc_id'])[$line['line_id']];
        $this->assertSame(['PROVISIONAL_ITEM', 'PROVISIONAL_NAME_ONLY'], array_column($flags, 0));
        $this->assertEquals(['client_uuid' => $line['item']['client_uuid'], 'scan_code' => null, 'name' => 'Desi ghutti', 'quantity_base_units' => 1, 'pack_mrp_paisa' => 12000, 'matches_product_id' => null], $flags[0][1]);
        $this->assertSame(['name' => 'Desi ghutti'], $flags[1][1]);
    }

    public function test_CAT_3_provisional_scan_matching_catalog_still_posts_as_sent(): void
    {
        $known = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activateProduct($this->acme, $known);
        $gtin = self::gtin13('896000400001');
        $this->setGtin($known['pack_id'], $gtin);
        $line = $this->provisionalLine($gtin, null, 1, 30000);
        $sale = $this->sale($this->device, 1, [$line]);

        $this->sendSale($this->device, $sale)->assertOk();

        $flags = $this->flagsByLine($sale['doc_id'])[$line['line_id']];
        $this->assertSame('PROVISIONAL_ITEM', $flags[0][0]);
        $this->assertSame($known['product_id'], $flags[0][1]['matches_product_id']);
        $this->assertNull($this->balance($this->acme, $known['product_id']), 'the known product is not moved');
        $this->assertSame(-1, $this->balance($this->acme, $this->suspenseProductId()));
    }

    public function test_CAT_3_provisional_item_queued_once_per_scan_code(): void
    {
        $other = $this->makeTenant('other');
        $otherDevice = $this->makeDevice($other);
        $cashier = $this->makeUser($this->acme, 'cashier');

        $first = $this->sale($this->device, 1, [$this->provisionalLine('8961234567890', null), $this->provisionalLine(null, 'Desi Ghutti')], body: ['cashier_user_id' => $cashier]);
        $second = $this->sale($this->device, 2, [$this->provisionalLine('8961234567890', 'Cream'), $this->provisionalLine(null, 'desi ghutti')]);
        $elsewhere = $this->sale($otherDevice, 1, [$this->provisionalLine('8961234567890', null), $this->provisionalLine(null, 'Desi ghutti')]);
        $this->sendSale($this->device, $first)->assertOk();
        $this->sendSale($this->device, $second)->assertOk();
        $this->sendSale($otherDevice, $elsewhere)->assertOk();

        $rows = $this->queueRows();
        $this->assertCount(3, $rows, 'one row per scan code across stores, one per store and name');
        [$scan, $name, $otherName] = $rows;
        $this->assertSame(
            ['provisional', 'sale', '8961234567890', null, $this->acme['tenant_id'], $this->acme['branch_id'], $cashier, null],
            [$scan->kind, $scan->source, $scan->scan_code, $scan->name, (int) $scan->requested_tenant_id, (int) $scan->requested_branch_id, (int) $scan->requested_user_id, $scan->product_id],
        );
        $this->assertSame([null, 'Desi Ghutti', $this->acme['tenant_id']], [$name->scan_code, $name->name, (int) $name->requested_tenant_id]);
        $this->assertSame([null, 'Desi ghutti', $other['tenant_id']], [$otherName->scan_code, $otherName->name, (int) $otherName->requested_tenant_id]);
        $due = $this->fixture()->selectOne('select link_due_at(?::timestamptz) = ?::timestamptz as same', [$scan->requested_at, $scan->due_at])->same;
        $this->assertTrue($due);
    }

    public function test_CAT_3_link_provisional_closes_row_and_changes_no_posting(): void
    {
        $line = $this->provisionalLine('8961234567890', 'Imported cream', 3);
        $sale = $this->sale($this->device, 1, [$line]);
        $this->sendSale($this->device, $sale)->assertOk();
        $flagsBefore = $this->flagRowsOf($sale['doc_id']);
        $row = $this->queueRows()[0];
        $product = $this->makeProduct('Imported cream 30g', 1, 25000, linked: false);

        [$exit] = $this->operator('catalog:link-provisional', ['row' => $row->id, 'product' => $product['product_id']], staff: false);
        $this->assertSame(1, $exit, 'needs --staff');

        [$exit, $output] = $this->operator('catalog:link-provisional', ['row' => $row->id, 'product' => $product['product_id']]);
        $this->assertSame(0, $exit, $output);
        $row = $this->queueRows()[0];
        $this->assertSame([$product['product_id'], $this->staffUserId()], [(int) $row->product_id, (int) $row->linked_by_staff_user_id]);
        $this->assertNotNull($row->linked_at);
        $this->assertEquals($flagsBefore, $this->flagRowsOf($sale['doc_id']), 'posted flags unchanged');
        $this->assertSame(-3, $this->balance($this->acme, $this->suspenseProductId()), 'suspense stock not moved');
        $this->assertNull($this->balance($this->acme, $product['product_id']));

        [$exit] = $this->operator('catalog:link-provisional', ['row' => $row->id, 'product' => $product['product_id']]);
        $this->assertSame(1, $exit, 'already linked');

        $this->makeProduct('Queued product', linked: false);
        $this->fixture()->insert(
            "insert into catalog_link_queue (kind, source, product_id, requested_at, due_at) select 'product', 'import', id, now(), now() from products where brand_name = 'Queued product'",
        );
        $productRow = $this->fixture()->selectOne("select id from catalog_link_queue where kind = 'product'");
        [$exit] = $this->operator('catalog:link-provisional', ['row' => $productRow->id, 'product' => $product['product_id']]);
        $this->assertSame(1, $exit, 'a product row is linked with catalog:link');
    }
}

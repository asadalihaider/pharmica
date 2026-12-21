<?php

namespace Tests\Feature\Catalog;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\CatalogFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 18: linking products to medicine concepts and the linking queue (CAT-3; Q-211, Q-213,
 * Q-216; core-tables.md section 19h). Commands: CatalogFixtures.
 */
class LinkingTest extends TestCase
{
    use CatalogFixtures, CostingFixtures, DeviceFixtures, SalesFixtures, StoreSetupFixtures;

    private const HEADER = 'gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa';

    /** @return list<int> product IDs added by a catalog import of these brands */
    private function import(string ...$brands): array
    {
        $lines = [self::HEADER];
        foreach ($brands as $i => $brand) {
            $lines[] = self::gtin13(sprintf('8960002%05d', $i + 1)).",{$brand},GSK,,10,1000,800";
        }
        [$exit, $output] = $this->catalogImportCommand($this->csvFile(implode("\n", $lines)."\n"));
        $this->assertSame(0, $exit, "catalog:import failed: {$output}");

        return array_map(
            fn ($b) => (int) $this->fixture()->selectOne('select id from products where brand_name = ?', [$b])->id,
            $brands,
        );
    }

    public function test_CAT_3_concept_create_and_link_need_staff(): void
    {
        [$exit] = $this->operator('concepts:create', ['ingredients' => 'amoxicillin, clavulanic acid', 'strength' => '500mg/125mg', 'form' => 'tablet'], staff: false);
        $this->assertSame(1, $exit, 'refused without --staff (Q-193)');
        $this->assertSame(0, $this->fixture()->table('concepts')->count());

        [$exit, $output] = $this->operator('concepts:create', ['ingredients' => 'amoxicillin, clavulanic acid', 'strength' => '500mg/125mg', 'form' => 'tablet']);
        $this->assertSame(0, $exit, $output);
        $concept = $this->fixture()->selectOne('select * from concepts');
        $this->assertSame(['amoxicillin, clavulanic acid', '500mg/125mg', 'tablet'], [$concept->ingredients, $concept->strength, $concept->form]);
        $this->assertStringContainsString("Concept {$concept->id}", $output);

        [$exit] = $this->operator('concepts:create', ['ingredients' => 'amoxicillin, clavulanic acid', 'strength' => '500mg/125mg', 'form' => 'tablet']);
        $this->assertSame(1, $exit, 'an exact duplicate is refused');
        $this->assertSame(1, $this->fixture()->table('concepts')->count());

        [$product] = $this->import('Augmentin 625mg');
        [$exit] = $this->operator('catalog:link', ['product' => $product, 'concept' => $concept->id], staff: false);
        $this->assertSame(1, $exit);
        $this->assertNull($this->conceptOf($product));
    }

    public function test_CAT_3_link_sets_concept_and_closes_queue_row(): void
    {
        [$product, $other] = $this->import('Augmentin 625mg', 'Brufen 400mg');
        $concept = $this->makeConcept('amoxicillin', '625mg', 'tablet');

        [$exit, $output] = $this->operator('catalog:link', ['product' => $product, 'concept' => $concept]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($concept, $this->conceptOf($product));
        $this->assertNull($this->conceptOf($other));
        $rows = collect($this->queueRows())->keyBy('product_id');
        $this->assertNotNull($rows[$product]->linked_at);
        $this->assertSame($this->staffUserId(), (int) $rows[$product]->linked_by_staff_user_id);
        $this->assertNull($rows[$other]->linked_at, 'the other product stays in the queue');

        // Counters get the product as linked on their next pull (sync-api.yaml ProductItem.linked).
        $products = collect($this->state($this->makeDevice($this->makeTenant('acme')))->assertOk()->json('changes.products'))->keyBy('id');
        $this->assertTrue($products[$product]['linked']);
        $this->assertFalse($products[$other]['linked']);

        [$exit] = $this->operator('catalog:link', ['product' => $product, 'concept' => 999_999]);
        $this->assertSame(1, $exit, 'an unknown concept is refused');
        [$exit] = $this->operator('catalog:link', ['product' => 999_999, 'concept' => $concept]);
        $this->assertSame(1, $exit, 'an unknown product is refused');
    }

    public function test_CAT_3_relink_is_logged_with_before_and_after(): void
    {
        [$product] = $this->import('Augmentin 625mg');
        $first = $this->makeConcept('amoxicillin', '625mg', 'tablet');
        $second = $this->makeConcept('amoxicillin, clavulanic acid', '500mg/125mg', 'tablet');
        $this->assertSame(0, $this->operator('catalog:link', ['product' => $product, 'concept' => $first])[0]);

        Log::spy();
        [$exit, $output] = $this->operator('catalog:link', ['product' => $product, 'concept' => $second]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($second, $this->conceptOf($product));
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => str_contains($message, 'catalog:link')
            && ($context['product_id'] ?? null) === $product
            && ($context['before_concept_id'] ?? 'x') === $first
            && ($context['after_concept_id'] ?? null) === $second
            && ($context['staff_user_id'] ?? null) === $this->staffUserId());
    }

    public function test_CAT_3_suspense_product_cannot_be_linked(): void
    {
        $concept = $this->makeConcept();

        [$exit] = $this->operator('catalog:link', ['product' => $this->suspenseProductId(), 'concept' => $concept]);

        $this->assertSame(1, $exit);
        $this->assertNull($this->conceptOf($this->suspenseProductId()));
    }

    public function test_CAT_3_catalog_import_queues_new_products(): void
    {
        [$a, $b] = $this->import('Augmentin 625mg', 'Brufen 400mg');

        $rows = $this->queueRows();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame(['product', 'import', null, null, null, null], [$row->kind, $row->source, $row->requested_tenant_id, $row->requested_branch_id, $row->requested_user_id, $row->linked_at]);
            $due = $this->fixture()->selectOne('select link_due_at(?::timestamptz) = ?::timestamptz as same', [$row->requested_at, $row->due_at])->same;
            $this->assertTrue($due, 'due at the same-day target (Q-213)');
        }
        $this->assertEqualsCanonicalizing([$a, $b], array_map(fn ($r) => (int) $r->product_id, $rows));

        // Importing the same file again adds nothing.
        $this->import('Augmentin 625mg', 'Brufen 400mg');
        $this->assertCount(2, $this->queueRows());
    }

    public function test_CAT_3_queue_lists_oldest_first_with_due_times(): void
    {
        [$late, $early, $done] = $this->import('Late Product', 'Early Product', 'Done Product');
        $set = 'update catalog_link_queue set requested_at = ?::timestamptz, due_at = link_due_at(?::timestamptz) where product_id = ?';
        $this->fixture()->update($set, ['2026-12-21 10:00+05', '2026-12-21 10:00+05', $late]);
        $this->fixture()->update($set, ['2026-12-20 19:00+05', '2026-12-20 19:00+05', $early]);
        $this->assertSame(0, $this->operator('catalog:link', ['product' => $done, 'concept' => $this->makeConcept()])[0]);
        $acme = $this->makeTenant('acme');
        $this->fixture()->insert(
            "insert into catalog_link_queue (kind, source, scan_code, requested_tenant_id, requested_branch_id, requested_at, due_at)
             values ('provisional', 'sale', '8961234567890', ?, ?, '2026-12-21 11:00+05', link_due_at('2026-12-21 11:00+05'))",
            [$acme['tenant_id'], $acme['branch_id']],
        );

        [$exit, $output] = $this->operator('catalog:queue');

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('Done Product', $output, 'linked rows are closed');
        $early = strpos($output, 'Early Product');
        $lateAt = strpos($output, 'Late Product');
        $scan = strpos($output, '8961234567890');
        $this->assertNotFalse($early);
        $this->assertNotFalse($lateAt);
        $this->assertNotFalse($scan);
        $this->assertTrue($early < $lateAt && $lateAt < $scan, "oldest first:\n{$output}");
        $this->assertStringContainsString('2026-12-21 12:00', $output, 'the 19:00 request is due at noon the next day (Asia/Karachi)');
        $this->assertStringContainsString('2026-12-21 23:59', $output);
        $this->assertStringContainsString('acme', $output, 'a provisional item names the store that sold it');
    }

    public function test_CAT_3_due_same_day_or_noon_next_day_after_18(): void
    {
        $due = fn (string $at) => $this->fixture()->selectOne(
            "select to_char(link_due_at(?::timestamptz) at time zone 'Asia/Karachi', 'YYYY-MM-DD HH24:MI') as d",
            [$at],
        )->d;

        $this->assertSame('2026-12-21 23:59', $due('2026-12-21 00:00+05'));
        $this->assertSame('2026-12-21 23:59', $due('2026-12-21 13:00+05'));
        $this->assertSame('2026-12-21 23:59', $due('2026-12-21 17:59:59+05'));
        $this->assertSame('2026-12-22 12:00', $due('2026-12-21 18:00+05'));
        $this->assertSame('2026-12-22 12:00', $due('2026-12-21 23:30+05'));
        $this->assertSame('2026-12-22 12:00', $due('2026-12-21 14:00+00'), '19:00 in Karachi');
    }

    public function test_CAT_3_unlinked_lists_store_active_unlinked_products(): void
    {
        $acme = $this->makeTenant('acme');
        $other = $this->makeTenant('other');
        $activeUnlinked = $this->makeProduct('Active Unlinked', linked: false);
        $activeLinked = $this->makeProduct('Active Linked');
        $this->makeProduct('Not Activated', linked: false);
        $this->activateProduct($acme, $activeUnlinked);
        $this->activateProduct($acme, $activeLinked);
        $elsewhere = $this->makeProduct('Elsewhere Unlinked', linked: false);
        $this->activateProduct($other, $elsewhere);

        [$exit] = $this->operator('catalog:unlinked', ['--tenant' => 'acme'], staff: false);
        $this->assertSame(1, $exit, 'needs --staff');

        [$exit, $output] = $this->operator('catalog:unlinked', ['--tenant' => 'acme']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Active Unlinked', $output);
        $this->assertStringNotContainsString('Active Linked', $output);
        $this->assertStringNotContainsString('Not Activated', $output);
        $this->assertStringNotContainsString('Elsewhere Unlinked', $output);

        $this->fixture()->update('update products set concept_id = ? where id = ?', [$this->makeConcept(), $activeUnlinked['product_id']]);
        [$exit, $output] = $this->operator('catalog:unlinked', ['--tenant' => 'acme']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('No active products are unlinked', $output, 'ready for go-live (Q-216)');

        [$exit] = $this->operator('catalog:unlinked', ['--tenant' => 'nobody']);
        $this->assertSame(1, $exit, 'an unknown store is refused');
    }

    public function test_CAT_3_app_role_cannot_read_or_write_link_queue(): void
    {
        $this->import('Augmentin 625mg');

        foreach ([
            'select * from catalog_link_queue',
            "insert into catalog_link_queue (kind, source, scan_code, requested_at, due_at) values ('provisional', 'sale', 'x', now(), now())",
            'update catalog_link_queue set linked_at = now()',
            'select link_due_at(now())',
        ] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("the app role ran: {$sql}");
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->getCode(), $sql);
            }
        }
    }
}

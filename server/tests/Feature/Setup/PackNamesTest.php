<?php

namespace Tests\Feature\Setup;

use Illuminate\Testing\TestResponse;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 10: pack names (CAT-1; Q-146, Q-147; core-tables.md `packs.pack_name`; sync-api.yaml
 * PackItem `pack_name`).
 *
 * - `packs.pack_name` is nullable text ("Strip", "Box", "Bottle"), filled by `catalog:import`.
 *   CSV format chosen for these tests (the contract only says "from the CSV"): the header may carry
 *   an eighth column `pack_name` after `catalog_trade_price_paisa`; a blank cell is stored as null.
 *   The seven-column header of slice 8 (StoreSetupFixtures) is still accepted, with every
 *   `pack_name` null, so existing catalogue files keep working.
 * - GET /sync/state sends `pack_name` (string or null) on every PackItem, full or incremental.
 */
class PackNamesTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use StoreSetupFixtures;

    private const HEADER = 'gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa';

    /** @return array<string, ?string> packs.pack_name by GTIN */
    private function packNames(): array
    {
        return collect($this->fixture()->select('select gtin, pack_name from packs where gtin is not null order by gtin'))
            ->mapWithKeys(fn ($r) => [$r->gtin => $r->pack_name])
            ->all();
    }

    /** @return array<int, array<string, mixed>> the state's PackItems by pack ID */
    private function packsIn(TestResponse $response): array
    {
        return collect($response->json('changes.packs'))->keyBy('id')->all();
    }

    public function test_CAT_1_catalog_import_fills_pack_name(): void
    {
        $strip = self::gtin13('896000200001');
        $box = self::gtin13('896000200002');
        $bottle = self::gtin13('896000200003');
        $unnamed = self::gtin13('896000200004');
        $file = $this->csvFile(implode("\n", [
            self::HEADER.',pack_name',
            "{$strip},Augmentin 625mg,GSK,012345,6,9000,7650,Strip",
            "{$box},Augmentin 625mg,GSK,012345,24,34000,28900,Box",
            "{$bottle},Brufen syrup,Abbott,,1,15000,,Bottle",
            "{$unnamed},Panadol 500mg,GSK,,10,1000,800,",
        ])."\n");

        [$exit, $output] = $this->catalogImportCommand($file);

        $this->assertSame(0, $exit, "catalog:import failed: {$output}");
        $this->assertSame([
            $strip => 'Strip',
            $box => 'Box',
            $bottle => 'Bottle',
            $unnamed => null,
        ], $this->packNames(), 'a blank pack name is stored as null');

        // The rest of the line is read as before.
        $pack = $this->fixture()->selectOne('select pack_units, reference_mrp_paisa, catalog_trade_price_paisa from packs where gtin = ?', [$box]);
        $this->assertSame([24, 34000, 28900], [$pack->pack_units, $pack->reference_mrp_paisa, $pack->catalog_trade_price_paisa]);

        // A file in the slice 8 format still imports, with no pack names.
        $old = self::gtin13('896000200005');
        $file = $this->csvFile(implode("\n", [self::HEADER, "{$old},Disprin 300mg,Reckitt,,10,500,"])."\n");
        [$exit, $output] = $this->catalogImportCommand($file);
        $this->assertSame(0, $exit, "catalog:import failed: {$output}");
        $this->assertArrayHasKey($old, $this->packNames());
        $this->assertNull($this->packNames()[$old]);

        // Importing the named file again changes nothing (GTINs already in the catalog are skipped).
        $this->assertSame(0, $this->catalogImportCommand($this->csvFile(implode("\n", [
            self::HEADER.',pack_name',
            "{$unnamed},Panadol 500mg,GSK,,10,1000,800,Strip",
        ])."\n"))[0]);
        $this->assertNull($this->packNames()[$unnamed]);
    }

    public function test_CAT_1_sync_state_sends_pack_name(): void
    {
        $acme = $this->makeTenant('acme');
        $augmentin = $this->makeProduct('Augmentin 625mg', 6, 9000);
        $box = $this->addPack($augmentin['product_id'], 24, 34000, self::gtin13('896000300001'));
        $this->fixture()->update("update packs set pack_name = 'Strip' where id = ?", [$augmentin['pack_id']]);
        $this->fixture()->update("update packs set pack_name = 'Box' where id = ?", [$box]);
        $panadol = $this->makeProduct('Panadol 500mg');
        $device = $this->makeDevice($acme, 'W1');

        $full = $this->state($device)->assertOk();
        $this->assertTrue($full->json('full'));
        $packs = $this->packsIn($full);
        foreach ([$augmentin['pack_id'], $box, $panadol['pack_id']] as $packId) {
            $this->assertArrayHasKey($packId, $packs, "pack {$packId} sent");
            $this->assertArrayHasKey('pack_name', $packs[$packId], 'PackItem carries pack_name');
        }
        $this->assertSame('Strip', $packs[$augmentin['pack_id']]['pack_name']);
        $this->assertSame('Box', $packs[$box]['pack_name']);
        $this->assertNull($packs[$panadol['pack_id']]['pack_name'], 'no pack name: null');

        // Incremental pulls carry it too.
        $this->fixture()->update("update packs set pack_name = 'Strip' where id = ?", [$panadol['pack_id']]);
        $incremental = $this->state($device, $full->json('cursor'))->assertOk();
        $this->assertFalse($incremental->json('full'));
        $this->assertSame('Strip', $this->packsIn($incremental)[$panadol['pack_id']]['pack_name'] ?? null);
    }
}

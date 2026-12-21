<?php

namespace App\Modules\Catalog;

use App\Modules\Stock\ReceivingAccess;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A new product at purchase entry (CAT-3; Q-212; core-tables.md section 19h `add_store_product`).
 * An owner or manager adds a product that is not in the catalog. It joins the global catalog at
 * once, unlinked, so it can be received on the invoice and sold (flagged UNLINKED_PRODUCT), and
 * it joins the linking queue with a same-day target.
 */
final class StoreProducts
{
    public function __construct(private readonly ReceivingAccess $access) {}

    /**
     * @param  array{brand_name: string, manufacturer: string, pack_units: int|string, pack_name?: ?string, gtin?: ?string, reference_mrp_paisa: int|string}  $data
     * @return array{product_id: int, pack_id: int}
     *
     * @throws AuthorizationException not allowed to receive stock
     * @throws GtinInCatalog the GTIN already belongs to a catalog pack
     * @throws InvalidArgumentException a missing or out-of-range field
     */
    public function add(array $data, User $by): array
    {
        $scope = $this->access->authorize($by, 'add a new product');

        $brand = trim((string) ($data['brand_name'] ?? ''));
        $manufacturer = trim((string) ($data['manufacturer'] ?? ''));
        $packUnits = (int) ($data['pack_units'] ?? 0);
        $mrp = (int) ($data['reference_mrp_paisa'] ?? -1);
        $packName = trim((string) ($data['pack_name'] ?? ''));
        $gtin = trim((string) ($data['gtin'] ?? ''));

        if ($brand === '' || $manufacturer === '' || $packUnits < 1 || $packUnits > 1_000_000 || $mrp < 0 || $mrp > 1_000_000_000_000) {
            throw new InvalidArgumentException('Brand, manufacturer, units per pack (1 or more) and MRP (0 or more) are needed.');
        }

        if ($gtin !== '') {
            $existing = DB::selectOne(
                'select p.brand_name from packs k join products p on p.id = k.product_id where k.gtin = ? order by k.id limit 1',
                [$gtin],
            );
            if ($existing !== null) {
                throw new GtinInCatalog($existing->brand_name);
            }
        }

        $row = DB::selectOne(
            'select product_id, pack_id from add_store_product(?, ?, ?, ?, ?, ?, ?, ?)',
            [$scope->branch_id, (int) $by->id, $brand, $manufacturer, $packUnits, $packName === '' ? null : $packName, $gtin === '' ? null : $gtin, $mrp],
        );

        return ['product_id' => (int) $row->product_id, 'pack_id' => (int) $row->pack_id];
    }
}

<?php

namespace App\Modules\Stock;

use App\Modules\Stock\Data\CatalogImportResult;
use App\Modules\Tenancy\StoreProvisioning;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * The operator's CSV import into the global catalog (STK-7, CAT-1, CAT-3; core-tables.md section 3
 * products and packs; Q-113, Q-118, Q-120). Runs as the owner role: products and packs are
 * read-only to the application role.
 *
 * Each line is one pack (conversion_version 1) by GTIN. Lines with the same brand name,
 * manufacturer and registration number (an empty registration matches only an empty one) are packs
 * of one product: the product already in the catalog with those details, whose details are left as
 * they are (Q-120), or else one new product. New products are added unlinked (concept_id null:
 * sold flagged UNLINKED_PRODUCT until linked) and not suspense, and join the linking queue (CAT-3, Q-213). A line whose GTIN already belongs to a pack is
 * skipped and changes nothing, so a file imports idempotently. A bad line (including a GTIN
 * repeated from an earlier good line of the same file) is reported and not imported; the other
 * lines are.
 */
final class CatalogImport
{
    public const HEADER = 'gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa';

    /** The header with the pack's catalogue name ("Strip", "Box", "Bottle"; Q-147) as an eighth column. */
    public const HEADER_WITH_PACK_NAME = self::HEADER.',pack_name';

    private const INT_MAX = 2147483647;

    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * The first line is HEADER, or HEADER_WITH_PACK_NAME when the file names its packs (CAT-1,
     * Q-147); a blank pack name, or a file without the column, stores null.
     *
     * @throws InvalidArgumentException a first line that is not exactly one of the headers; nothing is written
     */
    public function import(string $csv): CatalogImportResult
    {
        $lines = CsvLines::split($csv);
        $withPackName = ($lines[1] ?? null) === self::HEADER_WITH_PACK_NAME;

        if (($lines[1] ?? null) !== self::HEADER && ! $withPackName) {
            throw new InvalidArgumentException('The first line must be exactly: '.self::HEADER.' (optionally followed by ,pack_name)');
        }

        $rejected = [];
        $rows = [];
        $inFile = [];

        foreach ($lines as $number => $line) {
            if ($number === 1 || trim($line) === '') {
                continue;
            }

            $row = $this->parse($line, $withPackName);

            if (is_string($row)) {
                $rejected[$number] = $row;
            } elseif (isset($inFile[$row['gtin']])) {
                $rejected[$number] = "GTIN repeated in this file (line {$inFile[$row['gtin']]})";
            } else {
                $inFile[$row['gtin']] = $number;
                $rows[$number] = $row;
            }
        }

        $db = $this->db->connection(StoreProvisioning::CONNECTION);

        [$products, $packs, $skipped] = $db->transaction(function () use ($db, $rows): array {
            // One import at a time decides which GTINs and products are new.
            $db->statement('lock table products, packs in share row exclusive mode');

            $groups = [];
            $skipped = 0;

            foreach ($rows as $row) {
                if ($db->selectOne('select 1 from packs where gtin = ? limit 1', [$row['gtin']]) !== null) {
                    $skipped++;

                    continue;
                }

                $key = json_encode([$row['brand_name'], $row['manufacturer'], $row['registration_number']]);
                $groups[$key][] = $row;
            }

            $packs = 0;
            $products = 0;

            foreach ($groups as $group) {
                $first = $group[0];
                // A product already in the catalog with the same details gets the new packs; its
                // details are not changed (Q-120). Otherwise a new, unlinked product.
                $existing = $db->selectOne(
                    'select id from products
                     where not is_suspense and brand_name = ? and manufacturer = ? and registration_number is not distinct from ?
                     order by id limit 1',
                    [$first['brand_name'], $first['manufacturer'], $first['registration_number']],
                );
                $productId = $existing !== null ? (int) $existing->id : (int) $db->selectOne(
                    'insert into products (brand_name, manufacturer, registration_number, concept_id, is_suspense) values (?, ?, ?, null, false) returning id',
                    [$first['brand_name'], $first['manufacturer'], $first['registration_number']],
                )->id;
                $products += $existing === null ? 1 : 0;

                // A new product joins the linking queue (CAT-3, Q-213).
                if ($existing === null) {
                    $db->insert(
                        "insert into catalog_link_queue (kind, source, product_id, requested_at, due_at) values ('product', 'import', ?, now(), link_due_at(now()))",
                        [$productId],
                    );
                }

                foreach ($group as $row) {
                    $db->insert(
                        'insert into packs (product_id, gtin, pack_units, conversion_version, reference_mrp_paisa, catalog_trade_price_paisa, pack_name) values (?, ?, ?, 1, ?, ?, ?)',
                        [$productId, $row['gtin'], $row['pack_units'], $row['reference_mrp_paisa'], $row['catalog_trade_price_paisa'], $row['pack_name']],
                    );
                    $packs++;
                }
            }

            return [$products, $packs, $skipped];
        });

        ksort($rejected);

        return new CatalogImportResult(products: $products, packs: $packs, skipped: $skipped, rejected: $rejected);
    }

    /**
     * The row, or why the line is bad.
     *
     * @return array{gtin: string, brand_name: string, manufacturer: string, registration_number: ?string, pack_units: int, reference_mrp_paisa: int, catalog_trade_price_paisa: ?int, pack_name: ?string}|string
     */
    private function parse(string $line, bool $withPackName): array|string
    {
        $fields = array_map('trim', str_getcsv($line, ',', '"', ''));
        $expected = $withPackName ? 8 : 7;

        if (count($fields) !== $expected) {
            return "expected {$expected} fields, found ".count($fields);
        }

        [$gtin, $brand, $manufacturer, $registration, $units, $mrp, $tradePrice] = $fields;
        $packName = $withPackName ? $fields[7] : '';

        return match (true) {
            preg_match('/\A[0-9]+\z/', $gtin) !== 1 => 'gtin must be digits',
            $brand === '' => 'brand_name is empty',
            $manufacturer === '' => 'manufacturer is empty',
            ! self::isCount($units) || (int) $units < 1 || (int) $units > self::INT_MAX => 'pack_units must be a positive whole number',
            ! self::isCount($mrp) => 'reference_mrp_paisa must be a whole number of paisa, 0 or more',
            $tradePrice !== '' && ! self::isCount($tradePrice) => 'catalog_trade_price_paisa must be empty or a whole number of paisa, 0 or more',
            default => [
                'gtin' => $gtin,
                'brand_name' => $brand,
                'manufacturer' => $manufacturer,
                'registration_number' => $registration === '' ? null : $registration,
                'pack_units' => (int) $units,
                'reference_mrp_paisa' => (int) $mrp,
                'catalog_trade_price_paisa' => $tradePrice === '' ? null : (int) $tradePrice,
                'pack_name' => $packName === '' ? null : $packName,
            ],
        };
    }

    /** A non-negative whole number that fits a bigint. */
    private static function isCount(string $value): bool
    {
        return preg_match('/\A[0-9]{1,18}\z/', $value) === 1;
    }
}

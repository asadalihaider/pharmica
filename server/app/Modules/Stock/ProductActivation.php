<?php

namespace App\Modules\Stock;

use App\Modules\Stock\Data\ActivationCsvResult;
use App\Modules\Stock\Exceptions\ActivationRefused;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Activating catalog products in the acting user's branch with a trade price for a chosen pack
 * (STK-7; core-tables.md tenant_products; Q-093, Q-113, Q-114), one by one or from the store's CSV
 * of GTIN and trade price. Owner or manager, inside the back-office request's tenant transaction;
 * tenant, legal entity and branch come from the user (TEN-3). No deactivation in R1 (Q-114).
 *
 * A product that already has a row in the branch (created by an invoice and not activated, or
 * already active) is activated and gets the trade price for the chosen pack (Q-093, Q-121); an
 * already active product keeps its first activated_at.
 */
final class ProductActivation
{
    public const CSV_HEADER = 'gtin,trade_price_paisa';

    public function __construct(private readonly ReceivingAccess $access) {}

    /**
     * @throws AuthorizationException not an owner or manager
     * @throws ActivationRefused unknown_product, pack_not_of_product, trade_price_required
     */
    public function activate(int $productId, int $packId, ?int $tradePricePaisa, User $by): void
    {
        $scope = $this->access->authorize($by, 'activate products');

        $this->activateIn($scope, $productId, $packId, $tradePricePaisa);
    }

    /**
     * Activates, per line, the product of the pack with that GTIN at that price for that pack's
     * units. Rejected lines write nothing; the others are activated.
     *
     * @throws AuthorizationException not an owner or manager
     * @throws InvalidArgumentException a first line that is not exactly the header; nothing is written
     */
    public function activateCsv(string $csv, User $by): ActivationCsvResult
    {
        $scope = $this->access->authorize($by, 'activate products');
        $lines = CsvLines::split($csv);

        if (($lines[1] ?? null) !== self::CSV_HEADER) {
            throw new InvalidArgumentException('The first line must be exactly: '.self::CSV_HEADER);
        }

        $activated = 0;
        $rejected = [];

        foreach ($lines as $number => $line) {
            if ($number === 1 || trim($line) === '') {
                continue;
            }

            $fields = array_map('trim', str_getcsv($line, ',', '"', ''));
            $gtin = $fields[0] ?? '';
            $price = $fields[1] ?? '';

            $pack = count($fields) === 2 && $gtin !== ''
                ? DB::selectOne(
                    'select k.id, k.product_id from packs k join products p on p.id = k.product_id
                     where k.gtin = ? and not p.is_suspense order by k.id limit 1',
                    [$gtin],
                )
                : null;

            try {
                if ($pack === null) {
                    throw new ActivationRefused('unknown_gtin');
                }

                $this->activateIn($scope, (int) $pack->product_id, (int) $pack->id, self::price($price));
                $activated++;
            } catch (ActivationRefused $e) {
                $rejected[$number] = $e->reason;
            }
        }

        return new ActivationCsvResult(activated: $activated, rejected: $rejected);
    }

    /** @param object{tenant_id: int, legal_entity_id: int, branch_id: int} $scope */
    private function activateIn(object $scope, int $productId, int $packId, ?int $tradePricePaisa): void
    {
        if (DB::selectOne('select 1 from products where id = ? and not is_suspense', [$productId]) === null) {
            throw new ActivationRefused('unknown_product');
        }

        $pack = DB::selectOne('select pack_units from packs where id = ? and product_id = ?', [$packId, $productId]);
        if ($pack === null) {
            throw new ActivationRefused('pack_not_of_product');
        }

        if ($tradePricePaisa === null || $tradePricePaisa < 0) {
            throw new ActivationRefused('trade_price_required');
        }

        // A row may exist already: created by an invoice and not activated (Q-093, Q-121), or active.
        $updated = DB::update(
            'update tenant_products set activated_at = coalesce(activated_at, now()), trade_price_paisa = ?, trade_price_units = ?
             where branch_id = ? and product_id = ?',
            [$tradePricePaisa, (int) $pack->pack_units, $scope->branch_id, $productId],
        );

        if ($updated > 0) {
            return;
        }

        try {
            // A savepoint: if another request activated the product meanwhile, its row is updated instead.
            DB::transaction(fn () => DB::insert(
                'insert into tenant_products (tenant_id, legal_entity_id, branch_id, product_id, activated_at, trade_price_paisa, trade_price_units)
                 values (?, ?, ?, ?, now(), ?, ?)',
                [$scope->tenant_id, $scope->legal_entity_id, $scope->branch_id, $productId, $tradePricePaisa, (int) $pack->pack_units],
            ));
        } catch (UniqueConstraintViolationException) {
            DB::update(
                'update tenant_products set activated_at = coalesce(activated_at, now()), trade_price_paisa = ?, trade_price_units = ?
                 where branch_id = ? and product_id = ?',
                [$tradePricePaisa, (int) $pack->pack_units, $scope->branch_id, $productId],
            );
        }
    }

    /** A whole number of paisa, or null when empty or not a number (refused as trade_price_required). */
    private static function price(string $value): ?int
    {
        return preg_match('/\A-?[0-9]{1,18}\z/', $value) === 1 ? (int) $value : null;
    }
}

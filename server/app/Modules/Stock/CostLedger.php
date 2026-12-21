<?php

namespace App\Modules\Stock;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use OverflowException;

/**
 * Weighted average cost (STK-3) and uncounted costing (STK-7), by the method in
 * docs/worked-examples/costing.md (provisional, ENG-2; Q-092, Q-097):
 *
 * - receipts into positive stock add their cost to V; into zero or negative stock the receipt
 *   cost becomes the average and the difference on the units already sold is COST_VARIANCE;
 * - COGS of a sale is round(V x q / Q) while Q > 0, else at the rate;
 * - an uncounted product keeps no V: it costs at its last receipt's rate (or the activation trade
 *   price), and its receipts post no variance;
 * - every division rounds once, to the nearest paisa, halves away from zero; V is the authority.
 *
 * Runs inside the caller's posting transaction. The quantity itself is written by StockLedger.
 */
final class CostLedger
{
    /**
     * Locks and loads the cost state of each product, in sorted product order (STK-9): the
     * saleable stock_balances row, then the product_costs row. Without a product_costs row a
     * product is uncounted, at the trade price of its tenant_products row (Q-097).
     *
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id
     * @param  list<int>  $productIds
     * @return array<int, CostState> by product_id
     */
    public function lock(Connection $db, object $tenancy, array $productIds): array
    {
        LockTimeout::set($db); // every stock document locks here first (STK-9, Q-196)
        $ids = array_values(array_unique($productIds));
        sort($ids);

        $states = [];
        foreach ($ids as $productId) {
            // The balance row is the lock for the product's cost state too, so it must exist
            // before the first posting of a product reads the state.
            $db->insert(
                "insert into stock_balances (tenant_id, legal_entity_id, branch_id, product_id, stock_state, quantity_base_units)
                 values (?, ?, ?, ?, 'saleable', 0)
                 on conflict (tenant_id, branch_id, product_id, stock_state) do nothing",
                [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $productId],
            );
            $balance = $db->selectOne(
                "select quantity_base_units from stock_balances
                 where tenant_id = ? and branch_id = ? and product_id = ? and stock_state = 'saleable' for update",
                [$tenancy->tenant_id, $tenancy->branch_id, $productId],
            );
            $cost = $db->selectOne(
                'select counted, value_paisa, rate_amount_paisa, rate_units from product_costs
                 where tenant_id = ? and branch_id = ? and product_id = ? for update',
                [$tenancy->tenant_id, $tenancy->branch_id, $productId],
            );

            $state = new CostState(
                productId: $productId,
                counted: (bool) ($cost->counted ?? false),
                quantity: (int) ($balance->quantity_base_units ?? 0),
                value: (int) ($cost->value_paisa ?? 0),
                rateAmount: isset($cost->rate_amount_paisa) ? (int) $cost->rate_amount_paisa : null,
                rateUnits: isset($cost->rate_units) ? (int) $cost->rate_units : null,
            );

            if (! $state->hasRate()) {
                $trade = $db->selectOne(
                    'select trade_price_paisa, trade_price_units from tenant_products
                     where tenant_id = ? and branch_id = ? and product_id = ? and trade_price_paisa is not null',
                    [$tenancy->tenant_id, $tenancy->branch_id, $productId],
                );
                if ($trade !== null) {
                    $state->rateAmount = (int) $trade->trade_price_paisa;
                    $state->rateUnits = (int) $trade->trade_price_units;
                }
            }

            $states[$productId] = $state;
        }

        return $states;
    }

    /**
     * A sale of $units base units (method rule 5, STK-7). Returns COGS, or null when the product
     * has no cost at all (no product_costs rate and no trade price: the suspense product, or a
     * product never activated in the branch).
     */
    public function issue(CostState $state, int $units): ?int
    {
        if ($state->counted && $state->quantity > 0) {
            $cogs = self::round($state->value, $units, $state->quantity);
        } elseif ($state->hasRate()) {
            $cogs = self::round($state->rateAmount, $units, $state->rateUnits);
        } else {
            $cogs = null;
        }

        $state->quantity -= $units;

        if ($state->counted) {
            $state->value -= $cogs ?? 0;
            $state->changed = true;
        }

        return $cogs;
    }

    /**
     * A receipt of $units base units costing $cost paisa (method rules 3, 4 and 7). Returns the
     * COST_VARIANCE: positive is extra cost on units already sold at the old average.
     */
    public function receive(CostState $state, int $units, int $cost): int
    {
        $state->changed = true;

        if (! $state->counted) {
            $state->quantity += $units;
            $state->rateAmount = $cost;
            $state->rateUnits = $units;

            return 0;
        }

        if ($state->quantity > 0) {
            $state->quantity += $units;
            $state->value += $cost;

            return 0;
        }

        $quantity = $state->quantity + $units;
        $value = self::round($cost, $quantity, $units);
        $variance = $state->value + $cost - $value;

        $state->quantity = $quantity;
        $state->value = $value;
        if ($quantity <= 0) {
            $state->rateAmount = $cost;
            $state->rateUnits = $units;
        }

        return $variance;
    }

    /**
     * An invoice line of $lineUnits costing $lineCost that settles a quick-receive line of
     * $quickUnits received at $quickCost (STK-6, examples E8 to E10 and E13). The settled units'
     * invoice cost is round($lineCost x $quickUnits / $lineUnits); its difference D from the
     * quick-receive cost is split for a counted product: the part on the lesser of the
     * quick-received and on-hand quantity adjusts V (QUICK_RECEIVE_TRUE_UP), the rest is
     * COST_VARIANCE. An uncounted product's on-hand is unknown, so all of D is COST_VARIANCE and its
     * rate becomes the whole line's (cost, units) (method rule 10, Q-102). Units beyond the
     * quick-received ones are then received as a normal receipt, at the rest of the line's cost.
     *
     * @return array{0: int, 1: int, 2: int} [QUICK_RECEIVE_TRUE_UP, COST_VARIANCE of the settled
     *                                       units, COST_VARIANCE of the extra receipt]
     */
    public function settle(CostState $state, int $lineUnits, int $lineCost, int $quickUnits, int $quickCost): array
    {
        $settledCost = self::settledCost($lineCost, $quickUnits, $lineUnits);
        $difference = $settledCost - $quickCost;
        $state->changed = true;

        if ($state->counted) {
            $held = min($quickUnits, max($state->quantity, 0));
            $trueUp = self::round($difference, $held, $quickUnits);
            $state->value += $trueUp;
        } else {
            $trueUp = 0;
        }

        $extraUnits = $lineUnits - $quickUnits;
        $receiptVariance = $extraUnits > 0 ? $this->receive($state, $extraUnits, $lineCost - $settledCost) : 0;

        if (! $state->counted) {
            $state->rateAmount = $lineCost;
            $state->rateUnits = $lineUnits;
        }

        return [$trueUp, $difference - $trueUp, $receiptVariance];
    }

    /**
     * The first count of an uncounted product (method rule 11, E11, E14; STK-7): $counted units on
     * the shelf are valued at the rate, V = round(rate x counted / rate units), and the product
     * becomes counted with Q = $counted. Returns the OPENING_BALANCE: V less the value already
     * recorded since go-live ($recorded, receipt costs less COGS). The opening units, counted less
     * the ledger quantity, are moved by the caller.
     *
     * @throws InvalidArgumentException when the product has no rate (not activated, never received)
     */
    public function firstCount(CostState $state, int $counted, int $recorded): int
    {
        if (! $state->hasRate()) {
            throw new InvalidArgumentException("Product {$state->productId} has no cost: activate it with a trade price first.");
        }

        $value = self::round($state->rateAmount, $counted, $state->rateUnits);

        $state->counted = true;
        $state->quantity = $counted;
        $state->value = $value;
        $state->changed = true;

        return $value - $recorded;
    }

    /**
     * A count of a counted product (method rule 11, E12, E15, E16; STK-10): the difference
     * d = counted - Q is valued like a sale or receipt at the current average, round(V x d / Q)
     * while Q > 0, else at the rate, and added to V. Returns the COUNT_VARIANCE, the opposite of
     * that value (positive is a loss).
     *
     * @throws InvalidArgumentException when Q <= 0, units differ and the product has no rate
     */
    public function recount(CostState $state, int $counted): int
    {
        $difference = $counted - $state->quantity;

        if ($difference === 0) {
            return 0;
        }

        if ($state->quantity > 0) {
            $value = self::round($state->value, $difference, $state->quantity);
        } elseif ($state->hasRate()) {
            $value = self::round($state->rateAmount, $difference, $state->rateUnits);
        } else {
            throw new InvalidArgumentException("Product {$state->productId} has no cost rate to value the count difference.");
        }

        $state->quantity = $counted;
        $state->value += $value;
        $state->changed = true;

        return -$value;
    }

    /**
     * A late bill's units moved back against a count (Q-098, E12, E17): $units return to the
     * balance with the $cost the sale took out of V, so the balance is the count again.
     */
    public function restore(CostState $state, int $units, int $cost): void
    {
        $state->quantity += $units;

        if ($state->counted) {
            $state->value += $cost;
            $state->changed = true;
        }
    }

    /**
     * Writes a changed cost state. A counted product with Q > 0 after posting has the rate (V, Q).
     * A first count sets counted (STK-7); nothing unsets it.
     *
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id
     */
    public function save(Connection $db, object $tenancy, CostState $state): void
    {
        if (! $state->changed) {
            return;
        }

        if ($state->counted && $state->quantity > 0) {
            $state->rateAmount = $state->value;
            $state->rateUnits = $state->quantity;
        }

        $db->insert(
            'insert into product_costs (tenant_id, legal_entity_id, branch_id, product_id, counted, value_paisa, rate_amount_paisa, rate_units, change_xid)
             values (?, ?, ?, ?, ?, ?, ?, ?, pg_current_xact_id())
             on conflict (tenant_id, branch_id, product_id) do update
             set counted = excluded.counted, value_paisa = excluded.value_paisa, rate_amount_paisa = excluded.rate_amount_paisa, rate_units = excluded.rate_units',
            [
                $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $state->productId,
                $state->counted, $state->counted ? $state->value : 0, $state->rateAmount, $state->rateUnits,
            ],
        );
    }

    /**
     * Stores an immutable posting fact (STK-3). A fact of 0 is not written (method rule 8).
     *
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id
     */
    public function fact(Connection $db, object $tenancy, int $documentId, ?string $lineId, ?int $productId, string $category, int $amount): void
    {
        if ($amount === 0) {
            return;
        }

        $db->insert(
            'insert into posting_facts (tenant_id, legal_entity_id, branch_id, document_id, line_id, product_id, category, amount_paisa)
             values (?, ?, ?, ?, ?, ?, ?, ?)',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $documentId, $lineId, $productId, $category, $amount],
        );
    }

    /**
     * Receipt cost of an invoice line (method rule 1, D10, Q-094): billed packs x rate - discount,
     * plus the tax unless the tenant is registered (then the tax is INPUT_TAX, outside cost).
     */
    public static function receiptCost(int $billedPacks, int $ratePaisa, int $discountPaisa, int $taxPaisa, bool $registered): int
    {
        return self::multiply($billedPacks, $ratePaisa) - $discountPaisa + ($registered ? 0 : $taxPaisa);
    }

    /** The invoice cost of the quick-received units an invoice line settles, pro rata to units (STK-6, Q-102). */
    public static function settledCost(int $lineCost, int $quickUnits, int $lineUnits): int
    {
        return self::round($lineCost, $quickUnits, $lineUnits);
    }

    /** $a x $b for money and quantities; never lets an overflow turn into a float. */
    public static function multiply(int $a, int $b): int
    {
        $product = $a * $b;

        if (! is_int($product)) {
            throw new OverflowException('Cost amount or quantity exceeds 64 bits.');
        }

        return $product;
    }

    /** round($amount x $multiplier / $divisor) to the nearest paisa, halves away from zero; $divisor > 0. */
    public static function round(int $amount, int $multiplier, int $divisor): int
    {
        $product = self::multiply($amount, $multiplier);
        $magnitude = abs($product);
        $quotient = intdiv($magnitude, $divisor);
        if (($magnitude % $divisor) * 2 >= $divisor) {
            $quotient++;
        }

        return $product < 0 ? -$quotient : $quotient;
    }
}

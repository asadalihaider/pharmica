<?php

namespace Tests\Support;

use App\Modules\Tenancy\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Slice 22c helpers (SAF-4; Q-242 to Q-248; core-tables.md section 19k).
 *
 * Surface the tests rely on: `App\Modules\Register\RegisterBook`, the page
 * `App\Filament\Pages\RegisterPage` (/admin/controlled-register) and its print page
 * (/admin/controlled-register/print?from=&to=&product=).
 * Use with CostingFixtures, CountFixtures, PrescriptionFixtures and SalesFixtures.
 */
trait RegisterFixtures
{
    /** A controlled product counted at $units; its count writes entries 1 (opening) and 2 (count) of a new branch. */
    protected function controlledStock(array $tenant, int $userId, string $name, int $units): array
    {
        $product = $this->classified($tenant, $name, 'full_record');
        $this->postCount($tenant, $userId, 'opening_stock', [[$product, $units]]);
        $this->countedLongAgo();

        return $product;
    }

    /** The counts so far happened before the fixtures' sales, so none of those is a late bill (STK-10). */
    protected function countedLongAgo(): void
    {
        $this->fixture()->update("update stock_counts set counted_at = '2026-12-01T09:00:00+05:00'");
    }

    /** @return list<object> the tenant's register entries by number */
    protected function registerEntries(array $tenant, ?array $product = null): array
    {
        return $this->fixture()->select(
            'select * from register_entries where tenant_id = ? and (?::bigint is null or product_id = ?::bigint) order by branch_id, number',
            [$tenant['tenant_id'], $product['product_id'] ?? null, $product['product_id'] ?? null],
        );
    }

    /** @return list<array{0: int, 1: string, 2: int, 3: int}> [number, kind, quantity, balance] by number */
    protected function pageOf(array $tenant, ?array $product = null): array
    {
        return array_map(
            fn ($e) => [(int) $e->number, $e->kind, (int) $e->quantity_base_units, (int) $e->balance_base_units],
            $this->registerEntries($tenant, $product),
        );
    }

    /** A controlled sale line of $units, fully captured. */
    protected function controlledLine(array $product, int $units, int $dispensedBy, array $overrides = []): array
    {
        return $this->saleLine($product['product_id'], $product['pack_id'], $units, [...$this->fullRecord($dispensedBy), ...$overrides]);
    }

    /** Sends a version 2 sale of the lines and returns it. */
    protected function sellLines(array $device, int $sequence, array $lines, array $envelope = []): array
    {
        $sale = $this->sale($device, $sequence, $lines, ['schema_version' => 2, ...$envelope]);
        $this->sendSale($device, $sale)->assertOk();
        $this->assertContains($this->postingOf($sale['doc_id'])->status, ['posted', 'posted_flagged']);

        return $sale;
    }

    /** What the store holds: shelf plus quarantine. */
    protected function held(array $tenant, array $product): int
    {
        return ($this->balance($tenant, $product['product_id']) ?? 0) + ($this->balance($tenant, $product['product_id'], 'quarantine') ?? 0);
    }

    /** Asserts that the application role, as the user, may not run the statement. */
    protected function refusedAs(array $tenant, int $userId, string $sql): void
    {
        try {
            $this->asUser($tenant, $userId, fn (User $user) => DB::statement($sql));
            $this->fail("Allowed: {$sql}");
        } catch (QueryException $e) {
            $this->assertContains($e->errorInfo[0], ['42501', 'P0001'], $e->getMessage());
        }
    }
}

<?php

namespace Tests\Feature\Stock;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/** The stock ledger: movements are the source of truth, balances a projection (STK-1). */
class StockLedgerTest extends TestCase
{
    use SalesFixtures;

    private array $acme;

    private array $device;

    private array $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->product = $this->makeProduct();
    }

    public function test_STK_1_sale_writes_negative_movement_in_base_units_and_updates_balance(): void
    {
        $line = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 15, ['pack_units' => 10]);
        $sale = $this->sale($this->device, 1, [$line]);

        $this->sendSale($this->device, $sale)->assertOk();

        $movement = $this->fixture()->selectOne('select * from stock_movements');
        $document = $this->documentOf($sale['doc_id']);
        $this->assertSame(-15, $movement->quantity_base_units);
        $this->assertSame('saleable', $movement->stock_state);
        $this->assertNull($movement->batch_id);
        $this->assertSame([$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']], [$movement->tenant_id, $movement->legal_entity_id, $movement->branch_id]);
        $this->assertSame([$document->occurred_at, '2026-12-10', $document->posted_at], [$movement->occurred_at, $movement->business_date, $movement->posted_at]);
        $this->assertSame(-15, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_STK_1_balances_equal_sum_of_movements_after_many_sales(): void
    {
        $other = $this->makeProduct('Brufen 400mg');
        $expected = [$this->product['product_id'] => 0, $other['product_id'] => 0];
        $items = [];

        foreach (range(1, 12) as $sequence) {
            $lines = [];
            foreach ([$this->product, $other, $this->product] as $i => $p) {
                $quantity = ($sequence * 7 + $i * 3) % 11 + 1;
                $expected[$p['product_id']] -= $quantity;
                $lines[] = $this->saleLine($p['product_id'], $p['pack_id'], $quantity);
            }
            $items[] = $this->item($this->device, $this->sale($this->device, $sequence, $lines));
        }

        $this->send($this->device, $items)->assertOk();

        foreach ($expected as $productId => $quantity) {
            $this->assertSame($quantity, $this->balance($this->acme, $productId));
            $this->assertSame($quantity, (int) $this->fixture()->table('stock_movements')->where('product_id', $productId)->sum('quantity_base_units'));
        }
        $this->assertSame(36, $this->fixture()->table('stock_movements')->count());
    }

    public function test_STK_1_recompute_reports_nothing_when_consistent(): void
    {
        $bravo = $this->makeTenant('bravo');
        $bravoDevice = $this->makeDevice($bravo);
        $this->sendSale($this->device, $this->sale($this->device, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 4)]))->assertOk();
        $this->sendSale($bravoDevice, $this->sale($bravoDevice, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 6)]))->assertOk();

        Log::spy();
        $this->artisan('stock:recompute')->assertSuccessful();

        Log::shouldNotHaveReceived('error');
        $this->assertSame(-4, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_STK_1_recompute_catches_injected_drift(): void
    {
        $bravo = $this->makeTenant('bravo');
        $bravoDevice = $this->makeDevice($bravo);
        $this->sendSale($this->device, $this->sale($this->device, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 4)]))->assertOk();
        $this->sendSale($bravoDevice, $this->sale($bravoDevice, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 6)]))->assertOk();

        // Drift in bravo only: a balance changed without a movement, and a balance row missing.
        $orphan = $this->makeProduct('Orphan');
        $this->fixture()->update('update stock_balances set quantity_base_units = quantity_base_units + 5 where tenant_id = ?', [$bravo['tenant_id']]);
        $this->fixture()->insert(
            "insert into stock_balances (tenant_id, legal_entity_id, branch_id, product_id, stock_state, quantity_base_units)
             values (?, ?, ?, ?, 'quarantine', 3)",
            [$bravo['tenant_id'], $bravo['legal_entity_id'], $bravo['branch_id'], $orphan['product_id']],
        );

        Log::spy();
        $this->artisan('stock:recompute')->assertFailed();

        $differences = [];
        Log::shouldHaveReceived('error')->twice()->withArgs(function (string $message, array $context) use (&$differences) {
            $differences[] = $context;

            return str_contains($message, 'Stock balance differs from movements');
        });
        usort($differences, fn ($a, $b) => $a['stock_state'] <=> $b['stock_state']);
        $this->assertSame([
            ['tenant_id' => $bravo['tenant_id'], 'branch_id' => $bravo['branch_id'], 'product_id' => $orphan['product_id'], 'stock_state' => 'quarantine', 'balance' => 3, 'sum_of_movements' => 0],
            ['tenant_id' => $bravo['tenant_id'], 'branch_id' => $bravo['branch_id'], 'product_id' => $this->product['product_id'], 'stock_state' => 'saleable', 'balance' => -1, 'sum_of_movements' => -6],
        ], $differences);

        // Report only: the balance is not corrected (Q-037).
        $this->assertSame(-1, $this->balance($bravo, $this->product['product_id']));
    }

    public function test_STK_1_movements_are_insert_only_for_app_role(): void
    {
        foreach (['stock_movements', 'documents', 'document_flags'] as $table) {
            $grants = DB::selectOne(
                "select has_table_privilege(?, 'INSERT') as i, has_table_privilege(?, 'UPDATE') as u,
                        has_table_privilege(?, 'DELETE') as d, has_table_privilege(?, 'TRUNCATE') as t",
                [$table, $table, $table, $table],
            );
            $this->assertTrue($grants->i, "{$table} insert");
            $this->assertFalse($grants->u, "{$table} update");
            $this->assertFalse($grants->d, "{$table} delete");
            $this->assertFalse($grants->t, "{$table} truncate");
        }

        $balances = DB::selectOne("select has_table_privilege('stock_balances', 'UPDATE') as u, has_table_privilege('stock_balances', 'DELETE') as d");
        $this->assertTrue($balances->u);
        $this->assertFalse($balances->d);
    }

    public function test_STK_1_pack_conversion_cannot_be_changed(): void
    {
        // The application role cannot write the global catalog at all.
        $this->assertFalse(DB::selectOne("select has_table_privilege('packs', 'UPDATE') as u")->u);

        // Not even the owner can change a conversion: a new conversion is a new pack row.
        $owner = DB::connection('pgsql_owner');
        foreach (['pack_units = 20', 'conversion_version = 2', 'product_id = product_id + 0, pack_units = pack_units + 1'] as $change) {
            try {
                $owner->update("update packs set {$change} where id = ?", [$this->product['pack_id']]);
                $this->fail("packs: {$change} was allowed");
            } catch (QueryException $e) {
                $this->assertStringContainsString('pack conversions are never changed', $e->getMessage());
            }
        }

        // Other columns, such as the reference MRP, may change.
        $owner->update('update packs set reference_mrp_paisa = 1200 where id = ?', [$this->product['pack_id']]);
        $owner->insert('insert into packs (product_id, pack_units, conversion_version, reference_mrp_paisa) values (?, 20, 2, 2000)', [$this->product['product_id']]);
        $this->assertSame([[10, 1], [20, 2]], array_map(
            fn ($r) => [$r->pack_units, $r->conversion_version],
            $this->fixture()->select('select pack_units, conversion_version from packs where product_id = ? order by conversion_version', [$this->product['product_id']]),
        ));
    }
}

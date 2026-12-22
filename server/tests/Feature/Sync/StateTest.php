<?php

namespace Tests\Feature\Sync;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDO;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\TestCase;

/**
 * GET /sync/state: full state, the gap-safe change_xid cursor, branch scope and
 * posted-through marks (SYN-5; sync-api.yaml StateResponse; core-tables.md change tracking; Q-050, Q-054).
 */
class StateTest extends TestCase
{
    use DeviceFixtures, LedgerFixtures;

    private const CHANGE_KEYS = ['products', 'packs', 'pack_prices', 'batches', 'stock_snapshot', 'credit_limits', 'deletions'];

    private array $acme;

    private array $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
        // A counter with the price fix: only such a counter gets batches (Q-176).
        $this->withHeaders(['X-Shell-Capabilities' => 'shelf-mrp']);
    }

    private function setStock(array $tenant, int $productId, int $quantity, string $state = 'saleable'): void
    {
        $this->fixture()->insert(
            'insert into stock_balances (tenant_id, legal_entity_id, branch_id, product_id, stock_state, quantity_base_units)
             values (?, ?, ?, ?, ?, ?)
             on conflict (tenant_id, branch_id, product_id, stock_state) do update set quantity_base_units = excluded.quantity_base_units',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $productId, $state, $quantity],
        );
    }

    private function makeConcept(): int
    {
        return $this->fixture()->selectOne(
            "insert into concepts (ingredients, strength, form) values ('paracetamol', '500mg', 'tablet') returning id",
        )->id;
    }

    /** @return list<int> */
    private function ids(TestResponse $response, string $list, string $key = 'id'): array
    {
        $ids = array_map(fn ($item) => $item[$key], $response->json("changes.{$list}"));
        sort($ids);

        return $ids;
    }

    private function stockOf(TestResponse $response): array
    {
        $rows = array_map(
            fn ($s) => [$s['product_id'], $s['stock_state'], $s['quantity_base_units']],
            $response->json('changes.stock_snapshot'),
        );
        sort($rows);

        return $rows;
    }

    private function appConnection(): PDO
    {
        $c = config('database.connections.pgsql');

        return new PDO(
            "pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}",
            $c['username'],
            $c['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /** A rule version (Q-027, Q-055); exactly one is in force at a time, so the fixtures keep only one in force. */
    private function makeRuleVersion(string $code, bool $inForce): int
    {
        return $this->fixture()->transaction(function ($db) use ($code, $inForce) {
            if ($inForce) {
                $db->update('update rule_versions set in_force_from = null');
            }

            return $db->selectOne(
                'insert into rule_versions (code, name, verified, in_force_from) values (?, ?, true, ?) returning id',
                [$code, "Test rules {$code}", $inForce ? '2020-01-01' : null],
            )->id;
        });
    }

    /** Puts a different rule version in force, in one transaction (Q-027). */
    private function putInForce(int $ruleVersionId): void
    {
        $this->fixture()->transaction(function ($db) use ($ruleVersionId) {
            $db->update('update rule_versions set in_force_from = null where id <> ?', [$ruleVersionId]);
            $db->update("update rule_versions set in_force_from = '2021-01-01' where id = ?", [$ruleVersionId]);
        });
    }

    private function classify(int $conceptId, int $ruleVersionId, string $captureLevel, bool $controlled): void
    {
        $this->fixture()->insert(
            "insert into concept_classifications (concept_id, rule_version_id, capture_level, controlled, medicinal, licence_restriction, qp_supervision, verified_by, verified_at)
             values (?, ?, ?, ?, true, 'none', false, 'Test Pharmacist', now())",
            [$conceptId, $ruleVersionId, $captureLevel, $controlled],
        );
    }

    private function linkedProduct(string $name, int $conceptId): array
    {
        $product = $this->makeProduct($name);
        $this->fixture()->update('update products set concept_id = ? where id = ?', [$conceptId, $product['product_id']]);

        return $product;
    }

    /** @return array<int, array{0: string, 1: bool}> capture_level and controlled by product ID */
    private function classificationOf(TestResponse $response): array
    {
        return collect($response->json('changes.products'))
            ->mapWithKeys(fn ($p) => [$p['id'] => [$p['capture_level'], $p['controlled']]])
            ->all();
    }

    public function test_SYN_5_full_state_without_cursor(): void
    {
        $concept = $this->makeConcept();
        $linked = $this->makeProduct('Panadol 500mg', 10, 1200);
        $this->fixture()->update('update products set concept_id = ? where id = ?', [$concept, $linked['product_id']]);
        $this->fixture()->update("update packs set gtin = '08901234567890' where id = ?", [$linked['pack_id']]);
        $unlinked = $this->makeProduct('Herbal syrup', 1, 350, linked: false);
        $batch = $this->makeBatch($this->acme, $linked['product_id'], 'B-777');
        $this->setStock($this->acme, $linked['product_id'], -4);
        $this->setStock($this->acme, $unlinked['product_id'], 9, 'quarantine');

        // Another tenant's batch and stock are not visible.
        $globex = $this->makeTenant('globex');
        $this->makeBatch($globex, $linked['product_id'], 'G-1');
        $this->setStock($globex, $linked['product_id'], 50);

        $response = $this->state($this->device);

        $response->assertOk()->assertJsonPath('full', true);
        $this->assertServerMeta($response);
        $this->assertIsString($response->json('cursor'));
        $this->assertNotSame('', $response->json('cursor'));
        $this->assertSame(self::CHANGE_KEYS, array_values(array_intersect(self::CHANGE_KEYS, array_keys($response->json('changes')))));
        $this->assertIsArray($response->json('posted_through'));

        $products = collect($response->json('changes.products'))->keyBy('id');
        foreach ([[$linked, 'Panadol 500mg', true], [$unlinked, 'Herbal syrup', false]] as [$p, $name, $isLinked]) {
            $item = $products[$p['product_id']];
            $this->assertStringContainsString($name, $item['name']);
            $this->assertSame($isLinked, $item['linked']);
            $this->assertContains($item['capture_level'], ['none', 'acknowledgement', 'prescription_reference', 'full_record']);
            $this->assertIsBool($item['controlled']);
        }

        $pack = collect($response->json('changes.packs'))->keyBy('id')[$linked['pack_id']];
        $this->assertSame([
            'id' => $linked['pack_id'], 'product_id' => $linked['product_id'], 'gtin' => '08901234567890',
            'pack_units' => 10, 'conversion_version' => 1, 'reference_mrp_paisa' => 1200,
        ], array_intersect_key($pack, array_flip(['id', 'product_id', 'gtin', 'pack_units', 'conversion_version', 'reference_mrp_paisa'])));
        $this->assertNull(collect($response->json('changes.packs'))->keyBy('id')[$unlinked['pack_id']]['gtin']);

        $batches = $response->json('changes.batches');
        $this->assertCount(1, $batches);
        $this->assertSame([
            'batch_id' => $batch, 'product_id' => $linked['product_id'], 'number' => 'B-777', 'expiry' => '2028-01-31',
            'printed_mrp_paisa' => 1000, 'presumed_gone' => false, 'recalled' => false,
        ], array_intersect_key($batches[0], array_flip(['batch_id', 'product_id', 'number', 'expiry', 'printed_mrp_paisa', 'presumed_gone', 'recalled'])));

        $this->assertSame([
            [$linked['product_id'], 'saleable', -4],
            [$unlinked['product_id'], 'quarantine', 9],
        ], $this->stockOf($response));
    }

    public function test_SYN_5_incremental_pull_returns_rows_changed_since_cursor(): void
    {
        $untouched = $this->makeProduct('Untouched');
        $renamed = $this->makeProduct('Before rename');
        $this->setStock($this->acme, $untouched['product_id'], 5);
        $this->setStock($this->acme, $renamed['product_id'], 5);

        $first = $this->state($this->device);
        $first->assertOk()->assertJsonPath('full', true);
        $cursor = $first->json('cursor');

        // Changes after the first pull: an update, new rows and a stock movement.
        $this->fixture()->update("update products set brand_name = 'After rename' where id = ?", [$renamed['product_id']]);
        $added = $this->makeProduct('New product');
        $batch = $this->makeBatch($this->acme, $added['product_id']);
        $this->setStock($this->acme, $renamed['product_id'], 2);

        $second = $this->state($this->device, $cursor);

        $second->assertOk()->assertJsonPath('full', false);
        $this->assertServerMeta($second);
        $this->assertSame(self::CHANGE_KEYS, array_values(array_intersect(self::CHANGE_KEYS, array_keys($second->json('changes')))));
        $products = collect($second->json('changes.products'))->keyBy('id');
        $this->assertStringContainsString('After rename', $products[$renamed['product_id']]['name']);
        $this->assertArrayHasKey($added['product_id'], $products->all());
        $this->assertArrayNotHasKey($untouched['product_id'], $products->all());
        $this->assertContains($added['pack_id'], $this->ids($second, 'packs'));
        $this->assertNotContains($untouched['pack_id'], $this->ids($second, 'packs'));
        $this->assertSame([$batch], $this->ids($second, 'batches', 'batch_id'));
        $this->assertSame([[$renamed['product_id'], 'saleable', 2]], $this->stockOf($second));

        // The new cursor moves on: nothing changed since.
        $third = $this->state($this->device, $second->json('cursor'));
        $third->assertOk()->assertJsonPath('full', false);
        $this->assertNotContains($renamed['product_id'], $this->ids($third, 'products'));
        $this->assertSame([], $this->stockOf($third));
    }

    public function test_SYN_5_state_cursor_never_misses_a_late_committing_transaction(): void
    {
        $committedLate = $this->makeProduct('Committed late');
        $committedEarly = $this->makeProduct('Committed early');
        $cursor = $this->state($this->device)->assertOk()->json('cursor');

        $a = $this->appConnection();
        $b = $this->appConnection();
        $tenant = (string) $this->acme['tenant_id'];
        $insert = 'insert into stock_balances (tenant_id, legal_entity_id, branch_id, product_id, stock_state, quantity_base_units)
                   values (?, ?, ?, ?, \'saleable\', ?)';
        $args = fn (int $productId, int $q) => [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $productId, $q];

        try {
            // A starts first and takes its transaction ID before B.
            $a->beginTransaction();
            $a->prepare("select set_config('app.tenant_id', ?, true)")->execute([$tenant]);
            $a->prepare($insert)->execute($args($committedLate['product_id'], 11));

            // B starts after A and commits first.
            $b->beginTransaction();
            $b->prepare("select set_config('app.tenant_id', ?, true)")->execute([$tenant]);
            $b->prepare($insert)->execute($args($committedEarly['product_id'], 22));
            $b->commit();

            // A pull while A is still open sees B's row only.
            $pull = $this->state($this->device, $cursor);
            $pull->assertOk();
            $this->assertSame([[$committedEarly['product_id'], 'saleable', 22]], $this->stockOf($pull));

            $a->commit();
        } finally {
            if ($a->inTransaction()) {
                $a->rollBack();
            }
            $a = $b = null;
        }

        // The next pull, from the cursor the previous pull returned, includes A's row.
        $next = $this->state($this->device, $pull->json('cursor'));
        $next->assertOk();
        $this->assertContains([$committedLate['product_id'], 'saleable', 11], $this->stockOf($next));
    }

    public function test_SYN_5_change_xid_set_by_trigger_on_insert_and_update(): void
    {
        $db = $this->fixture();

        foreach (['products', 'packs', 'batches', 'stock_balances'] as $table) {
            $column = $db->selectOne(
                "select format_type(a.atttypid, a.atttypmod) as type, a.attnotnull as not_null
                 from pg_attribute a where a.attrelid = ?::regclass and a.attname = 'change_xid' and not a.attisdropped",
                [$table],
            );
            $this->assertNotNull($column, "{$table}.change_xid");
            $this->assertSame(['xid8', true], [$column->type, $column->not_null], $table);

            $index = $db->selectOne(
                "select indexdef from pg_indexes where schemaname = 'public' and tablename = ? and indexdef like '%change_xid%'",
                [$table],
            );
            $this->assertNotNull($index, "index on {$table}.change_xid");
            if ($table !== 'products' && $table !== 'packs') {
                $this->assertMatchesRegularExpression('/\(tenant_id, change_xid\)/', $index->indexdef, $table);
            }
        }

        // Insert: each row takes the inserting transaction's ID, whatever value the insert names.
        $db->beginTransaction();
        $product = $this->makeProduct('Tracked');
        $batch = $this->makeBatch($this->acme, $product['product_id']);
        $this->setStock($this->acme, $product['product_id'], 3);
        $insertXid = $db->selectOne('select pg_current_xact_id()::text as x')->x;
        $db->commit();

        $xids = fn () => [
            $db->selectOne('select change_xid::text as x from products where id = ?', [$product['product_id']])->x,
            $db->selectOne('select change_xid::text as x from packs where id = ?', [$product['pack_id']])->x,
            $db->selectOne('select change_xid::text as x from batches where id = ?', [$batch])->x,
            $db->selectOne('select change_xid::text as x from stock_balances where product_id = ?', [$product['product_id']])->x,
        ];
        $this->assertSame(array_fill(0, 4, $insertXid), $xids());

        // Update: each row takes the updating transaction's ID.
        $db->beginTransaction();
        $db->update("update products set brand_name = 'Tracked 2' where id = ?", [$product['product_id']]);
        $db->update('update packs set reference_mrp_paisa = 1100 where id = ?', [$product['pack_id']]);
        $db->update("update batches set number = 'B-002' where id = ?", [$batch]);
        $db->update('update stock_balances set quantity_base_units = 1 where product_id = ?', [$product['product_id']]);
        $updateXid = $db->selectOne('select pg_current_xact_id()::text as x')->x;
        $db->commit();

        $this->assertNotSame($insertXid, $updateXid);
        $this->assertSame(array_fill(0, 4, $updateXid), $xids());

        // A value named by the writer is replaced by the trigger.
        $db->beginTransaction();
        $db->update("update products set change_xid = '1'::xid8 where id = ?", [$product['product_id']]);
        $ownXid = $db->selectOne('select pg_current_xact_id()::text as x')->x;
        $db->commit();
        $this->assertSame($ownXid, $xids()[0]);
    }

    public function test_SYN_5_products_and_packs_are_whole_global_catalog(): void
    {
        $a = $this->makeProduct('Never stocked anywhere');
        $b = $this->makeProduct('Stocked by globex only');
        $globex = $this->makeTenant('globex');
        $globexDevice = $this->makeDevice($globex, 'W1');
        $this->setStock($globex, $b['product_id'], 10);

        foreach ([$this->device, $globexDevice] as $device) {
            $response = $this->state($device);
            $response->assertOk();
            $products = $this->ids($response, 'products');
            $packs = $this->ids($response, 'packs');

            $this->assertContains($a['product_id'], $products);
            $this->assertContains($b['product_id'], $products);
            $this->assertContains($this->suspenseProductId(), $products);
            $this->assertContains($a['pack_id'], $packs);
            $this->assertContains($b['pack_id'], $packs);
            $this->assertSame($this->fixture()->table('products')->count(), count($products));
            $this->assertSame($this->fixture()->table('packs')->count(), count($packs));
        }
    }

    public function test_SYN_5_stock_snapshot_covers_device_branch_only(): void
    {
        $p = $this->makeProduct();
        $b2 = $this->makeBranch($this->acme, 'B2');
        $this->setStock($this->acme, $p['product_id'], 7);
        $this->setStock($this->acme, $p['product_id'], 2, 'with_supplier');
        $this->setStock($b2, $p['product_id'], 40);
        $this->makeBatch($b2, $p['product_id'], 'B2-ONLY');
        $here = $this->makeBatch($this->acme, $p['product_id'], 'HERE');
        $this->setStock($this->makeTenant('globex'), $p['product_id'], 90);

        $response = $this->state($this->device);

        $response->assertOk();
        $this->assertSame([
            [$p['product_id'], 'saleable', 7],
            [$p['product_id'], 'with_supplier', 2],
        ], $this->stockOf($response));
        $this->assertSame([$here], $this->ids($response, 'batches', 'batch_id'));

        // A device in branch B2 sees B2's stock.
        $other = $this->makeDevice($b2, 'W1');
        $this->assertSame([[$p['product_id'], 'saleable', 40]], $this->stockOf($this->state($other)->assertOk()));
    }

    public function test_SYN_5_empty_lists_for_pack_prices_and_deletions(): void
    {
        $this->makeProduct();
        $customer = $this->makeCustomer($this->acme);
        $this->fixture()->update('update customers set credit_limit_paisa = 500000 where id = ?', [$customer]);

        $full = $this->state($this->device);
        $full->assertOk();
        $incremental = $this->state($this->device, $full->json('cursor'));
        $incremental->assertOk();

        foreach ([$full, $incremental] as $response) {
            $this->assertSame([], $response->json('changes.pack_prices'));
            $this->assertSame([], $response->json('changes.deletions'));
        }
    }

    /** @return array<int, array{0: int, 1: int}> limit_paisa and balance_paisa by customer ID */
    private function creditLimitsOf(TestResponse $response): array
    {
        $limits = [];
        foreach ($response->json('changes.credit_limits') as $item) {
            foreach (['customer_id', 'limit_paisa', 'balance_paisa'] as $key) {
                $this->assertIsInt($item[$key] ?? null, "credit_limits item {$key} (sync-api.yaml CreditLimitItem)");
            }
            $limits[$item['customer_id']] = [$item['limit_paisa'], $item['balance_paisa']];
        }
        ksort($limits);

        return $limits;
    }

    /** Posts a sale with an udhaar tender of $amount paisa for the customer (ACC-1). */
    private function udhaarSale(array $device, int $sequence, array $customer, int $amount): void
    {
        $p = $this->product ??= $this->makeProduct('Udhaar product');
        $sale = $this->sale($device, $sequence, [$this->saleLine($p['product_id'], $p['pack_id'], 1, ['line_amount_paisa' => $amount, 'pack_price_paisa' => $amount * 10, 'pack_mrp_paisa' => $amount * 10])],
            body: ['customer' => $customer, 'tenders' => [['method' => 'udhaar', 'amount_paisa' => $amount]]]);
        $this->sendSale($device, $sale)->assertOk();
        $this->assertContains($this->postingOf($sale['doc_id'])->status, ['posted', 'posted_flagged']);
    }

    private ?array $product = null;

    public function test_SYN_5_credit_limits_list_every_customer_but_suspense(): void
    {
        $withBalance = $this->makeCustomer($this->acme, 'Bilal');
        $this->setCreditLimit($withBalance, 500_000);
        $noEntries = $this->makeCustomer($this->acme, 'Sana');
        $zeroLimit = $this->makeCustomer($this->acme, 'Imran');
        $this->setCreditLimit($noEntries, 20_000);
        // Customers are tenant-wide: one made in another branch is listed too (Q-066).
        $otherBranch = $this->makeCustomer($this->makeBranch($this->acme, 'B2'), 'Other branch');
        $this->setCreditLimit($otherBranch, 7_000);
        // Another tenant's customer is never listed.
        $this->makeCustomer($this->makeTenant('globex'), 'Globex customer');

        $this->udhaarSale($this->device, 1, $this->existingCustomer($withBalance), 1_250);
        $this->udhaarSale($this->device, 2, $this->existingCustomer($withBalance), 750);
        // An unknown customer creates the suspense customer, which is never sent.
        $this->udhaarSale($this->device, 3, $this->existingCustomer(424242), 300);
        $suspense = $this->suspenseCustomerId($this->acme);
        $this->assertNotNull($suspense);
        // A customer created offline is listed once posted, with a limit of 0 (Q-069).
        $uuid = (string) Str::uuid7();
        $this->udhaarSale($this->device, 4, $this->newCustomer($uuid), 400);
        $offline = $this->fixture()->selectOne('select id from customers where client_uuid = ?', [$uuid])->id;

        $response = $this->state($this->device);

        $response->assertOk()->assertJsonPath('full', true);
        $expected = [
            $withBalance => [500_000, 2_000],
            $noEntries => [20_000, 0],
            $zeroLimit => [0, 0],
            $otherBranch => [7_000, 0],
            $offline => [0, 400],
        ];
        ksort($expected);
        $this->assertSame($expected, $this->creditLimitsOf($response));
        $this->assertArrayNotHasKey($suspense, $this->creditLimitsOf($response));
    }

    public function test_SYN_5_credit_limit_resent_when_khata_balance_changes(): void
    {
        $bilal = $this->makeCustomer($this->acme, 'Bilal');
        $sana = $this->makeCustomer($this->acme, 'Sana');
        $this->setCreditLimit($bilal, 10_000);
        $this->setCreditLimit($sana, 10_000);
        $this->udhaarSale($this->device, 1, $this->existingCustomer($sana), 100);

        $first = $this->state($this->device);
        $first->assertOk();
        $this->assertSame([$bilal => [10_000, 0], $sana => [10_000, 100]], $this->creditLimitsOf($first));

        // Bilal's first udhaar creates his balance row; Sana's second updates hers. No customers row changes.
        $before = $this->fixture()->select('select id, change_xid::text as x from customers order by id');
        $this->udhaarSale($this->device, 2, $this->existingCustomer($bilal), 2_500);
        $second = $this->state($this->device, $first->json('cursor'));
        $second->assertOk()->assertJsonPath('full', false);
        $this->assertSame([$bilal => [10_000, 2_500]], $this->creditLimitsOf($second));

        $this->udhaarSale($this->device, 3, $this->existingCustomer($sana), 400);
        $third = $this->state($this->device, $second->json('cursor'));
        $third->assertOk();
        $this->assertSame([$sana => [10_000, 500]], $this->creditLimitsOf($third));
        $this->assertEquals($before, $this->fixture()->select('select id, change_xid::text as x from customers order by id'), 'customers rows untouched by posting');

        // Nothing changed since.
        $this->assertSame([], $this->creditLimitsOf($this->state($this->device, $third->json('cursor'))->assertOk()));

        // khata_balances is tracked like the other state tables (Q-054, Q-066).
        foreach (['customers', 'khata_balances'] as $table) {
            $column = $this->fixture()->selectOne(
                "select format_type(a.atttypid, a.atttypmod) as type, a.attnotnull as not_null
                 from pg_attribute a where a.attrelid = ?::regclass and a.attname = 'change_xid' and not a.attisdropped",
                [$table],
            );
            $this->assertNotNull($column, "{$table}.change_xid");
            $this->assertSame(['xid8', true], [$column->type, $column->not_null], $table);
            $index = $this->fixture()->selectOne(
                "select indexdef from pg_indexes where schemaname = 'public' and tablename = ? and indexdef like '%(tenant_id, change_xid)%'",
                [$table],
            );
            $this->assertNotNull($index, "index (tenant_id, change_xid) on {$table}");
        }
    }

    public function test_SYN_5_credit_limit_resent_when_customer_changes(): void
    {
        $bilal = $this->makeCustomer($this->acme, 'Bilal');
        $sana = $this->makeCustomer($this->acme, 'Sana');
        $this->setCreditLimit($sana, 3_000);
        $this->udhaarSale($this->device, 1, $this->existingCustomer($sana), 1_000);

        $first = $this->state($this->device);
        $first->assertOk();
        $this->assertSame([$bilal => [0, 0], $sana => [3_000, 1_000]], $this->creditLimitsOf($first));

        // The owner raises Bilal's limit; Sana's balance row and customer row are untouched.
        $this->setCreditLimit($bilal, 15_000);
        $added = $this->makeCustomer($this->acme, 'Imran');

        $second = $this->state($this->device, $first->json('cursor'));

        $second->assertOk()->assertJsonPath('full', false);
        $this->assertSame([$bilal => [15_000, 0], $added => [0, 0]], $this->creditLimitsOf($second));

        // A change to the customer row carries the current balance with it.
        $this->setCreditLimit($sana, 2_000);
        $third = $this->state($this->device, $second->json('cursor'));
        $third->assertOk();
        $this->assertSame([$sana => [2_000, 1_000]], $this->creditLimitsOf($third));

        // The customer's change_xid is set by the trigger, whatever the writer names.
        $db = $this->fixture();
        $db->beginTransaction();
        $db->update("update customers set name = 'Sana B', change_xid = '1'::xid8 where id = ?", [$sana]);
        $xid = $db->selectOne('select pg_current_xact_id()::text as x')->x;
        $db->commit();
        $this->assertSame($xid, $db->selectOne('select change_xid::text as x from customers where id = ?', [$sana])->x);
    }

    /** @return array<int, array{name: mixed, phone: mixed, client_uuid: mixed}> by customer ID; each key must be present (sync-api.yaml CreditLimitItem, Q-074, Q-075) */
    private function customerDetailsOf(TestResponse $response): array
    {
        $details = [];
        foreach ($response->json('changes.credit_limits') as $item) {
            foreach (['name', 'phone', 'client_uuid'] as $key) {
                $this->assertArrayHasKey($key, $item, "credit_limits item {$key} (sync-api.yaml CreditLimitItem)");
            }
            $details[$item['customer_id']] = ['name' => $item['name'], 'phone' => $item['phone'], 'client_uuid' => $item['client_uuid']];
        }
        ksort($details);

        return $details;
    }

    public function test_SYN_5_credit_limits_carry_name_phone_and_client_uuid(): void
    {
        $bilal = $this->makeCustomer($this->acme, 'Bilal Ahmed');
        $this->fixture()->update("update customers set phone = '03211234567' where id = ?", [$bilal]);
        $this->setCreditLimit($bilal, 50_000);
        // No phone recorded: phone is null (Q-074).
        $sana = $this->makeCustomer($this->acme, 'Sana');

        // A customer created offline carries the client_uuid it was created with (Q-075),
        // and the name and phone from the document (Q-069).
        $uuid = (string) Str::uuid7();
        $this->udhaarSale($this->device, 1, $this->newCustomer($uuid, 'Ayesha Khan', '03001234567'), 400);
        $offline = $this->fixture()->selectOne('select id from customers where client_uuid = ?', [$uuid])->id;

        $full = $this->state($this->device);

        $full->assertOk()->assertJsonPath('full', true);
        $expected = [
            $bilal => ['name' => 'Bilal Ahmed', 'phone' => '03211234567', 'client_uuid' => null],
            $sana => ['name' => 'Sana', 'phone' => null, 'client_uuid' => null],
            $offline => ['name' => 'Ayesha Khan', 'phone' => '03001234567', 'client_uuid' => $uuid],
        ];
        ksort($expected);
        $this->assertSame($expected, $this->customerDetailsOf($full));
        // Limits and balances are unchanged by the new keys (Q-066).
        $limits = [$bilal => [50_000, 0], $sana => [0, 0], $offline => [0, 400]];
        ksort($limits);
        $this->assertSame($limits, $this->creditLimitsOf($full));

        // A name or phone edit re-sends the customer with the new values (Q-066, Q-074).
        $this->fixture()->update("update customers set name = 'Sana Iqbal', phone = '03451112222' where id = ?", [$sana]);
        $incremental = $this->state($this->device, $full->json('cursor'));
        $incremental->assertOk()->assertJsonPath('full', false);
        $this->assertSame(
            [$sana => ['name' => 'Sana Iqbal', 'phone' => '03451112222', 'client_uuid' => null]],
            $this->customerDetailsOf($incremental),
        );
    }

    public function test_SYN_5_credit_limit_client_uuid_null_for_server_created_customer(): void
    {
        $serverCreated = $this->makeCustomer($this->acme, 'Imran');
        $this->setCreditLimit($serverCreated, 10_000);
        $this->udhaarSale($this->device, 1, $this->existingCustomer($serverCreated), 1_000);
        $uuid = (string) Str::uuid7();
        $this->udhaarSale($this->device, 2, $this->newCustomer($uuid, 'Offline Ayesha', '03001234567'), 200);

        $response = $this->state($this->device);

        $response->assertOk();
        $details = $this->customerDetailsOf($response);
        $this->assertArrayHasKey($serverCreated, $details);
        $this->assertNull($details[$serverCreated]['client_uuid']);
        $this->assertSame('Imran', $details[$serverCreated]['name']);
        // Only the customer created offline carries a client_uuid, and it is its own.
        $withUuid = array_filter($details, fn ($d) => $d['client_uuid'] !== null);
        $this->assertSame([$uuid], array_values(array_map(fn ($d) => $d['client_uuid'], $withUuid)));
    }

    public function test_SYN_5_posted_through_per_device_and_epoch_in_branch(): void
    {
        config()->set('sync.sequence_gap_timeout_seconds', 600);
        $p = $this->makeProduct();
        $line = fn () => [$this->saleLine($p['product_id'], $p['pack_id'], 1)];

        // W1 epoch 1: 1 and 2 posted, 4 waits behind the gap at 3.
        foreach ([1, 2, 4] as $sequence) {
            $this->sendSale($this->device, $this->sale($this->device, $sequence, $line()))->assertOk();
        }
        // W1 epoch 2: nothing yet.
        $this->addEpoch($this->acme, $this->device, 2);
        // W2 epoch 1: 1 posted.
        $w2 = $this->makeDevice($this->acme, 'W2');
        $this->sendSale($w2, $this->sale($w2, 1, $line()))->assertOk();

        // Other branches and tenants are not listed.
        $b2Device = $this->makeDevice($this->makeBranch($this->acme, 'B2'), 'W1');
        $this->sendSale($b2Device, $this->sale($b2Device, 1, $line()))->assertOk();
        $globexDevice = $this->makeDevice($this->makeTenant('globex'), 'W1');
        $this->sendSale($globexDevice, $this->sale($globexDevice, 1, $line()))->assertOk();

        $response = $this->state($this->device);

        $response->assertOk();
        $marks = array_map(fn ($m) => [$m['device_id'], $m['install_epoch'], $m['device_sequence']], $response->json('posted_through'));
        sort($marks);
        $this->assertSame([
            [$this->device['device_id'], 1, 2],
            [$this->device['device_id'], 2, 0],
            [$w2['device_id'], 1, 1],
        ], $marks);

        // Incremental pulls carry the marks too.
        $this->assertCount(3, $this->state($this->device, $response->json('cursor'))->assertOk()->json('posted_through'));
    }

    public function test_SYN_5_state_requires_device_token(): void
    {
        $this->assertError($this->withoutToken()->getJson('/api/v1/sync/state'), 401);
        $this->assertError($this->withToken('not-a-token')->getJson('/api/v1/sync/state'), 401);
        $this->assertError($this->withToken($this->acme['tenant_id'].'.'.self::b64url(random_bytes(32)))->getJson('/api/v1/sync/state'), 401);

        $revoked = $this->makeDevice($this->acme, 'W2', revoked: true);
        $this->assertError($this->state($revoked), 401);

        $this->state($this->device)->assertOk();
    }

    public function test_SYN_5_malformed_cursor_returns_400(): void
    {
        $this->state($this->device)->assertOk();

        foreach (['not a cursor', '1.5'] as $cursor) {
            $response = $this->withToken($this->device['token'])->getJson('/api/v1/sync/state?cursor='.rawurlencode($cursor));
            $this->assertSame(400, $response->getStatusCode(), "cursor '{$cursor}'");
            $this->assertError($response, 400);
        }

        $this->assertError($this->withToken($this->device['token'])->getJson('/api/v1/sync/state?cursor[]=1'), 400);
    }

    public function test_SYN_5_unclassified_product_sent_as_acknowledgement(): void
    {
        $old = $this->makeRuleVersion('TEST_OLD', inForce: false);
        $now = $this->makeRuleVersion('TEST_NOW', inForce: true);

        // No concept (CAT-3).
        $unlinked = $this->makeProduct('Unlinked', linked: false);
        // A concept classified only under a rule version not in force.
        $onlyOld = $this->makeConcept();
        $this->classify($onlyOld, $old, 'full_record', true);
        $classifiedOnlyUnderOld = $this->linkedProduct('Classified only under old', $onlyOld);
        // A concept with no classification at all.
        $unclassified = $this->linkedProduct('Unclassified concept', $this->makeConcept());
        // Contrast: classified under the rule version in force, carrying its values.
        $strict = $this->makeConcept();
        $this->classify($strict, $now, 'full_record', true);
        $this->classify($strict, $old, 'none', false);
        $classifiedStrict = $this->linkedProduct('Classified strict', $strict);
        $open = $this->makeConcept();
        $this->classify($open, $now, 'none', false);
        $this->classify($open, $old, 'full_record', true);
        $classifiedOpen = $this->linkedProduct('Classified open', $open);

        $response = $this->state($this->device);

        $response->assertOk()->assertJsonPath('full', true);
        $sent = $this->classificationOf($response);
        $this->assertSame(['acknowledgement', false], $sent[$unlinked['product_id']], 'no concept');
        $this->assertSame(['acknowledgement', false], $sent[$classifiedOnlyUnderOld['product_id']], 'classified only under a version not in force');
        $this->assertSame(['acknowledgement', false], $sent[$unclassified['product_id']], 'concept with no classification');
        $this->assertSame(['full_record', true], $sent[$classifiedStrict['product_id']], 'classified under the version in force');
        $this->assertSame(['none', false], $sent[$classifiedOpen['product_id']], 'classified under the version in force');
    }

    public function test_SYN_5_classification_change_resends_product(): void
    {
        $a = $this->makeRuleVersion('TEST_A', inForce: true);
        $b = $this->makeRuleVersion('TEST_B', inForce: false);

        $changing = $this->makeConcept();
        $this->classify($changing, $a, 'prescription_reference', false);
        $this->classify($changing, $b, 'none', false);
        $first = $this->linkedProduct('Changing concept, first brand', $changing);
        $second = $this->linkedProduct('Changing concept, second brand', $changing);

        $steady = $this->makeConcept();
        $this->classify($steady, $a, 'none', false);
        $this->classify($steady, $b, 'full_record', true);
        $unrelated = $this->linkedProduct('Unrelated concept', $steady);
        $unlinked = $this->makeProduct('Unlinked', linked: false);

        $initial = $this->state($this->device);
        $initial->assertOk()->assertJsonPath('full', true);
        $this->assertSame(['prescription_reference', false], $this->classificationOf($initial)[$first['product_id']]);

        // The concept's classification under the rule version in force changes; no products row is touched.
        $this->fixture()->update(
            "update concept_classifications set capture_level = 'full_record', controlled = true where concept_id = ? and rule_version_id = ?",
            [$changing, $a],
        );

        $afterClassification = $this->state($this->device, $initial->json('cursor'));

        $afterClassification->assertOk()->assertJsonPath('full', false);
        $sent = $this->classificationOf($afterClassification);
        $this->assertSame(['full_record', true], $sent[$first['product_id']] ?? null, 'first product of the changed concept re-sent');
        $this->assertSame(['full_record', true], $sent[$second['product_id']] ?? null, 'second product of the changed concept re-sent');
        $this->assertArrayNotHasKey($unrelated['product_id'], $sent);
        $this->assertArrayNotHasKey($unlinked['product_id'], $sent);

        // A different rule version is put in force: every product is re-sent, with that version's values.
        $this->putInForce($b);

        $afterSwitch = $this->state($this->device, $afterClassification->json('cursor'));

        $afterSwitch->assertOk()->assertJsonPath('full', false);
        $sent = $this->classificationOf($afterSwitch);
        $this->assertSame($this->fixture()->table('products')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(), $this->ids($afterSwitch, 'products'));
        $this->assertSame(['none', false], $sent[$first['product_id']]);
        $this->assertSame(['none', false], $sent[$second['product_id']]);
        $this->assertSame(['full_record', true], $sent[$unrelated['product_id']]);
        $this->assertSame(['acknowledgement', false], $sent[$unlinked['product_id']]);
        $this->assertSame(['acknowledgement', false], $sent[$this->suspenseProductId()]);
    }
}

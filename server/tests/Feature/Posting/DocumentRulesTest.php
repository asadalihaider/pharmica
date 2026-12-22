<?php

namespace Tests\Feature\Posting;

use App\Modules\Posting\DocumentDecoder;
use Illuminate\Support\Facades\DB;
use ReflectionClassConstant;
use Tests\Support\HardeningFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Slice 21: immutable documents (TXN-3) and schema versions (TXN-4; Q-198, sale.v2.schema.json).
 *
 * Posted rows are insert-only for the application role: inbox, documents, stock movements,
 * posting facts and flags have no UPDATE or DELETE. A sale line's only updatable columns are what
 * later returns add (returned_base_units, returned_cost_paisa, change_xid). The signed bytes in the
 * inbox keep each line's price, MRP, tax treatment, batch and unit conversion; its cost is the COGS
 * fact and sale_lines.cost_paisa. Corrections are new documents.
 */
class DocumentRulesTest extends TestCase
{
    use HardeningFixtures, ProfileFixtures, ReturnFixtures, SalesFixtures;

    private array $acme;

    private array $device;

    private array $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->product = $this->makeProduct();
        $this->activateProduct($this->acme, $this->product, 800);
    }

    public function test_TXN_3_app_role_cannot_update_or_delete_posted_rows(): void
    {
        foreach (['inbox', 'documents', 'stock_movements', 'posting_facts', 'document_flags', 'sale_bills', 'sale_lines'] as $table) {
            $p = DB::selectOne('select has_table_privilege(?, \'UPDATE\') as u, has_table_privilege(?, \'DELETE\') as d, has_table_privilege(?, \'TRUNCATE\') as t', [$table, $table, $table]);
            $this->assertSame([false, false, false], [$p->u, $p->d, $p->t], "{$table}: no table-wide UPDATE, DELETE or TRUNCATE");
        }

        $updatable = array_map(fn ($r) => $r->column_name, DB::select(
            "select column_name from information_schema.columns
             where table_name = 'sale_lines' and has_column_privilege('sale_lines', column_name, 'UPDATE')
             order by column_name"
        ));
        $this->assertSame(['returned_base_units', 'returned_cost_paisa'], $updatable, 'only what returns add (change_xid is set by trigger)');

        foreach (['inbox', 'documents', 'stock_movements', 'posting_facts'] as $table) {
            $columns = DB::select(
                "select column_name from information_schema.columns
                 where table_name = ? and has_column_privilege(?, column_name, 'UPDATE')",
                [$table, $table],
            );
            $this->assertSame([], $columns, "{$table}: no updatable column");
        }
    }

    public function test_TXN_3_sale_line_keeps_price_mrp_tax_batch_conversion_and_cost(): void
    {
        $batchId = $this->makeBatch($this->acme, $this->product['product_id']);
        $line = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 5, [
            'pack_units' => 10, 'pack_mrp_paisa' => 1000, 'pack_price_paisa' => 950, 'line_amount_paisa' => 475,
            'batch' => ['batch_id' => $batchId], 'batch_source' => 'scanned',
        ]);
        $sale = $this->sale($this->device, 1, [$line]);
        $this->sendSale($this->device, $sale)->assertOk();
        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $before = $this->saleLineRow($line['line_id']);
        $this->assertSame([5, 10, $batchId, 400], [(int) $before->quantity_base_units, (int) $before->pack_units, (int) $before->batch_id, (int) $before->cost_paisa]);

        // Settings and catalog change afterwards: tax profile, trade price, reference MRP.
        $this->fixture()->update("update tenants set tax_profile = 'registered' where id = ?", [$this->acme['tenant_id']]);
        $this->fixture()->update('update tenant_products set trade_price_paisa = 2000 where product_id = ?', [$this->product['product_id']]);
        $this->fixture()->update('update packs set reference_mrp_paisa = 1500 where id = ?', [$this->product['pack_id']]);
        $later = $this->sale($this->device, 2, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 5)]);
        $this->sendSale($this->device, $later)->assertOk();
        $this->assertSame(1000, (int) $this->saleLinesOf($later['doc_id'])[0]->cost_paisa, 'the later line costs at the new price');

        $after = $this->saleLineRow($line['line_id']);
        $this->assertSame((array) $before, (array) $after, 'the first line is unchanged');
        $this->assertSame([400], $this->factsOfDoc($sale['doc_id'], 'COGS'));

        // The signed bytes still carry what was sold, as it was sold.
        $bytes = $this->fixture()->selectOne("select convert_from(raw_bytes, 'UTF8') as b from inbox where doc_id = ?", [$sale['doc_id']])->b;
        $stored = json_decode(is_resource($bytes) ? stream_get_contents($bytes) : $bytes, true)['body']['lines'][0];
        $this->assertSame(
            [950, 1000, ['profile' => 'unregistered_retailer', 'output_tax_paisa' => 0], ['batch_id' => $batchId], 10, 1],
            [$stored['pack_price_paisa'], $stored['pack_mrp_paisa'], $stored['tax_treatment'], $stored['batch'], $stored['pack_units'], $stored['item']['conversion_version']],
        );
    }

    public function test_TXN_3_correction_is_a_new_document_original_unchanged(): void
    {
        $manager = $this->userWithPin($this->acme, 'manager@acme.example', '4321', 'manager');
        $sale = $this->sale($this->device, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 3)]);
        $this->sendSale($this->device, $sale)->assertOk();
        $original = $this->documentOf($sale['doc_id']);
        $originalMoves = $this->stockMovesOf($sale['doc_id']);
        $hash = fn () => $this->fixture()->selectOne("select encode(sha256, 'hex') as h from inbox where doc_id = ?", [$sale['doc_id']])->h;
        $inbox = $hash();

        $approval = $this->approvalId($this->device, 'void_bill', $manager, '4321');
        $void = $this->reversalDoc($this->device, 2, 'sale_void', $sale, [['method' => 'cash', 'amount_paisa' => -300]], $approval);
        $this->sendSale($this->device, $void)->assertOk();

        $correction = $this->documentOf($void['doc_id']);
        $this->assertNotNull($correction, 'the void is its own document');
        $this->assertNotSame($original->id, $correction->id);
        $this->assertSame((array) $original, (array) $this->documentOf($sale['doc_id']), 'the sale document is unchanged');
        $this->assertSame($originalMoves, $this->stockMovesOf($sale['doc_id']), 'its movements are unchanged');
        $this->assertSame($inbox, $hash());
        $this->assertSame(0, $this->balance($this->acme, $this->product['product_id']), 'the void moved the stock back itself');
    }

    public function test_TXN_4_every_contract_schema_version_has_a_decoder(): void
    {
        $decoders = (new ReflectionClassConstant(DocumentDecoder::class, 'BODY_SCHEMAS'))->getValue();
        $found = 0;

        foreach (glob(base_path('../docs/contracts/*.schema.json')) as $contract) {
            $schema = json_decode(file_get_contents($contract), true, 512, JSON_THROW_ON_ERROR);
            if (! isset($schema['x-doc-type'])) {
                continue;
            }
            [$type, $version] = [$schema['x-doc-type'], $schema['x-schema-version']];
            $found++;

            $file = $decoders[$type][$version] ?? null;
            $this->assertNotNull($file, "{$type} schema_version {$version} has a decoder");
            $this->assertSame(hash_file('sha256', $contract), hash_file('sha256', resource_path("contracts/{$file}")), "{$file} is the contract byte for byte");
        }

        $this->assertGreaterThanOrEqual(11, $found, 'every document type and version in docs/contracts');
        $this->assertSame([1, 2, 3], array_keys($decoders['sale']), 'sale versions 1 to 3');
    }

    public function test_TXN_4_old_schema_versions_still_post(): void
    {
        // A counter off for weeks sends what it made then: sale v1 and shift_close v1 and v2.
        $v1 = $this->sale($this->device, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)]);
        $v2 = $this->sale($this->device, 2, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1, ['approval_ref' => null])], ['schema_version' => 2]);
        $close1 = $this->shiftClose($this->device, 3);
        $close2 = $this->shiftCloseV2($this->device, 4);

        $this->send($this->device, array_map(fn ($d) => $this->item($this->device, $d), [$v1, $v2, $close1, $close2]))->assertOk();

        foreach ([$v1, $v2, $close1, $close2] as $doc) {
            $this->assertSame('posted', $this->postingOf($doc['doc_id'])->status, "{$doc['doc_type']} v{$doc['schema_version']}");
            $this->assertSame((int) $doc['schema_version'], (int) $this->fixture()->selectOne('select schema_version from inbox where doc_id = ?', [$doc['doc_id']])->schema_version, 'keeps its version');
        }
        $this->assertSame(-2, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_4_unknown_schema_version_goes_to_review(): void
    {
        $future = $this->sale($this->device, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)], ['schema_version' => 4]);
        $this->sendSale($this->device, $future)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');

        $posting = $this->postingOf($future['doc_id']);
        $this->assertSame(['review', 'UNDECODABLE'], [$posting->status, $posting->review_reason], 'kept for review, never rejected');
        $this->assertNull($this->documentOf($future['doc_id']));
    }
}

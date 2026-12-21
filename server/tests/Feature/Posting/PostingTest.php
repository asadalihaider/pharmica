<?php

namespace Tests\Feature\Posting;

use App\Modules\Posting\DeviceStreamPoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/** Stage 2: posting order, review, suspense records and one transaction per document (TXN-1, TXN-5). */
class PostingTest extends TestCase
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
        $this->activateProduct($this->acme, $this->product);
    }

    private function aSale(int $sequence, int $quantity = 1, array $device = []): array
    {
        return $this->sale($device ?: $this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $quantity)]);
    }

    /** Document IDs in the order stage 2 created them, keyed by device sequence. */
    private function postingOrder(): array
    {
        return array_map(fn ($r) => $r->device_sequence, $this->fixture()->select(
            'select i.device_sequence from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id order by d.id'
        ));
    }

    public function test_TXN_1_json_failing_sale_schema_goes_to_review_as_undecodable(): void
    {
        $cases = [
            'body fails the sale schema' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['total_paisa' => -5]]),
            'unknown body property' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['surprise' => true]]),
            'missing envelope field' => fn ($s) => array_diff_key($this->aSale($s), ['business_date' => true]),
            'unknown schema version' => fn ($s) => array_replace($this->aSale($s), ['schema_version' => 99]),
            'doc_id not a UUIDv7' => fn ($s) => array_replace($this->aSale($s), ['doc_id' => (string) Str::uuid()]),
            'occurred_at without an offset' => fn ($s) => array_replace($this->aSale($s), ['occurred_at' => '2026-12-10T14:32:05']),
            // Limits added to sale.schema.json and envelope.md by Q-043.
            'quantity above 1,000,000' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['lines' => [['quantity_base_units' => 1_000_001]]]]),
            'pack_units above 1,000,000' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['lines' => [['pack_units' => 1_000_001]]]]),
            'paisa above 10^12' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['lines' => [['line_amount_paisa' => 1_000_000_000_001]]]]),
            'tender above 10^12' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['tenders' => [['amount_paisa' => 1_000_000_000_001]]]]),
            'cash rounding below -10^12' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['cash_rounding_paisa' => -1_000_000_000_001]]),
            'more than 500 lines' => fn ($s) => $this->sale($this->device, $s, array_map(fn () => $this->saleLine($this->product['product_id'], $this->product['pack_id'], 1), range(1, 501))),
            'more than 20 tenders' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['tenders' => array_fill(0, 21, ['method' => 'cash', 'amount_paisa' => 1])]]),
            'occurred_at before 2000' => fn ($s) => array_replace($this->aSale($s), ['occurred_at' => '1999-12-31T23:59:59+05:00']),
            'business_date after 2100' => fn ($s) => array_replace($this->aSale($s), ['business_date' => '2101-01-01']),
            'batch expiry year 0000' => fn ($s) => array_replace_recursive($this->aSale($s), ['body' => ['lines' => [['batch' => ['number' => 'L1', 'expiry' => '0000-01-01']]]]]),
            'integer too large for the server' => fn ($s) => null,
        ];

        $sequence = 0;
        foreach ($cases as $name => $make) {
            $sequence++;
            $document = $make($sequence);

            if ($document === null) {
                $document = $this->aSale($sequence);
                $bytes = str_replace('"quantity_base_units":1', '"quantity_base_units":99999999999999999999999', $this->bytesOf($document));
            } else {
                $bytes = $this->bytesOf($document);
            }

            $this->send($this->device, [$this->item($this->device, $document, $bytes)])
                ->assertOk()
                ->assertJsonPath('results.0.status', 'acknowledged');

            $posting = $this->postingOf($document['doc_id']);
            $this->assertSame('review', $posting->status, $name);
            $this->assertSame('UNDECODABLE', $posting->review_reason, $name);
            $this->assertNull($this->documentOf($document['doc_id']), $name);
        }

        $this->assertSame(0, $this->fixture()->table('stock_movements')->count());
    }

    public function test_TXN_1_server_sale_schema_is_the_frozen_contract(): void
    {
        // The decoder validates against a copy shipped with the server; it must be the contract, byte for byte.
        $this->assertSame(
            hash_file('sha256', base_path('../docs/contracts/sale.schema.json')),
            hash_file('sha256', resource_path('contracts/sale.v1.schema.json')),
        );
    }

    public function test_TXN_1_envelope_mismatch_goes_to_review(): void
    {
        $this->addEpoch($this->acme, $this->device, 2);

        foreach (['device_sequence' => 1, 'install_epoch' => 2, 'schema_version' => 2, 'doc_id' => (string) Str::uuid7()] as $field => $value) {
            // The clear-text copy differs from the signed document. Posting order follows the
            // clear-text sequence, so the signed sequence is the one that differs here.
            $sale = $this->aSale($field === 'device_sequence' ? 7 : 1);
            $item = $this->item($this->device, $sale, clearText: [$field => $value]);

            $response = $this->send($this->device, [$item])->assertOk();

            if ($field === 'install_epoch') {
                // The signature is checked against the clear-text epoch's key, so a changed epoch cannot verify.
                $response->assertJsonPath('results.0.status', 'rejected_signature');

                continue;
            }

            $response->assertJsonPath('results.0.status', 'acknowledged');
            $posting = $this->postingOf($item['doc_id']);
            $this->assertSame('review', $posting->status, $field);
            $this->assertSame('ENVELOPE_MISMATCH', $posting->review_reason, $field);
        }

        $this->assertSame(0, $this->fixture()->table('documents')->count());
    }

    public function test_TXN_1_occurred_at_with_any_rfc3339_offset_posts_at_that_instant(): void
    {
        $sale = array_replace($this->aSale(1), ['occurred_at' => '2026-12-10T14:32:05.25+20:00']);

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame(
            '2026-12-09 18:32:05.25+00',
            $this->fixture()->selectOne("select (occurred_at at time zone 'UTC')::text || '+00' as t from documents")->t,
        );
    }

    public function test_TXN_1_limits_at_their_edges_post(): void
    {
        $line = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 1_000_000, [
            'pack_units' => 1_000_000,
            'pack_mrp_paisa' => 1_000_000_000_000,
            'line_amount_paisa' => 1_000_000_000_000,
            'batch' => ['number' => 'L1', 'expiry' => '2100-12-31'],
        ]);
        $sale = $this->sale($this->device, 1, array_fill(0, 500, $line), [
            'occurred_at' => '2000-01-01T00:00:00+23:59',
            'business_date' => '2100-12-31',
        ], [
            // 20 tenders that add up to the total, so no TENDER_MISMATCH (Q-068).
            'tenders' => [...array_fill(0, 19, ['method' => 'cash', 'amount_paisa' => 1]), ['method' => 'cash', 'amount_paisa' => 1_000_000_000_000 - 19]],
            'cash_rounding_paisa' => -1_000_000_000_000,
            'total_paisa' => 1_000_000_000_000,
        ]);
        foreach ($sale['body']['lines'] as $i => $l) {
            $sale['body']['lines'][$i]['line_id'] = (string) Str::uuid7();
        }
        // One tender at the 10^12 maximum, on a bill of that total (Q-068).
        $other = $this->makeProduct('Edge tender');
        $this->activateProduct($this->acme, $other);
        $maxTender = $this->sale($this->device, 2, [$this->saleLine($other['product_id'], $other['pack_id'], 1, ['line_amount_paisa' => 1_000_000_000_000])], body: [
            'tenders' => [['method' => 'cash', 'amount_paisa' => 1_000_000_000_000]],
        ]);

        $this->send($this->device, [$this->item($this->device, $sale), $this->item($this->device, $maxTender)])->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($maxTender['doc_id'])->status);
        $this->assertSame(-500_000_000, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_1_posting_failing_five_times_goes_to_review_and_later_documents_post(): void
    {
        $this->failWritesOn('stock_movements', 'NEW.quantity_base_units = -7');
        Log::spy();

        try {
            $failing = $this->aSale(1, 7);
            $later = $this->aSale(2, 1);
            $this->send($this->device, [$this->item($this->device, $failing), $this->item($this->device, $later)])->assertOk();

            foreach (range(1, 4) as $attempt) {
                $posting = $this->postingOf($failing['doc_id']);
                $this->assertSame(['pending', $attempt], [$posting->status, $posting->attempts]);
                $this->assertSame('pending', $this->postingOf($later['doc_id'])->status, 'order is kept while retrying');
                $this->artisan('inbox:sweep')->assertSuccessful();
            }

            $posting = $this->postingOf($failing['doc_id']);
            $this->assertSame(['review', 'POSTING_FAILED', 5], [$posting->status, $posting->review_reason, $posting->attempts]);
            $this->assertNull($this->documentOf($failing['doc_id']));
            $this->assertSame('posted', $this->postingOf($later['doc_id'])->status);
            $this->assertSame(-1, $this->balance($this->acme, $this->product['product_id']));
            $postingFailed = 0;
            Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context = []) use (&$postingFailed, $posting) {
                if (str_contains($message, 'POSTING_FAILED')) {
                    $postingFailed++;
                    $this->assertSame($posting->inbox_id, $context['inbox_id']);
                }

                return true;
            });
            $this->assertSame(1, $postingFailed);
        } finally {
            $this->stopFailingWrites();
        }
    }

    public function test_TXN_1_temporary_posting_failures_retry_without_counting(): void
    {
        $failures = [
            'deadlock' => "RAISE EXCEPTION 'injected failure' USING ERRCODE = '40P01'",
            'serialisation failure' => "RAISE EXCEPTION 'injected failure' USING ERRCODE = '40001'",
            'connection error (SQLSTATE class 08)' => "RAISE EXCEPTION 'injected failure' USING ERRCODE = '08006'",
            'lost connection message' => "RAISE EXCEPTION 'server closed the connection unexpectedly'",
            // A real dropped connection: the posting session's own backend is terminated mid-posting.
            'connection terminated' => 'PERFORM pg_terminate_backend(pg_backend_pid())',
        ];

        $sequence = 0;
        foreach ($failures as $name => $failure) {
            $this->failWritesOn('stock_movements', 'true', raise: $failure);

            try {
                $sale = $this->aSale(++$sequence, 3);
                $this->sendSale($this->device, $sale)->assertOk();

                foreach (range(1, 7) as $_) {
                    $this->artisan('inbox:sweep')->assertSuccessful();
                }

                $posting = $this->postingOf($sale['doc_id']);
                $this->assertSame(['pending', 0], [$posting->status, $posting->attempts], $name);
            } finally {
                $this->stopFailingWrites();
            }

            $this->artisan('inbox:sweep')->assertSuccessful();
            $posting = $this->postingOf($sale['doc_id']);
            $this->assertSame(['posted', 1], [$posting->status, $posting->attempts], $name);
        }
    }

    public function test_TXN_1_document_resolved_from_review_posts_out_of_order(): void
    {
        $broken = array_replace_recursive($this->aSale(1, 4), ['body' => ['total_paisa' => -1]]);
        $later = $this->aSale(2, 1);
        $this->send($this->device, [$this->item($this->device, $broken), $this->item($this->device, $later)])->assertOk();
        $this->assertSame('review', $this->postingOf($broken['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($later['doc_id'])->status);

        // Review resolution is not built yet; a resolved document returns to pending and posts late.
        $this->failWritesOn('stock_movements', 'NEW.quantity_base_units = -9');
        try {
            $failing = $this->aSale(3, 9);
            $this->sendSale($this->device, $failing)->assertOk();
            foreach (range(1, 4) as $_) {
                $this->artisan('inbox:sweep')->assertSuccessful();
            }
            $this->assertSame('POSTING_FAILED', $this->postingOf($failing['doc_id'])->review_reason);
        } finally {
            $this->stopFailingWrites();
        }

        $this->fixture()->update(
            "update document_postings set status = 'pending', review_reason = null where inbox_id = ?",
            [$this->postingOf($failing['doc_id'])->inbox_id],
        );
        $this->sendSale($this->device, $this->aSale(4, 1))->assertOk();

        $this->assertSame('posted', $this->postingOf($failing['doc_id'])->status);
        $this->assertSame([2, 3, 4], $this->postingOrder());
        $this->assertSame(-11, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_1_document_under_review_does_not_block_later_documents(): void
    {
        $first = $this->aSale(1);
        $broken = array_replace_recursive($this->aSale(2), ['body' => ['lines' => [['quantity_base_units' => 0]]]]);
        $third = $this->aSale(3);

        $this->send($this->device, array_map(fn ($d) => $this->item($this->device, $d), [$first, $broken, $third]))->assertOk();

        $this->assertSame('posted', $this->postingOf($first['doc_id'])->status);
        $this->assertSame('review', $this->postingOf($broken['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($third['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($third['doc_id']));
        // Nothing in sale schema_version 1 depends on another document, so nothing is held (Q-034).
        $this->assertSame(0, $this->fixture()->table('document_postings')->where('status', 'held')->count());
        $this->assertSame(-2, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_1_unknown_product_posts_against_suspense_product_with_flag(): void
    {
        $known = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 2);
        $unknown = $this->saleLine(999_999, 888_888, 3);
        $provisional = $this->saleLine(0, 0, 4, ['item' => ['kind' => 'provisional', 'client_uuid' => (string) Str::uuid7(), 'name' => 'Herbal syrup']]);
        $sale = $this->sale($this->device, 1, [$known, $unknown, $provisional]);

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status);
        // The provisional line's own flags (CAT-3, slice 18) are tested in Catalog\ProvisionalPostingTest.
        $flags = $this->fixture()->select("select line_id, code, details from document_flags where code not in ('NO_COST', 'PROVISIONAL_ITEM', 'PROVISIONAL_NAME_ONLY') order by id");
        $this->assertCount(1, $flags);
        $this->assertSame([$unknown['line_id'], 'UNKNOWN_PRODUCT'], [$flags[0]->line_id, $flags[0]->code]);
        $this->assertSame(['product_id' => 999_999], json_decode($flags[0]->details, true));
        // The suspense product has no cost: both of its lines post with NO_COST, the known product's does not (Q-101, Q-103).
        $noCost = array_map(fn ($r) => $r->line_id, $this->fixture()->select("select line_id from document_flags where code = 'NO_COST' order by line_id"));
        $expectedNoCost = [$unknown['line_id'], $provisional['line_id']];
        sort($expectedNoCost);
        $this->assertSame($expectedNoCost, $noCost);

        $suspense = $this->suspenseProductId();
        $movements = $this->fixture()->select('select product_id, quantity_base_units, source_line_id from stock_movements order by id');
        $this->assertEquals([
            (object) ['product_id' => $this->product['product_id'], 'quantity_base_units' => -2, 'source_line_id' => $known['line_id']],
            (object) ['product_id' => $suspense, 'quantity_base_units' => -3, 'source_line_id' => $unknown['line_id']],
            // A provisional item moves against the suspense product (Q-038).
            (object) ['product_id' => $suspense, 'quantity_base_units' => -4, 'source_line_id' => $provisional['line_id']],
        ], $movements);
        $this->assertSame(-7, $this->balance($this->acme, $suspense));
    }

    public function test_TXN_1_unknown_customer_posts_with_flag(): void
    {
        $known = $this->makeCustomer($this->acme);
        $lines = [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)];

        $withKnown = $this->sale($this->device, 1, $lines, body: ['customer' => ['kind' => 'existing', 'customer_id' => $known]]);
        $withUnknown = $this->sale($this->device, 2, $lines, body: ['customer' => ['kind' => 'existing', 'customer_id' => 424242]]);
        $withNew = $this->sale($this->device, 3, $lines, body: ['customer' => ['kind' => 'new', 'client_uuid' => (string) Str::uuid7(), 'name' => 'Ayesha', 'phone' => '03001234567']]);

        $this->send($this->device, array_map(fn ($d) => $this->item($this->device, $d), [$withKnown, $withUnknown, $withNew]))->assertOk();

        $this->assertSame('posted', $this->postingOf($withKnown['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($withNew['doc_id'])->status);
        $this->assertSame('posted_flagged', $this->postingOf($withUnknown['doc_id'])->status);
        $this->assertSame(['UNKNOWN_CUSTOMER'], $this->flagsOf($withUnknown['doc_id']));

        $suspense = $this->fixture()->selectOne('select id from customers where tenant_id = ? and is_suspense', [$this->acme['tenant_id']])->id;
        $details = json_decode($this->fixture()->selectOne('select details from document_flags')->details, true);
        $this->assertSame(['customer_id' => 424242, 'suspense_customer_id' => $suspense], $details);
    }

    public function test_TXN_1_suspense_customer_created_on_first_unknown_customer(): void
    {
        $suspenseCount = fn (array $tenant) => $this->fixture()->selectOne(
            'select count(*) as n from customers where tenant_id = ? and is_suspense', [$tenant['tenant_id']],
        )->n;
        $unknownCustomer = fn (array $device, int $sequence) => $this->sale($device, $sequence,
            [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)],
            body: ['customer' => ['kind' => 'existing', 'customer_id' => 424242]]);
        $flaggedSuspense = fn (array $sale) => json_decode($this->fixture()->selectOne(
            "select f.details from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? and f.code = 'UNKNOWN_CUSTOMER'", [$sale['doc_id']],
        )->details)->suspense_customer_id;

        // A tenant starts without one; the first unknown customer creates it, with the document's legal entity and branch.
        $this->assertSame(0, $suspenseCount($this->acme));
        $first = $unknownCustomer($this->device, 1);
        $this->sendSale($this->device, $first)->assertOk();
        $this->assertSame('posted_flagged', $this->postingOf($first['doc_id'])->status);

        $created = $this->fixture()->selectOne('select * from customers where tenant_id = ? and is_suspense', [$this->acme['tenant_id']]);
        $this->assertSame($created->id, $flaggedSuspense($first));
        $this->assertSame(
            [$this->acme['legal_entity_id'], $this->acme['branch_id'], 0],
            [$created->legal_entity_id, $created->branch_id, $created->credit_limit_paisa],
        );

        // Later postings reuse it.
        $second = $unknownCustomer($this->device, 2);
        $this->sendSale($this->device, $second)->assertOk();
        $this->assertSame($created->id, $flaggedSuspense($second));
        $this->assertSame(1, $suspenseCount($this->acme));

        // Two postings in another tenant run at the same time on separate connections and create exactly one.
        $globex = $this->makeTenant('globex');
        $deviceA = $this->makeDevice($globex, 'G1');
        $deviceB = $this->makeDevice($globex, 'G2');
        $saleA = $unknownCustomer($deviceA, 1);
        $saleB = $unknownCustomer($deviceB, 1);
        Queue::fake();
        $this->sendSale($deviceA, $saleA)->assertOk();
        $this->sendSale($deviceB, $saleB)->assertOk();

        // Each posting holds its transaction open after creating the customer, so the other's insert overlaps it;
        // for less than the 2-second lock timeout (STK-9, Q-196).
        $this->fixture()->unprepared(<<<'SQL'
            CREATE FUNCTION test_slow_flag() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN PERFORM pg_sleep(0.5); RETURN NEW; END $$;
            CREATE TRIGGER test_slow_flag BEFORE INSERT ON document_flags FOR EACH ROW EXECUTE FUNCTION test_slow_flag();
        SQL);

        try {
            DB::disconnect('pgsql');
            DB::disconnect('pgsql_fixture');
            $pid = pcntl_fork();

            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('pgsql_fixture');
                app(DeviceStreamPoster::class)->run($globex['tenant_id'], $deviceA['device_id'], 1);
                posix_kill(posix_getpid(), SIGKILL);
            }

            // Both start together; each sleeps after its insert, so the other's insert lands while it is open.
            app(DeviceStreamPoster::class)->run($globex['tenant_id'], $deviceB['device_id'], 1);
            pcntl_waitpid($pid, $status);
        } finally {
            $this->fixture()->unprepared('DROP TRIGGER test_slow_flag ON document_flags; DROP FUNCTION test_slow_flag();');
        }

        $this->assertSame('posted_flagged', $this->postingOf($saleA['doc_id'])->status);
        $this->assertSame('posted_flagged', $this->postingOf($saleB['doc_id'])->status);
        $this->assertSame(1, $suspenseCount($globex));
        $this->assertSame($flaggedSuspense($saleA), $flaggedSuspense($saleB));
        $this->assertNotSame($created->id, $flaggedSuspense($saleA));
        $this->assertSame(1, $suspenseCount($this->acme));
    }

    public function test_TXN_1_device_documents_post_in_sequence_order(): void
    {
        $s1 = $this->aSale(1);
        $s2 = $this->aSale(2);
        $s3 = $this->aSale(3);

        $this->sendSale($this->device, $s3)->assertOk();
        $this->assertSame('pending', $this->postingOf($s3['doc_id'])->status);

        $this->sendSale($this->device, $s1)->assertOk();
        $this->assertSame('posted', $this->postingOf($s1['doc_id'])->status);
        $this->assertSame('pending', $this->postingOf($s3['doc_id'])->status);

        $this->sendSale($this->device, $s2)->assertOk();

        $this->assertSame([1, 2, 3], $this->postingOrder());
        foreach ([$s1, $s2, $s3] as $sale) {
            $this->assertSame([], $this->flagsOf($sale['doc_id']));
        }
    }

    public function test_TXN_1_sequence_order_is_per_install_epoch(): void
    {
        $epoch2 = $this->addEpoch($this->acme, $this->device, 2);

        // Epoch 2 restarts at sequence 1 and does not wait for epoch 1's missing sequence 1.
        $this->sendSale($this->device, $this->aSale(2))->assertOk();
        $e2s1 = $this->aSale(1, device: $epoch2);
        $this->sendSale($epoch2, $e2s1)->assertOk();

        $this->assertSame('posted', $this->postingOf($e2s1['doc_id'])->status);
        $this->assertSame(1, $this->fixture()->table('documents')->count());
    }

    public function test_TXN_1_gap_waits_until_timeout_then_posts_with_sequence_gap_flag(): void
    {
        config()->set('sync.sequence_gap_timeout_seconds', 600);
        $this->sendSale($this->device, $this->aSale(1))->assertOk();
        $s4 = $this->aSale(4);
        $s5 = $this->aSale(5);
        $this->send($this->device, [$this->item($this->device, $s4), $this->item($this->device, $s5)])->assertOk();

        $this->travel(9)->minutes();
        $this->artisan('inbox:sweep')->assertSuccessful();
        $this->assertSame('pending', $this->postingOf($s4['doc_id'])->status);

        $this->travel(2)->minutes();
        $this->artisan('inbox:sweep')->assertSuccessful();

        $this->assertSame('posted_flagged', $this->postingOf($s4['doc_id'])->status);
        $this->assertSame(['SEQUENCE_GAP'], $this->flagsOf($s4['doc_id']));
        $this->assertEquals(['missing_from' => 2, 'missing_to' => 3], json_decode($this->fixture()->selectOne('select details from document_flags')->details, true));
        $this->assertSame('posted', $this->postingOf($s5['doc_id'])->status);
        $this->assertSame([1, 4, 5], $this->postingOrder());
    }

    public function test_TXN_1_document_filling_a_gap_late_still_posts(): void
    {
        config()->set('sync.sequence_gap_timeout_seconds', 600);
        $this->sendSale($this->device, $this->aSale(2))->assertOk();
        $this->travel(11)->minutes();
        $this->artisan('inbox:sweep')->assertSuccessful();

        $late = $this->aSale(1);
        $this->sendSale($this->device, $late)->assertOk();

        $this->assertSame('posted', $this->postingOf($late['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($late['doc_id']));
        $this->assertSame([2, 1], $this->postingOrder());
        $this->assertSame(-2, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_1_sweeper_requeues_unposted_inbox_rows(): void
    {
        // Stage 1 stores and acknowledges, but the queued job is lost (Redis is not the source of truth).
        Queue::fake();
        $s1 = $this->aSale(1, 2);
        $s2 = $this->aSale(2, 3);
        $this->send($this->device, [$this->item($this->device, $s1), $this->item($this->device, $s2)])->assertOk();
        $this->assertSame('pending', $this->postingOf($s1['doc_id'])->status);
        $this->assertSame(0, $this->fixture()->table('documents')->count());

        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstances();

        $this->artisan('inbox:sweep')->assertSuccessful();

        $this->assertSame('posted', $this->postingOf($s1['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($s2['doc_id'])->status);
        $this->assertSame(-5, $this->balance($this->acme, $this->product['product_id']));

        // A second sweep finds nothing to do.
        $this->artisan('inbox:sweep')->assertSuccessful();
        $this->assertSame(2, $this->fixture()->table('documents')->count());
    }

    public function test_TXN_5_document_movements_flags_and_balances_commit_together(): void
    {
        $sale = $this->sale($this->device, 1, [
            $this->saleLine($this->product['product_id'], $this->product['pack_id'], 2),
            $this->saleLine(777_777, 1, 1),
        ]);

        $this->sendSale($this->device, $sale)->assertOk();

        $document = $this->documentOf($sale['doc_id']);
        $posting = $this->postingOf($sale['doc_id']);
        $this->assertSame('posted_flagged', $posting->status);
        $this->assertSame(1, $posting->attempts);
        $this->assertNotNull($posting->posted_at);
        $this->assertSame(['sale', 'device', $posting->inbox_id, '2026-12-10'], [$document->doc_type, $document->source, $document->inbox_id, $document->business_date]);
        $this->assertSame($document->posted_at, $posting->posted_at);

        $tx = $this->fixture()->select(
            'select xmin::text as x from documents union all select xmin::text from stock_movements
             union all select xmin::text from document_flags union all select xmin::text from stock_balances
             union all select xmin::text from document_postings'
        );
        $this->assertCount(1, array_unique(array_column($tx, 'x')), 'all rows written by one transaction');
        $this->assertSame(2, $this->fixture()->table('stock_movements')->where('document_id', $document->id)->count());
    }

    public function test_TXN_5_failure_mid_posting_rolls_back_everything(): void
    {
        $this->failWritesOn('stock_balances', 'true');

        try {
            $sale = $this->aSale(1, 2);
            $this->sendSale($this->device, $sale)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');

            $posting = $this->postingOf($sale['doc_id']);
            $this->assertSame('pending', $posting->status);
            $this->assertSame(1, $posting->attempts);
            foreach (['documents', 'stock_movements', 'document_flags', 'stock_balances'] as $table) {
                $this->assertSame(0, $this->fixture()->table($table)->count(), $table);
            }
        } finally {
            $this->stopFailingWrites();
        }

        // Once the fault is gone, the sweeper posts it.
        $this->artisan('inbox:sweep')->assertSuccessful();
        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame(2, $this->postingOf($sale['doc_id'])->attempts);
        $this->assertSame(-2, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_5_each_document_posts_in_its_own_transaction(): void
    {
        $this->failWritesOn('stock_movements', 'NEW.quantity_base_units = -7');

        try {
            $ok = $this->aSale(1, 2);
            $failing = $this->aSale(2, 7);
            $after = $this->aSale(3, 1);
            $this->send($this->device, array_map(fn ($d) => $this->item($this->device, $d), [$ok, $failing, $after]))->assertOk();

            $this->assertSame('posted', $this->postingOf($ok['doc_id'])->status);
            $this->assertSame('pending', $this->postingOf($failing['doc_id'])->status);
            // Order is kept: the next document waits for the failed one to be retried.
            $this->assertSame('pending', $this->postingOf($after['doc_id'])->status);
            $this->assertSame(-2, $this->balance($this->acme, $this->product['product_id']));
            $this->assertSame(1, $this->fixture()->table('documents')->count());
        } finally {
            $this->stopFailingWrites();
        }
    }

    public function test_TXN_5_posting_job_dispatched_only_after_stage_1_commits(): void
    {
        $seen = [];
        Queue::before(function () use (&$seen) {
            // A separate connection sees only committed rows.
            $seen[] = $this->fixture()->table('inbox')->count();
        });

        $this->sendSale($this->device, $this->aSale(1))->assertOk();

        $this->assertSame([1], $seen);
        $this->assertSame(1, $this->fixture()->table('documents')->count());
    }

    /** Makes writes to a table fail inside the posting transaction when the condition holds, with the given PL/pgSQL statement. */
    private function failWritesOn(string $table, string $condition, string $raise = "RAISE EXCEPTION 'injected failure'"): void
    {
        $this->failingTable = $table;
        $this->fixture()->unprepared(<<<SQL
            CREATE FUNCTION test_fail_write() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$condition} THEN {$raise}; END IF;
                RETURN NEW;
            END \$\$;
            CREATE TRIGGER test_fail_write BEFORE INSERT OR UPDATE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION test_fail_write();
        SQL);
    }

    private string $failingTable = 'stock_balances';

    private function stopFailingWrites(): void
    {
        $this->fixture()->unprepared("DROP TRIGGER IF EXISTS test_fail_write ON {$this->failingTable}; DROP FUNCTION IF EXISTS test_fail_write();");
    }
}

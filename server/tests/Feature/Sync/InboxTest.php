<?php

namespace Tests\Feature\Sync;

use App\Modules\Sync\Inbox;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/** Stage 1: signature check, inbox storage and acknowledgement (TXN-1, TXN-2; envelope.md sections 3-5). */
class InboxTest extends TestCase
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

    private function aSale(int $sequence = 1, int $quantity = 2): array
    {
        return $this->sale($this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $quantity)]);
    }

    private function inboxCount(): int
    {
        return $this->fixture()->table('inbox')->count();
    }

    public function test_TXN_1_signed_document_is_stored_with_exact_bytes_and_acknowledged(): void
    {
        Queue::fake();
        $sale = $this->aSale();
        $bytes = $this->bytesOf($sale);

        $response = $this->send($this->device, [$this->item($this->device, $sale, $bytes)]);

        $response->assertOk()
            ->assertJsonPath('server_epoch', 1)
            ->assertJsonPath('results.0.doc_id', $sale['doc_id'])
            ->assertJsonPath('results.0.status', 'acknowledged')
            ->assertJsonPath('results.0.ack.doc_id', $sale['doc_id'])
            ->assertJsonPath('results.0.ack.sha256', hash('sha256', $bytes))
            ->assertJsonPath('results.0.ack.server_epoch', 1);
        $this->assertNotNull($response->json('server_time'));
        $this->assertNotNull($response->json('results.0.ack.received_at'));

        $row = $this->fixture()->selectOne(
            "select id, tenant_id, branch_id, device_id, doc_id, doc_type, schema_version, install_epoch, device_sequence,
                    encode(raw_bytes, 'hex') as raw, encode(sha256, 'hex') as sha, length(signature) as siglen
             from inbox"
        );
        $this->assertSame($response->json('results.0.ack.inbox_id'), $row->id);
        $this->assertSame($bytes, hex2bin($row->raw));
        $this->assertSame(hash('sha256', $bytes), $row->sha);
        $this->assertSame(64, $row->siglen);
        $this->assertSame($this->acme['tenant_id'], $row->tenant_id);
        $this->assertSame($this->device['device_id'], $row->device_id);
        $this->assertSame([$sale['doc_id'], 'sale', 1, 1, 1], [$row->doc_id, $row->doc_type, $row->schema_version, $row->install_epoch, $row->device_sequence]);

        $this->assertSame('pending', $this->postingOf($sale['doc_id'])->status);
    }

    public function test_TXN_1_bad_signature_is_rejected_and_not_stored(): void
    {
        $sale = $this->aSale();
        $bytes = $this->bytesOf($sale);
        $tampered = str_replace('"quantity_base_units":2', '"quantity_base_units":9', $bytes);
        $this->assertNotSame($bytes, $tampered);

        $signedOriginal = self::b64url(sodium_crypto_sign_detached($bytes, $this->device['secret_key']));
        $response = $this->send($this->device, [$this->item($this->device, $sale, $tampered, signature: $signedOriginal)]);

        $response->assertOk()
            ->assertJsonPath('results.0.status', 'rejected_signature')
            ->assertJsonMissingPath('results.0.ack');
        $this->assertSame(0, $this->inboxCount());
    }

    public function test_TXN_1_missing_or_malformed_signature_is_rejected(): void
    {
        $sale = $this->aSale();

        foreach ([self::b64url('short'), self::b64url(str_repeat("\0", 64)), self::b64url(str_repeat('x', 65))] as $signature) {
            $this->send($this->device, [$this->item($this->device, $sale, signature: $signature)])
                ->assertOk()
                ->assertJsonPath('results.0.status', 'rejected_signature');
        }

        // A missing or empty signature is a malformed item: rejected on its own (Q-041).
        foreach ([null, ''] as $signature) {
            $item = $this->item($this->device, $sale);
            if ($signature === null) {
                unset($item['signature']);
            } else {
                $item['signature'] = $signature;
            }
            $this->send($this->device, [$item])
                ->assertOk()
                ->assertJsonPath('results.0.doc_id', $sale['doc_id'])
                ->assertJsonPath('results.0.status', 'rejected_malformed')
                ->assertJsonMissingPath('results.0.ack');
        }

        $this->assertSame(0, $this->inboxCount());
    }

    public function test_TXN_1_malformed_item_is_rejected_alone(): void
    {
        Queue::fake();
        $good1 = $this->aSale(1);
        $good2 = $this->aSale(2);
        $base = $this->item($this->device, $this->aSale(3));

        $malformed = [
            'schema_version above the maximum' => array_replace($base, ['schema_version' => 2147483648]),
            'install_epoch above the maximum' => array_replace($base, ['install_epoch' => 2147483648]),
            'bytes not valid base64url' => array_replace($base, ['bytes' => 'abcde']),
            'signature not valid base64url' => array_replace($base, ['signature' => 'abcde']),
            'unknown field' => $base + ['extra' => 1],
            'integer beyond 64 bits' => null,
        ];

        foreach ($malformed as $name => $item) {
            $items = [$this->item($this->device, $good1), $item ?? $base, $this->item($this->device, $good2)];
            $body = json_encode(['documents' => $items]);
            if ($item === null) {
                $body = str_replace('"device_sequence":3', '"device_sequence":99999999999999999999', $body);
            }

            $response = $this->rawPost($body);

            $response->assertOk();
            $this->assertSame('rejected_malformed', $response->json('results.1.status'), $name);
            $this->assertSame($base['doc_id'], $response->json('results.1.doc_id'), $name);
            $this->assertContains($response->json('results.0.status'), ['acknowledged', 'duplicate'], $name);
            $this->assertContains($response->json('results.2.status'), ['acknowledged', 'duplicate'], $name);
        }

        // A malformed item with no usable doc_id is echoed as null (Q-045).
        $this->send($this->device, [['doc_id' => 'not-a-uuid'], (object) []])
            ->assertOk()
            ->assertJsonPath('results.0.doc_id', null)
            ->assertJsonPath('results.0.status', 'rejected_malformed')
            ->assertJsonPath('results.1.doc_id', null)
            ->assertJsonPath('results.1.status', 'rejected_malformed');

        $this->assertSame(2, $this->inboxCount());
    }

    /** Sends a body exactly as given, with the device token. */
    private function rawPost(string $body): TestResponse
    {
        return $this->call('POST', '/api/v1/sync/documents', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->device['token'],
        ], $body);
    }

    public function test_TXN_1_invalid_batch_shape_fails_whole_request(): void
    {
        $item = $this->item($this->device, $this->aSale(1));
        $bodies = [
            'not JSON' => '{"documents": [',
            'no documents' => '{}',
            'documents not an array' => json_encode(['documents' => $item]),
            'empty batch' => json_encode(['documents' => []]),
            'an item that is not an object' => json_encode(['documents' => [$item, 'text']]),
            'more than the maximum' => json_encode(['documents' => array_fill(0, 101, $item)]),
            'unknown top-level field' => json_encode(['documents' => [$item], 'extra' => true]),
        ];

        foreach ($bodies as $name => $body) {
            $this->rawPost($body)
                ->assertStatus(400)
                ->assertJsonPath('error', 'bad_request')
                ->assertJsonPath('server_epoch', 1);
        }

        $this->assertSame(0, $this->inboxCount());
        $this->send($this->device, array_fill(0, 100, $item))->assertOk();
    }

    public function test_TXN_1_signature_by_another_device_key_is_rejected(): void
    {
        $other = $this->makeDevice($this->acme, 'W2');
        $sale = $this->aSale();
        $bytes = $this->bytesOf($sale);
        $signedByOther = self::b64url(sodium_crypto_sign_detached($bytes, $other['secret_key']));

        $this->send($this->device, [$this->item($this->device, $sale, $bytes, signature: $signedByOther)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'rejected_signature');

        // An epoch the device never registered has no key, so nothing can verify.
        $unknownEpoch = $this->sale($this->device, 1, $sale['body']['lines'], ['install_epoch' => 9]);
        $this->send($this->device, [$this->item($this->device, $unknownEpoch)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'rejected_signature');

        $this->assertSame(0, $this->inboxCount());
    }

    public function test_TXN_1_document_signed_under_earlier_epoch_still_verifies(): void
    {
        Queue::fake();
        $epoch1 = $this->device;
        $epoch2 = $this->addEpoch($this->acme, $this->device, 2);

        // A restore re-send: an epoch-1 document arrives with the epoch-2 token (SYN-5).
        $old = $this->aSale(1);
        $this->send($epoch2, [$this->item($epoch1, $old)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged');

        // Epoch 2's key does not verify an epoch-1 document.
        $forged = $this->sale($epoch1, 2, $old['body']['lines']);
        $bytes = $this->bytesOf($forged);
        $this->send($epoch2, [$this->item($epoch1, $forged, $bytes, signature: self::b64url(sodium_crypto_sign_detached($bytes, $epoch2['secret_key'])))])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'rejected_signature');
    }

    public function test_TXN_1_rejected_document_does_not_block_rest_of_batch(): void
    {
        Queue::fake();
        $good1 = $this->aSale(1);
        $bad = $this->aSale(2);
        $good2 = $this->aSale(3);

        $response = $this->send($this->device, [
            $this->item($this->device, $good1),
            $this->item($this->device, $bad, signature: self::b64url(str_repeat("\1", 64))),
            $this->item($this->device, $good2),
        ]);

        $response->assertOk();
        $this->assertSame(['acknowledged', 'rejected_signature', 'acknowledged'], array_column($response->json('results'), 'status'));
        $this->assertSame([$good1['doc_id'], $bad['doc_id'], $good2['doc_id']], array_column($response->json('results'), 'doc_id'));
        $this->assertSame(2, $this->inboxCount());
    }

    public function test_TXN_1_undecodable_bytes_are_acknowledged_and_go_to_review(): void
    {
        $docId = (string) Str::uuid7();

        foreach (["\xff\xfe not json", '{"doc_id": "'.$docId.'", trailing', '[1, 2, 3]'] as $i => $bytes) {
            $id = $i === 0 ? $docId : (string) Str::uuid7();
            $item = $this->item($this->device, ['doc_id' => $id, 'device_sequence' => $i + 1], $bytes);

            $this->send($this->device, [$item])
                ->assertOk()
                ->assertJsonPath('results.0.status', 'acknowledged')
                ->assertJsonPath('results.0.ack.sha256', hash('sha256', $bytes));

            $posting = $this->postingOf($id);
            $this->assertSame('review', $posting->status);
            $this->assertSame('UNDECODABLE', $posting->review_reason);
            $this->assertNull($this->documentOf($id));
        }
    }

    public function test_TXN_2_same_id_and_hash_returns_original_acknowledgement(): void
    {
        $sale = $this->aSale();
        $item = $this->item($this->device, $sale);

        $first = $this->send($this->device, [$item])->assertOk();
        $this->travel(5)->minutes();
        $second = $this->send($this->device, [$item])->assertOk();

        $this->assertSame('acknowledged', $first->json('results.0.status'));
        $this->assertSame('duplicate', $second->json('results.0.status'));
        $this->assertSame($first->json('results.0.ack'), $second->json('results.0.ack'));
        $this->assertSame(1, $this->inboxCount());
        $this->assertSame(0, $this->fixture()->table('sync_conflicts')->count());
    }

    public function test_TXN_2_same_id_different_hash_is_logged_conflict_and_original_unchanged(): void
    {
        $sale = $this->aSale(1, 2);
        $original = $this->bytesOf($sale);
        $this->send($this->device, [$this->item($this->device, $sale, $original)])->assertOk();

        $changed = $sale;
        $changed['body']['lines'][0]['quantity_base_units'] = 5;
        $changedBytes = $this->bytesOf($changed);

        $this->send($this->device, [$this->item($this->device, $changed, $changedBytes)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonMissingPath('results.0.ack');

        $conflict = $this->fixture()->selectOne(
            "select tenant_id, device_id, doc_id, encode(existing_sha256, 'hex') as existing, encode(new_sha256, 'hex') as new,
                    encode(new_raw_bytes, 'hex') as raw from sync_conflicts"
        );
        $this->assertSame([$this->acme['tenant_id'], $this->device['device_id'], $sale['doc_id']], [$conflict->tenant_id, $conflict->device_id, $conflict->doc_id]);
        $this->assertSame(hash('sha256', $original), $conflict->existing);
        $this->assertSame(hash('sha256', $changedBytes), $conflict->new);
        $this->assertSame($changedBytes, hex2bin($conflict->raw));

        $this->assertSame(1, $this->inboxCount());
        $this->assertSame($original, hex2bin($this->fixture()->selectOne("select encode(raw_bytes, 'hex') as r from inbox")->r));
        $this->assertSame(-2, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_2_hash_is_sha256_of_exact_bytes_without_normalisation(): void
    {
        Queue::fake();
        $sale = $this->aSale();
        $compact = $this->bytesOf($sale);
        $pretty = json_encode($sale, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $this->assertNotSame($compact, $pretty);

        $first = $this->send($this->device, [$this->item($this->device, $sale, $compact)])->assertOk();
        $this->assertSame(hash('sha256', $compact), $first->json('results.0.ack.sha256'));

        // The same document serialised differently is different bytes: a conflict, not a duplicate.
        $this->send($this->device, [$this->item($this->device, $sale, $pretty)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict');
        $this->assertSame(
            hash('sha256', $pretty),
            $this->fixture()->selectOne("select encode(new_sha256, 'hex') as h from sync_conflicts")->h,
        );
    }

    public function test_TXN_2_same_doc_id_on_another_device_is_separate_document(): void
    {
        $other = $this->makeDevice($this->acme, 'W2');
        $sale = $this->aSale();

        $this->sendSale($this->device, $sale)->assertJsonPath('results.0.status', 'acknowledged');
        $this->sendSale($other, $sale)->assertJsonPath('results.0.status', 'acknowledged');

        $this->assertSame(2, $this->inboxCount());
        $this->assertSame(0, $this->fixture()->table('sync_conflicts')->count());
        $this->assertSame(-4, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_2_duplicate_moves_stock_only_once(): void
    {
        $sale = $this->aSale(1, 3);
        $item = $this->item($this->device, $sale);

        $this->send($this->device, [$item, $item])->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged')
            ->assertJsonPath('results.1.status', 'duplicate');
        $this->send($this->device, [$item])->assertJsonPath('results.0.status', 'duplicate');
        $this->artisan('inbox:sweep')->assertSuccessful();

        $this->assertSame(1, $this->fixture()->table('documents')->count());
        $this->assertSame(1, $this->fixture()->table('stock_movements')->count());
        $this->assertSame(-3, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_TXN_2_concurrent_submissions_of_one_document_store_one_row(): void
    {
        $sale = $this->aSale();
        $item = $this->item($this->device, $sale);
        $resultFile = tempnam(sys_get_temp_dir(), 'txn2');

        // Connection B: a second app-role session that has stored the document but not committed.
        config()->set('database.connections.pgsql_b', config('database.connections.pgsql'));
        $b = DB::connection('pgsql_b');
        $b->beginTransaction();
        $b->select("select set_config('app.tenant_id', ?, true), set_config('app.user_role', 'device', true)", [(string) $this->acme['tenant_id']]);
        $first = app(Inbox::class)->receive($b, $this->deviceContext(), (object) $item);
        $this->assertSame('acknowledged', $first['status']);

        // The other submission runs in a child process on its own connection and must wait on B.
        DB::disconnect('pgsql');
        DB::disconnect('pgsql_fixture');
        $pid = pcntl_fork();

        if ($pid === 0) {
            DB::purge('pgsql');
            DB::purge('pgsql_fixture');
            Queue::fake();
            $response = $this->send($this->device, [$item]);
            file_put_contents($resultFile, json_encode($response->json()));
            posix_kill(posix_getpid(), SIGKILL);
        }

        usleep(700_000);
        $this->assertSame(0, pcntl_waitpid($pid, $status, WNOHANG), 'the second submission should wait for the first');
        $b->commit();
        pcntl_waitpid($pid, $status);

        $second = json_decode(file_get_contents($resultFile), true);
        unlink($resultFile);

        $this->assertSame('duplicate', $second['results'][0]['status']);
        $this->assertSame($first['ack'], $second['results'][0]['ack']);
        $this->assertSame(1, $this->inboxCount());
        $this->assertSame(0, $this->fixture()->table('sync_conflicts')->count());
    }

    private function deviceContext(): TenantContext
    {
        return new TenantContext(
            tenantId: $this->acme['tenant_id'],
            role: 'device',
            legalEntityId: $this->acme['legal_entity_id'],
            branchId: $this->acme['branch_id'],
            deviceId: $this->device['device_id'],
            installEpoch: 1,
        );
    }

    public function test_TXN_1_inbox_is_insert_only_for_app_role(): void
    {
        $this->sendSale($this->device, $this->aSale())->assertOk();

        foreach (['inbox', 'sync_conflicts'] as $table) {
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
    }
}

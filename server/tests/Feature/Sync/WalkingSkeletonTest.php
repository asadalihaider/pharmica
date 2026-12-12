<?php

namespace Tests\Feature\Sync;

use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Slice 3's walking skeleton, end to end with no UI: a device signs a sale, sends it to
 * the inbox over HTTP, stage 2 posts it, and stock moves (TXN-1, TXN-2, TXN-5, STK-1).
 */
class WalkingSkeletonTest extends TestCase
{
    use SalesFixtures;

    public function test_TXN_1_walking_skeleton_signed_sale_posts_and_moves_stock(): void
    {
        $tenant = $this->makeTenant('acme');
        $device = $this->makeDevice($tenant);
        $panadol = $this->makeProduct('Panadol 500mg', packUnits: 10);
        $this->activateProduct($tenant, $panadol);
        $batch = $this->makeBatch($tenant, $panadol['product_id']);

        // One strip (10 tablets) from a scanned batch.
        $line = $this->saleLine($panadol['product_id'], $panadol['pack_id'], 10, [
            'batch' => ['batch_id' => $batch],
            'batch_source' => 'scanned',
        ]);
        $sale = $this->sale($device, 1, [$line]);
        $bytes = $this->bytesOf($sale);
        $signature = sodium_crypto_sign_detached($bytes, $device['secret_key']);

        $response = $this->withToken($device['token'])->postJson('/api/v1/sync/documents', ['documents' => [[
            'doc_id' => $sale['doc_id'],
            'doc_type' => 'sale',
            'schema_version' => 1,
            'install_epoch' => 1,
            'device_sequence' => 1,
            'bytes' => self::b64url($bytes),
            'signature' => self::b64url($signature),
        ]]]);

        $response->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged')
            ->assertJsonPath('results.0.ack.sha256', hash('sha256', $bytes));

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $document = $this->documentOf($sale['doc_id']);
        $this->assertSame('device', $document->source);

        $movement = $this->fixture()->selectOne('select * from stock_movements');
        $this->assertSame($document->id, $movement->document_id);
        $this->assertSame($panadol['product_id'], $movement->product_id);
        $this->assertSame($batch, $movement->batch_id);
        $this->assertSame('saleable', $movement->stock_state);
        $this->assertSame(-10, $movement->quantity_base_units);
        $this->assertSame($line['line_id'], $movement->source_line_id);
        $this->assertSame(-10, $this->balance($tenant, $panadol['product_id']));
    }
}

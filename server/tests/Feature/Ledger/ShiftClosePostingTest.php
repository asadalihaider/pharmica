<?php

namespace Tests\Feature\Ledger;

use Illuminate\Support\Str;
use Tests\Support\LedgerFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * The device's shift closing is final on the device; the server stores it insert-only as sent
 * and does not recompute it until reconciliation (SYN-6, ACC-2 later; shift_close.schema.json;
 * core-tables.md section 15; Q-064, Q-067).
 */
class ShiftClosePostingTest extends TestCase
{
    use LedgerFixtures, SalesFixtures;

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

    /** Document IDs in the order stage 2 created them, as device sequences. */
    private function postingOrder(): array
    {
        return array_map(fn ($r) => $r->device_sequence, $this->fixture()->select(
            'select i.device_sequence from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id order by d.id'
        ));
    }

    private function closingOf(string $docId): ?object
    {
        return $this->fixture()->selectOne(
            'select s.* from shift_closings s
             join documents d on d.tenant_id = s.tenant_id and d.id = s.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ?',
            [$docId],
        );
    }

    public function test_SYN_6_shift_close_stored_as_sent(): void
    {
        $shift = (string) Str::uuid7();
        $body = [
            'cashier_user_id' => 7,
            'opened_at' => '2026-12-10T08:30:00+05:00',
            'opening_float_paisa' => 500_000,
            'expected_cash_paisa' => 812_345,
            'counted_cash_paisa' => 812_000,
            'variance_paisa' => -345,
            'tender_totals' => [
                ['method' => 'cash', 'amount_paisa' => 334_845],
                ['method' => 'card', 'amount_paisa' => 120_000],
                ['method' => 'udhaar', 'amount_paisa' => 45_000],
                ['method' => 'raast', 'amount_paisa' => 0],
            ],
            'sale_count' => 57,
            'payout_total_paisa' => 22_500,
            'refund_total_paisa' => 0,
        ];
        $close = $this->shiftClose($this->device, 1, $body, ['shift_id' => $shift]);

        $this->send($this->device, [$this->item($this->device, $close)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged');

        $this->assertSame('posted', $this->postingOf($close['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($close['doc_id']));
        $document = $this->documentOf($close['doc_id']);
        $this->assertSame(['shift_close', 'device'], [$document->doc_type, $document->source]);

        $row = $this->closingOf($close['doc_id']);
        $this->assertNotNull($row);
        $this->assertSame(
            [$document->id, $this->device['device_id'], $shift, 7, 500_000, 812_345, 812_000, -345, 57, 22_500, 0],
            [$row->document_id, $row->device_id, $row->shift_id, $row->cashier_user_id, $row->opening_float_paisa, $row->expected_cash_paisa,
                $row->counted_cash_paisa, $row->variance_paisa, $row->sale_count, $row->payout_total_paisa, $row->refund_total_paisa],
        );
        $this->assertEquals($body['tender_totals'], json_decode($row->tender_totals, true), 'tender totals as sent, in the order sent');
        $this->assertSame(
            '2026-12-10 03:30:00+00',
            $this->fixture()->selectOne("select (opened_at at time zone 'UTC')::text || '+00' as t from shift_closings")->t,
        );
        $this->assertSame(
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']],
            [$row->tenant_id, $row->legal_entity_id, $row->branch_id],
        );

        // A closing moves no money and no stock.
        foreach (['tender_entries', 'khata_entries', 'stock_movements', 'posting_facts'] as $table) {
            $this->assertSame(0, $this->fixture()->table($table)->count(), $table);
        }

        // The server copy of the schema is the contract, byte for byte.
        $this->assertSame(
            hash_file('sha256', base_path('../docs/contracts/shift_close.schema.json')),
            hash_file('sha256', resource_path('contracts/shift_close.v1.schema.json')),
        );
    }

    public function test_SYN_6_shift_close_not_recomputed_by_server(): void
    {
        $shift = (string) Str::uuid7();
        $line = fn (int $q) => [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $q)];
        $documents = [
            $this->sale($this->device, 1, $line(3), ['shift_id' => $shift]),
            $this->sale($this->device, 2, $line(4), ['shift_id' => $shift], ['tenders' => [['method' => 'card', 'amount_paisa' => 400, 'reference' => 'C-1']]]),
            $this->payout($this->device, 3, ['amount_paisa' => 150], ['shift_id' => $shift]),
            // Figures that match neither the posted documents nor their own arithmetic.
            $this->shiftClose($this->device, 4, [
                'opening_float_paisa' => 10_000,
                'expected_cash_paisa' => 99_999,
                'counted_cash_paisa' => 50_000,
                'variance_paisa' => 7,
                'tender_totals' => [['method' => 'jazzcash', 'amount_paisa' => 12_345]],
                'sale_count' => 9,
                'payout_total_paisa' => 0,
            ], ['shift_id' => $shift]),
        ];

        $this->send($this->device, array_map(fn ($d) => $this->item($this->device, $d), $documents))->assertOk();

        $close = $documents[3];
        $this->assertSame('posted', $this->postingOf($close['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($close['doc_id']));
        $row = $this->closingOf($close['doc_id']);
        $this->assertSame(
            [10_000, 99_999, 50_000, 7, 9, 0, 0],
            [$row->opening_float_paisa, $row->expected_cash_paisa, $row->counted_cash_paisa, $row->variance_paisa, $row->sale_count, $row->payout_total_paisa, $row->refund_total_paisa],
        );
        $this->assertEquals([['method' => 'jazzcash', 'amount_paisa' => 12_345]], json_decode($row->tender_totals, true));
        $this->assertSame(1, $this->fixture()->table('shift_closings')->count());

        // The shift's own documents posted as they were; the closing changed none of them.
        $this->assertSame(
            [['cash', 300], ['card', 400], ['cash', -150]],
            array_map(fn ($e) => [$e->method, $e->amount_paisa], $this->fixture()->select('select method, amount_paisa from tender_entries order by id')),
        );
    }

    public function test_SYN_6_shift_close_with_refund_total_goes_to_review(): void
    {
        $cases = [
            'refunds before returns are built (Q-067)' => fn ($s) => $this->shiftClose($this->device, $s, ['refund_total_paisa' => 100]),
            'missing refund total' => function ($s) {
                $close = $this->shiftClose($this->device, $s);
                unset($close['body']['refund_total_paisa']);

                return $close;
            },
            'missing tender totals' => function ($s) {
                $close = $this->shiftClose($this->device, $s);
                unset($close['body']['tender_totals']);

                return $close;
            },
            'unknown tender method' => fn ($s) => $this->shiftClose($this->device, $s, ['tender_totals' => [['method' => 'cheque', 'amount_paisa' => 100]]]),
            'negative counted cash' => fn ($s) => $this->shiftClose($this->device, $s, ['counted_cash_paisa' => -1]),
            'opened_at without an offset' => fn ($s) => $this->shiftClose($this->device, $s, ['opened_at' => '2026-12-10T08:00:00']),
            'shift_id repeated in the body' => fn ($s) => $this->shiftClose($this->device, $s, ['shift_id' => (string) Str::uuid7()]),
            'unknown schema version' => fn ($s) => array_replace($this->shiftClose($this->device, $s), ['schema_version' => 2]),
        ];

        $sequence = 0;
        foreach ($cases as $name => $make) {
            $document = $make(++$sequence);

            $this->send($this->device, [$this->item($this->device, $document)])
                ->assertOk()
                ->assertJsonPath('results.0.status', 'acknowledged');

            $posting = $this->postingOf($document['doc_id']);
            $this->assertSame(['review', 'UNDECODABLE'], [$posting->status, $posting->review_reason], $name);
            $this->assertNull($this->documentOf($document['doc_id']), $name);
        }

        $this->assertSame(0, $this->fixture()->table('shift_closings')->count());
    }

    public function test_SYN_6_shift_close_posts_in_device_sequence_after_its_sales(): void
    {
        $shift = (string) Str::uuid7();
        $sale1 = $this->sale($this->device, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 2)], ['shift_id' => $shift]);
        $payout = $this->payout($this->device, 2, ['amount_paisa' => 50], ['shift_id' => $shift]);
        $close = $this->shiftClose($this->device, 3, [
            'opening_float_paisa' => 1000, 'expected_cash_paisa' => 1150, 'counted_cash_paisa' => 1150, 'variance_paisa' => 0,
            'tender_totals' => [['method' => 'cash', 'amount_paisa' => 200]], 'sale_count' => 1, 'payout_total_paisa' => 50,
        ], ['shift_id' => $shift]);

        // The closing arrives first; it waits for the shift's earlier documents.
        $this->sendSale($this->device, $close)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertSame('pending', $this->postingOf($close['doc_id'])->status);
        $this->assertNull($this->closingOf($close['doc_id']));

        $this->sendSale($this->device, $payout)->assertOk();
        $this->assertSame('pending', $this->postingOf($payout['doc_id'])->status);
        $this->assertSame('pending', $this->postingOf($close['doc_id'])->status);

        $this->sendSale($this->device, $sale1)->assertOk();

        foreach ([$sale1, $payout, $close] as $document) {
            $this->assertSame('posted', $this->postingOf($document['doc_id'])->status, $document['doc_type']);
        }
        $this->assertSame([1, 2, 3], $this->postingOrder());
        $this->assertNotNull($this->closingOf($close['doc_id']));
    }
}

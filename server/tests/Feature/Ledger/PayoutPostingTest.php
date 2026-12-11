<?php

namespace Tests\Feature\Ledger;

use Illuminate\Support\Str;
use Tests\Support\LedgerFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Pay-outs from the till are documents: signed and synced like a sale, posting one negative
 * cash entry to the tender sub-ledger (ACC-4, ACC-1; payout.schema.json; envelope.md;
 * core-tables.md sections 4, 7 and 14; Q-063).
 */
class PayoutPostingTest extends TestCase
{
    use LedgerFixtures, SalesFixtures;

    private array $acme;

    private array $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
    }

    public function test_ACC_4_payout_accepted_at_stage_1(): void
    {
        $payout = $this->payout($this->device, 1, ['amount_paisa' => 2500, 'reason' => 'supplier', 'note' => 'Milk delivery']);
        $bytes = $this->bytesOf($payout);

        $this->send($this->device, [$this->item($this->device, $payout)])
            ->assertOk()
            ->assertJsonPath('results.0.doc_id', $payout['doc_id'])
            ->assertJsonPath('results.0.status', 'acknowledged')
            ->assertJsonPath('results.0.ack.sha256', hash('sha256', $bytes));

        $row = $this->fixture()->selectOne(
            "select doc_type, schema_version, install_epoch, device_sequence, encode(raw_bytes, 'hex') as raw from inbox where doc_id = ?",
            [$payout['doc_id']],
        );
        $this->assertSame(['payout', 1, 1, 1, bin2hex($bytes)], [$row->doc_type, $row->schema_version, $row->install_epoch, $row->device_sequence, $row->raw]);

        // A re-send of the same bytes is a duplicate with the original acknowledgement (TXN-2).
        $this->send($this->device, [$this->item($this->device, $payout)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'duplicate');
        $this->assertSame(1, $this->fixture()->table('inbox')->count());

        // The signature is checked like a sale's.
        $forged = $this->payout($this->device, 2);
        $this->send($this->device, [$this->item($this->device, $forged, signature: self::b64url(str_repeat("\0", 64)))])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'rejected_signature');
    }

    public function test_ACC_4_payout_posts_negative_cash_entry(): void
    {
        $shift = (string) Str::uuid7();
        $payout = $this->payout($this->device, 1, ['amount_paisa' => 2500, 'reason' => 'expense', 'approval_id' => null], ['shift_id' => $shift]);

        $this->sendSale($this->device, $payout)->assertOk();

        $this->assertSame('posted', $this->postingOf($payout['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($payout['doc_id']));
        $document = $this->documentOf($payout['doc_id']);
        $entries = $this->tenderEntriesOf($payout['doc_id']);
        $this->assertCount(1, $entries);
        $entry = $entries[0];
        $this->assertSame(
            [$document->id, $this->device['device_id'], $shift, 'cash', -2500, null],
            [$entry->document_id, $entry->device_id, $entry->shift_id, $entry->method, $entry->amount_paisa, $entry->reference],
        );
        $this->assertSame(
            [$document->occurred_at, '2026-12-10', $document->posted_at],
            [$entry->occurred_at, $entry->business_date, $entry->posted_at],
        );

        // The cash sub-ledger only: no stock, khata or posting facts.
        foreach (['stock_movements', 'khata_entries', 'khata_balances', 'posting_facts', 'shift_closings'] as $table) {
            $this->assertSame(0, $this->fixture()->table($table)->count(), $table);
        }

        // Every reason posts the same way.
        foreach (['supplier', 'owner_drawing', 'other'] as $i => $reason) {
            $more = $this->payout($this->device, $i + 2, ['amount_paisa' => 100 * ($i + 1), 'reason' => $reason]);
            $this->sendSale($this->device, $more)->assertOk();
            $this->assertSame('posted', $this->postingOf($more['doc_id'])->status, $reason);
            $this->assertSame([['cash', -100 * ($i + 1)]], array_map(fn ($e) => [$e->method, $e->amount_paisa], $this->tenderEntriesOf($more['doc_id'])), $reason);
        }
    }

    public function test_ACC_4_payout_creates_payout_document_row(): void
    {
        $payout = $this->payout($this->device, 1, [], ['occurred_at' => '2026-12-10T21:15:00+05:00', 'business_date' => '2026-12-10']);

        $this->sendSale($this->device, $payout)->assertOk();

        $posting = $this->postingOf($payout['doc_id']);
        $document = $this->documentOf($payout['doc_id']);
        $this->assertNotNull($document);
        $this->assertSame(
            ['payout', 'device', $posting->inbox_id, '2026-12-10', null],
            [$document->doc_type, $document->source, $document->inbox_id, $document->business_date, $document->created_by_user_id],
        );
        $this->assertSame(
            '2026-12-10 16:15:00+00',
            $this->fixture()->selectOne("select (occurred_at at time zone 'UTC')::text || '+00' as t from documents where id = ?", [$document->id])->t,
        );
        $this->assertSame($document->posted_at, $posting->posted_at);
        $this->assertSame([
            $this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'],
        ], [$document->tenant_id, $document->legal_entity_id, $document->branch_id]);

        // The document, its cash entry and its posting status commit together (TXN-5).
        $xids = $this->fixture()->select(
            'select xmin::text as x from documents union all select xmin::text from tender_entries
             union all select xmin::text from document_postings'
        );
        $this->assertCount(3, $xids);
        $this->assertCount(1, array_unique(array_column($xids, 'x')));
    }

    public function test_ACC_4_payout_failing_schema_goes_to_review(): void
    {
        // The decoder validates against a copy shipped with the server; it must be the contract, byte for byte.
        $this->assertFileExists(resource_path('contracts/payout.v1.schema.json'));
        $this->assertSame(
            hash_file('sha256', base_path('../docs/contracts/payout.schema.json')),
            hash_file('sha256', resource_path('contracts/payout.v1.schema.json')),
        );

        $cases = [
            'zero amount' => fn ($s) => $this->payout($this->device, $s, ['amount_paisa' => 0]),
            'negative amount' => fn ($s) => $this->payout($this->device, $s, ['amount_paisa' => -500]),
            'amount above 10^12' => fn ($s) => $this->payout($this->device, $s, ['amount_paisa' => 1_000_000_000_001]),
            'unknown reason' => fn ($s) => $this->payout($this->device, $s, ['reason' => 'tea']),
            'missing reason' => function ($s) {
                $payout = $this->payout($this->device, $s);
                unset($payout['body']['reason']);

                return $payout;
            },
            'empty note' => fn ($s) => $this->payout($this->device, $s, ['note' => '']),
            'an approval in R1' => fn ($s) => $this->payout($this->device, $s, ['approval_id' => 5]),
            'unknown body property' => fn ($s) => $this->payout($this->device, $s, ['tenders' => []]),
            'cashier not a server ID' => fn ($s) => $this->payout($this->device, $s, ['cashier_user_id' => 0]),
            'a sale body under doc_type payout' => fn ($s) => array_replace(
                $this->sale($this->device, $s, [$this->saleLine(1, 1, 1)]),
                ['doc_type' => 'payout'],
            ),
            'unknown schema version' => fn ($s) => array_replace($this->payout($this->device, $s), ['schema_version' => 2]),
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

        $this->assertSame(0, $this->fixture()->table('tender_entries')->count());
        $this->assertSame(0, $this->fixture()->table('stock_movements')->count());
    }
}

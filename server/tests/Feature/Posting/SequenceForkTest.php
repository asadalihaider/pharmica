<?php

namespace Tests\Feature\Posting;

use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Sequence forks (SYN-7, TXN-1; flags.md SEQUENCE_FORK; core-tables.md inbox; Q-080). Two
 * different documents for the same (device, install epoch, sequence), e.g. from a cloned disk,
 * are both kept and both post: stage 2 takes them in inbox order; the first posts normally and
 * every later one posts with SEQUENCE_FORK, details {other_doc_id, other_inbox_id} naming the
 * first. The first document is never changed.
 */
class SequenceForkTest extends TestCase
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

    private function aSale(int $sequence, int $quantity): array
    {
        return $this->sale($this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $quantity)]);
    }

    /** @return list<array|null> details of the document's flags with this code, in insert order */
    private function flagDetails(string $docId, string $code): array
    {
        return array_map(fn ($r) => $r->details === null ? null : json_decode($r->details, true), $this->fixture()->select(
            'select f.details from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? and f.code = ? order by f.id',
            [$docId, $code],
        ));
    }

    /** Every row stage 1 and stage 2 wrote for the document, as JSON text. */
    private function rowsOf(string $docId): array
    {
        $inbox = $this->fixture()->selectOne('select id, tenant_id from inbox where doc_id = ?', [$docId]);
        $q = fn (string $sql) => array_map(fn ($r) => $r->j, $this->fixture()->select($sql, [$inbox->tenant_id, $inbox->id]));

        return [
            'inbox' => $q('select to_jsonb(i)::text as j from inbox i where i.tenant_id = ? and i.id = ?'),
            'document_postings' => $q('select to_jsonb(p)::text as j from document_postings p where p.tenant_id = ? and p.inbox_id = ?'),
            'documents' => $q('select to_jsonb(d)::text as j from documents d where d.tenant_id = ? and d.inbox_id = ?'),
            'document_flags' => $q(
                'select to_jsonb(f)::text as j from document_flags f join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
                 where d.tenant_id = ? and d.inbox_id = ? order by f.id'
            ),
            'stock_movements' => $q(
                'select to_jsonb(m)::text as j from stock_movements m join documents d on d.tenant_id = m.tenant_id and d.id = m.document_id
                 where d.tenant_id = ? and d.inbox_id = ? order by m.id'
            ),
            'tender_entries' => $q(
                'select to_jsonb(t)::text as j from tender_entries t join documents d on d.tenant_id = t.tenant_id and d.id = t.document_id
                 where d.tenant_id = ? and d.inbox_id = ? order by t.id'
            ),
        ];
    }

    public function test_SYN_7_sequence_fork_first_posts_later_flagged(): void
    {
        $first = $this->aSale(1, 2);
        $second = $this->aSale(2, 3);
        $this->sendSale($this->device, $first)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->sendSale($this->device, $second)->assertOk();
        $this->assertSame('posted', $this->postingOf($first['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($second['doc_id'])->status);

        // A different document for sequence 1 arrives later (a cloned disk): it is kept and posts with the flag.
        $fork = $this->aSale(1, 5);
        $this->assertNotSame($first['doc_id'], $fork['doc_id']);
        $this->sendSale($this->device, $fork)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');

        $firstInbox = $this->postingOf($first['doc_id'])->inbox_id;
        // A flagged document posts as posted_flagged (flags.md section 1, Q-084).
        $this->assertSame('posted_flagged', $this->postingOf($fork['doc_id'])->status);
        $this->assertSame(
            [['other_doc_id' => $first['doc_id'], 'other_inbox_id' => $firstInbox]],
            $this->flagDetails($fork['doc_id'], 'SEQUENCE_FORK'),
        );
        $this->assertSame([], $this->flagDetails($first['doc_id'], 'SEQUENCE_FORK'), 'the first is not flagged');
        $this->assertSame([], $this->flagDetails($second['doc_id'], 'SEQUENCE_FORK'));
        $this->assertNotNull($this->documentOf($fork['doc_id']));

        // Both forks moved stock: a flag never blocks posting.
        $this->assertSame(-(2 + 3 + 5), $this->balance($this->acme, $this->product['product_id']));

        // A third document for sequence 1, of another type, also names the first.
        $third = $this->payout($this->device, 1, ['amount_paisa' => 700]);
        $this->sendSale($this->device, $third)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertSame('posted_flagged', $this->postingOf($third['doc_id'])->status);
        $this->assertSame(
            [['other_doc_id' => $first['doc_id'], 'other_inbox_id' => $firstInbox]],
            $this->flagDetails($third['doc_id'], 'SEQUENCE_FORK'),
        );

        // The stream goes on: sequence 3 posts normally.
        $next = $this->aSale(3, 1);
        $this->sendSale($this->device, $next)->assertOk();
        $this->assertSame('posted', $this->postingOf($next['doc_id'])->status);
        $this->assertSame([], $this->flagDetails($next['doc_id'], 'SEQUENCE_FORK'));
        $this->assertSame(5, $this->fixture()->table('documents')->count());

        // Forks in one batch: inbox order is batch order, so the earlier item is the first.
        $a = $this->aSale(4, 1);
        $b = $this->aSale(4, 2);
        $this->send($this->device, [$this->item($this->device, $a), $this->item($this->device, $b)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged')
            ->assertJsonPath('results.1.status', 'acknowledged');
        $this->assertSame(['posted', 'posted_flagged'], [$this->postingOf($a['doc_id'])->status, $this->postingOf($b['doc_id'])->status]);
        $this->assertSame([], $this->flagDetails($a['doc_id'], 'SEQUENCE_FORK'));
        $this->assertSame(
            [['other_doc_id' => $a['doc_id'], 'other_inbox_id' => $this->postingOf($a['doc_id'])->inbox_id]],
            $this->flagDetails($b['doc_id'], 'SEQUENCE_FORK'),
        );
    }

    public function test_SYN_7_sequence_fork_never_changes_first_document(): void
    {
        $first = $this->aSale(1, 4);
        $this->sendSale($this->device, $first)->assertOk();
        $this->assertSame('posted', $this->postingOf($first['doc_id'])->status);
        $before = $this->rowsOf($first['doc_id']);
        $this->assertCount(1, $before['documents']);
        $this->assertNotEmpty($before['stock_movements']);

        // Forks arrive, alone and with the rest of the stream.
        $fork = $this->aSale(1, 6);
        $this->sendSale($this->device, $fork)->assertOk();
        $this->send($this->device, [
            $this->item($this->device, $this->aSale(2, 1)),
            $this->item($this->device, $this->payout($this->device, 1)),
        ])->assertOk();

        $this->assertSame('posted_flagged', $this->postingOf($fork['doc_id'])->status);
        $this->assertSame($before, $this->rowsOf($first['doc_id']), 'the first document and everything it posted are unchanged');

        // Its movement stands; the fork added its own instead of replacing it.
        $this->assertSame(-(4 + 6 + 1), $this->balance($this->acme, $this->product['product_id']));
        $this->assertSame(4, $this->fixture()->table('documents')->count());
    }
}

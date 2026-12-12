<?php

namespace Tests\Feature\Ledger;

use Illuminate\Support\Str;
use Tests\Support\LedgerFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * The cash and tender sub-ledger at posting: one tender_entries row per non-udhaar tender,
 * TENDER_MISMATCH and the CASH_ROUNDING posting fact (ACC-4, ACC-1; core-tables.md section 14;
 * flags.md; Q-065, Q-068).
 */
class TenderPostingTest extends TestCase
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

    /** A sale of $quantity units at 100 paisa each (total = 100 x quantity) with the given body fields. */
    private function tendered(int $sequence, int $quantity, array $tenders, array $body = [], array $envelope = [], array $device = []): array
    {
        return $this->sale(
            $device ?: $this->device,
            $sequence,
            [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $quantity)],
            $envelope,
            array_replace(['tenders' => $tenders], $body),
        );
    }

    public function test_ACC_4_non_udhaar_tenders_write_tender_entries_with_reference(): void
    {
        $cases = [
            ['method' => 'cash', 'amount_paisa' => 500],
            ['method' => 'card', 'amount_paisa' => 500, 'reference' => 'CARD-4471'],
            ['method' => 'jazzcash', 'amount_paisa' => 500, 'reference' => 'JC-0300-1234567'],
            ['method' => 'easypaisa', 'amount_paisa' => 500, 'reference' => 'EP-88213'],
            ['method' => 'raast', 'amount_paisa' => 500, 'reference' => 'RAAST-PK36-0001'],
        ];

        foreach ($cases as $i => $tender) {
            $sale = $this->tendered($i + 1, 5, [$tender]);
            $this->sendSale($this->device, $sale)->assertOk();

            $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status, $tender['method']);
            $document = $this->documentOf($sale['doc_id']);
            $entries = $this->tenderEntriesOf($sale['doc_id']);
            $this->assertCount(1, $entries, $tender['method']);
            $entry = $entries[0];
            $this->assertSame(
                [$document->id, $tender['method'], 500, $tender['reference'] ?? null],
                [$entry->document_id, $entry->method, $entry->amount_paisa, $entry->reference],
                $tender['method'],
            );
            $this->assertSame(
                [$document->occurred_at, '2026-12-10', $document->posted_at],
                [$entry->occurred_at, $entry->business_date, $entry->posted_at],
                $tender['method'],
            );
        }

        // Udhaar never goes to the tender sub-ledger and nothing goes to the khata without it.
        $this->assertSame(0, $this->fixture()->table('khata_entries')->count());
        $this->assertSame(5, $this->fixture()->table('tender_entries')->count());
    }

    public function test_ACC_4_split_tender_writes_one_entry_per_tender(): void
    {
        $tenders = [
            ['method' => 'cash', 'amount_paisa' => 200],
            ['method' => 'card', 'amount_paisa' => 250, 'reference' => 'CARD-1'],
            ['method' => 'jazzcash', 'amount_paisa' => 150, 'reference' => 'JC-1'],
            ['method' => 'easypaisa', 'amount_paisa' => 100, 'reference' => 'EP-1'],
            ['method' => 'raast', 'amount_paisa' => 200, 'reference' => 'RA-1'],
            // Two tenders of one method are two entries, not one summed entry.
            ['method' => 'cash', 'amount_paisa' => 100],
        ];
        $sale = $this->tendered(1, 10, $tenders);

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($sale['doc_id']));
        $entries = array_map(fn ($e) => [$e->method, $e->amount_paisa, $e->reference], $this->tenderEntriesOf($sale['doc_id']));
        $expected = array_map(fn ($t) => [$t['method'], $t['amount_paisa'], $t['reference'] ?? null], $tenders);
        sort($entries);
        sort($expected);
        $this->assertSame($expected, $entries);
        $this->assertSame(1000, array_sum(array_column($entries, 1)));
    }

    public function test_ACC_4_tender_entries_carry_device_and_shift(): void
    {
        $w2 = $this->makeDevice($this->acme, 'W2');
        $shiftA = (string) Str::uuid7();
        $shiftB = (string) Str::uuid7();

        $a1 = $this->tendered(1, 2, [['method' => 'cash', 'amount_paisa' => 200]], envelope: ['shift_id' => $shiftA]);
        $a2 = $this->tendered(2, 3, [['method' => 'card', 'amount_paisa' => 300, 'reference' => 'C-9']], envelope: ['shift_id' => $shiftA]);
        $b1 = $this->tendered(1, 4, [['method' => 'cash', 'amount_paisa' => 400]], envelope: ['shift_id' => $shiftB], device: $w2);

        $this->send($this->device, [$this->item($this->device, $a1), $this->item($this->device, $a2)])->assertOk();
        $this->sendSale($w2, $b1)->assertOk();

        foreach ([[$a1, $this->device, $shiftA], [$a2, $this->device, $shiftA], [$b1, $w2, $shiftB]] as [$sale, $device, $shift]) {
            $entries = $this->tenderEntriesOf($sale['doc_id']);
            $this->assertCount(1, $entries);
            // The device comes from the authenticated token, the shift from the signed envelope.
            $this->assertSame([$device['device_id'], $shift], [$entries[0]->device_id, $entries[0]->shift_id]);
        }

        $index = $this->fixture()->selectOne(
            "select indexdef from pg_indexes where schemaname = 'public' and tablename = 'tender_entries'
             and indexdef like '%(tenant_id, device_id, shift_id)%'",
        );
        $this->assertNotNull($index, 'index (tenant_id, device_id, shift_id) on tender_entries');
    }

    public function test_ACC_4_tender_mismatch_flagged_and_still_posts(): void
    {
        $customer = $this->makeCustomer($this->acme);
        $this->setCreditLimit($customer, 1_000_000);

        $cases = [
            'tenders short of the total' => [5, [['method' => 'cash', 'amount_paisa' => 400]], []],
            'tenders above the total' => [5, [['method' => 'cash', 'amount_paisa' => 300], ['method' => 'card', 'amount_paisa' => 300, 'reference' => 'C-1']], []],
            'no tenders for a non-zero total' => [5, [], []],
            'udhaar counted, still short' => [5, [['method' => 'cash', 'amount_paisa' => 100], ['method' => 'udhaar', 'amount_paisa' => 300]], ['customer' => $this->existingCustomer($customer)]],
        ];

        $sequence = 0;
        foreach ($cases as $name => [$quantity, $tenders, $body]) {
            $sale = $this->tendered(++$sequence, $quantity, $tenders, $body);
            $this->sendSale($this->device, $sale)->assertOk();

            $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status, $name);
            $this->assertSame(['TENDER_MISMATCH'], $this->flagsOf($sale['doc_id']), $name);
            $flag = $this->fixture()->selectOne(
                "select f.line_id from document_flags f join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
                 join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ? and f.code = 'TENDER_MISMATCH'",
                [$sale['doc_id']],
            );
            $this->assertNull($flag->line_id, "{$name}: a document-level flag");

            // It still posts in full: stock and the tenders as sent.
            $this->assertSame(
                count(array_filter($tenders, fn ($t) => $t['method'] !== 'udhaar')),
                count($this->tenderEntriesOf($sale['doc_id'])),
                $name,
            );
        }

        $this->assertSame(-20, $this->balance($this->acme, $this->product['product_id']));
        $this->assertSame(300, $this->khataBalance($customer));
    }

    public function test_ACC_4_matching_tenders_raise_no_tender_mismatch(): void
    {
        $customer = $this->makeCustomer($this->acme);
        $this->setCreditLimit($customer, 1_000_000);
        $free = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 1, ['pack_price_paisa' => 0, 'line_amount_paisa' => 0]);

        $sales = [
            'one cash tender' => $this->tendered(1, 5, [['method' => 'cash', 'amount_paisa' => 500]]),
            'split cash and card' => $this->tendered(2, 5, [['method' => 'cash', 'amount_paisa' => 120], ['method' => 'card', 'amount_paisa' => 380, 'reference' => 'C-2']]),
            'cash and udhaar' => $this->tendered(3, 5, [['method' => 'cash', 'amount_paisa' => 200], ['method' => 'udhaar', 'amount_paisa' => 300]], ['customer' => $this->existingCustomer($customer)]),
            'all udhaar' => $this->tendered(4, 5, [['method' => 'udhaar', 'amount_paisa' => 500]], ['customer' => $this->existingCustomer($customer)]),
            'zero total, no tenders' => $this->sale($this->device, 5, [$free], body: ['tenders' => []]),
            'rounded total' => $this->tendered(6, 5, [['method' => 'cash', 'amount_paisa' => 495]], ['cash_rounding_paisa' => -5, 'total_paisa' => 495]),
        ];

        $this->send($this->device, array_map(fn ($s) => $this->item($this->device, $s), array_values($sales)))->assertOk();

        foreach ($sales as $name => $sale) {
            $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status, $name);
            $this->assertSame([], $this->flagsOf($sale['doc_id']), $name);
        }
    }

    public function test_ACC_4_cash_rounding_writes_posting_fact(): void
    {
        // Lines of 301 paisa rounded down by 1 to a bill of 300; lines of 295 rounded up by 5 to 300
        // (never above the exact MRP total of 300, so no MRP flag).
        $down = $this->sale($this->device, 1,
            [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 3, ['pack_price_paisa' => 1000, 'line_amount_paisa' => 301])],
            body: ['tenders' => [['method' => 'cash', 'amount_paisa' => 300]], 'cash_rounding_paisa' => -1, 'total_paisa' => 300]);
        $up = $this->sale($this->device, 2,
            [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 3, ['pack_price_paisa' => 986, 'line_amount_paisa' => 295])],
            body: ['tenders' => [['method' => 'cash', 'amount_paisa' => 300]], 'cash_rounding_paisa' => 5, 'total_paisa' => 300]);

        $this->send($this->device, [$this->item($this->device, $down), $this->item($this->device, $up)])->assertOk();

        foreach ([[$down, -1], [$up, 5]] as [$sale, $rounding]) {
            $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
            $document = $this->documentOf($sale['doc_id']);
            $facts = $this->postingFactsOf($sale['doc_id'], 'CASH_ROUNDING');
            $this->assertCount(1, $facts);
            $fact = $facts[0];
            $this->assertSame(
                [$document->id, null, null, 'CASH_ROUNDING', $rounding],
                [$fact->document_id, $fact->line_id, $fact->product_id, $fact->category, $fact->amount_paisa],
            );
            $this->assertSame(
                [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']],
                [$fact->tenant_id, $fact->legal_entity_id, $fact->branch_id],
            );
        }
    }

    public function test_ACC_4_zero_cash_rounding_writes_no_fact(): void
    {
        $sale = $this->tendered(1, 3, [['method' => 'cash', 'amount_paisa' => 300]], ['cash_rounding_paisa' => 0]);

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertCount(1, $this->tenderEntriesOf($sale['doc_id']));
        $this->assertSame([], $this->postingFactsOf($sale['doc_id'], 'CASH_ROUNDING'));
        $this->assertSame(0, $this->fixture()->table('posting_facts')->where('category', 'CASH_ROUNDING')->count());
    }
}

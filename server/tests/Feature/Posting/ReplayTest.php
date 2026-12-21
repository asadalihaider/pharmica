<?php

namespace Tests\Feature\Posting;

use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Slice 21 replay tests (TXN-1, TXN-2; docs/slices.md slice 21): the same documents delivered in
 * order, or shuffled, duplicated and delayed, give the same final stock, khata and tender balances.
 *
 * Two stores get the same scenario from two counters each: sales (cash and udhaar), a khata
 * payment, a return against a bill and an offline sale beyond stock. "acme" receives each device's
 * documents in order, once. "bravo" receives them shuffled across devices, with duplicates, and
 * one device's later documents before its earlier ones (a gap that the late documents fill).
 */
class ReplayTest extends TestCase
{
    use CostingFixtures, CountFixtures, LedgerFixtures, ReturnFixtures, SalesFixtures;

    private array $counted;

    private array $uncounted;

    protected function setUp(): void
    {
        parent::setUp();

        $this->counted = $this->makeProduct('Panadol 500mg');
        $this->uncounted = $this->makeProduct('Brufen 400mg');
    }

    /**
     * A store with two counters and the scenario's documents, by device, in device order.
     *
     * @return array{tenant: array, customer: int, streams: array{0: array{0: array, 1: list<array>}, 1: array{0: array, 1: list<array>}}}
     */
    private function store(string $slug): array
    {
        $tenant = $this->makeTenant($slug);
        $owner = $this->makeUser($tenant, 'owner');
        foreach ([$this->counted, $this->uncounted] as $p) {
            $this->activateProduct($tenant, $p);
        }
        $this->postCount($tenant, $owner, 'stock_count', [[$this->counted, 10]]);
        $customer = $this->makeCustomer($tenant);
        $this->setCreditLimit($customer, 1_000_000);
        $w1 = $this->makeDevice($tenant, 'W1');
        $w2 = $this->makeDevice($tenant, 'W2');

        $later = fn (array $envelope = []) => array_replace($this->anHourFromNow(), $envelope);
        $line = fn (array $p, int $units) => $this->saleLine($p['product_id'], $p['pack_id'], $units);
        $udhaar = fn (int $amount) => ['tenders' => [['method' => 'udhaar', 'amount_paisa' => $amount]], 'customer' => $this->existingCustomer($customer)];

        $s1 = $this->sale($w1, 1, [$line($this->counted, 3)], $later());
        $w1Docs = [
            $s1,
            $this->sale($w1, 2, [$line($this->uncounted, 2)], $later(), $udhaar(200)),
            $this->khataPayment($w1, 3, $customer, 150, envelope: $later()),
            $this->returnDoc($w1, 4, $s1, [$this->returnedLine($s1['body']['lines'][0]['line_id'], 1, 100)], envelope: $later()),
            $this->sale($w1, 5, [$line($this->counted, 10)], $later(['captured_offline' => true])),
        ];
        $w2Docs = [
            $this->sale($w2, 1, [$line($this->counted, 4)], $later(), $udhaar(400)),
            $this->sale($w2, 2, [$line($this->uncounted, 1)], $later()),
            $this->khataPayment($w2, 3, $customer, 100, envelope: $later()),
        ];

        return ['tenant' => $tenant, 'customer' => $customer, 'streams' => [[$w1, $w1Docs], [$w2, $w2Docs]]];
    }

    private function deliver(array $device, array $documents): void
    {
        $this->send($device, array_map(fn ($d) => $this->item($device, $d), $documents))->assertOk();
    }

    /** Stock by product and state, the customer's khata balance and tender totals by method. */
    private function balances(array $store): array
    {
        $tenantId = $store['tenant']['tenant_id'];

        return [
            'stock' => array_map(fn ($r) => [$r->product_id, $r->stock_state, (int) $r->q], $this->fixture()->select(
                'select product_id, stock_state, quantity_base_units as q from stock_balances where tenant_id = ? order by product_id, stock_state',
                [$tenantId],
            )),
            'khata' => $this->khataBalance($store['customer']),
            'tenders' => array_map(fn ($r) => [$r->method, (int) $r->total], $this->fixture()->select(
                'select method, sum(amount_paisa) as total from tender_entries where tenant_id = ? group by method order by method',
                [$tenantId],
            )),
            'documents' => (int) $this->fixture()->selectOne('select count(*) as n from documents where tenant_id = ?', [$tenantId])->n,
        ];
    }

    /** @return list<string> posting statuses of every inbox row of the tenant */
    private function statuses(array $store): array
    {
        return array_values(array_unique(array_map(fn ($r) => $r->status, $this->fixture()->select(
            'select p.status from document_postings p where p.tenant_id = ? order by p.status',
            [$store['tenant']['tenant_id']],
        ))));
    }

    public function test_TXN_1_shuffled_duplicated_delayed_delivery_gives_same_stock_and_khata(): void
    {
        $acme = $this->store('acme');
        foreach ($acme['streams'] as [$device, $docs]) {
            $this->deliver($device, $docs);
        }

        $bravo = $this->store('bravo');
        [[$w1, $w1Docs], [$w2, $w2Docs]] = $bravo['streams'];
        // The second counter first, shuffled, with a duplicate in the same batch.
        $this->deliver($w2, [$w2Docs[2], $w2Docs[0], $w2Docs[0], $w2Docs[1]]);
        // The first counter's last two documents before the first three (they wait on the gap)...
        $this->deliver($w1, [$w1Docs[4], $w1Docs[3]]);
        // ...then the first three, out of order and twice, in two batches.
        $this->deliver($w1, [$w1Docs[2], $w1Docs[0]]);
        $this->deliver($w1, [$w1Docs[1], $w1Docs[0], $w1Docs[2], $w1Docs[4]]);
        $this->artisan('inbox:sweep')->assertSuccessful();

        // All posted, the counted product's sales below zero flagged NEGATIVE_STOCK (STK-5) alike in both.
        $this->assertSame(['posted', 'posted_flagged'], $this->statuses($acme));
        $this->assertSame($this->statuses($acme), $this->statuses($bravo));
        $expected = $this->balances($acme);
        $this->assertSame([
            [$this->counted['product_id'], 'quarantine', 1],
            [$this->counted['product_id'], 'saleable', -7],
            [$this->uncounted['product_id'], 'saleable', -3],
        ], $expected['stock'], '10 counted - 3 - 10 - 4; the returned unit goes to quarantine');
        $this->assertSame(200 + 400 - 150 - 100, $expected['khata']);
        $this->assertSame(9, $expected['documents'], 'the count and the eight device documents');
        $this->assertSame($expected, $this->balances($bravo), 'same final balances whatever the delivery');
    }

    public function test_TXN_2_replayed_duplicates_change_nothing(): void
    {
        $acme = $this->store('acme');
        foreach ($acme['streams'] as [$device, $docs]) {
            $this->deliver($device, $docs);
        }
        $before = $this->balances($acme);
        $inbox = (int) $this->fixture()->selectOne('select count(*) as n from inbox')->n;

        // A counter that lost its acknowledgements re-sends everything, twice (SYN-5).
        foreach ([1, 2] as $round) {
            foreach ($acme['streams'] as [$device, $docs]) {
                $response = $this->send($device, array_map(fn ($d) => $this->item($device, $d), array_reverse($docs)))->assertOk();
                foreach ($response->json('results') as $result) {
                    $this->assertSame('duplicate', $result['status'], "round {$round}: the original result");
                }
            }
        }
        $this->artisan('inbox:sweep')->assertSuccessful();

        $this->assertSame($inbox, (int) $this->fixture()->selectOne('select count(*) as n from inbox')->n, 'no new inbox rows');
        $this->assertSame($before, $this->balances($acme));
        $this->assertSame(0, (int) $this->fixture()->selectOne('select count(*) as n from sync_conflicts')->n, 'same bytes are not a conflict');
    }
}

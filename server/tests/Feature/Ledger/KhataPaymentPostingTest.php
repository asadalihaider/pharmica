<?php

namespace Tests\Feature\Ledger;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\TestCase;

/**
 * Slice 11: khata payments taken at the counter (ACC-1, ACC-4, SYN-1, SYN-6; Q-158;
 * khata_payment.schema.json; shift_close.v3.schema.json; envelope.md; core-tables.md sections 4,
 * 7, 12 to 15; flags.md UNKNOWN_CUSTOMER).
 *
 * A khata payment is a signed device document like a sale. Posting writes one negative
 * khata_entries row for the customer and one positive tender_entries row for the method, in the
 * posting transaction; the documents row carries the customer_id. The server posts what arrives,
 * even above the balance (the counter refuses that, Q-158).
 */
class KhataPaymentPostingTest extends TestCase
{
    use DeviceFixtures, LedgerFixtures;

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

    /** A posted sale of one unit for $amount paisa with the given tenders and customer. */
    private function postSale(int $sequence, int $amount, array $tenders, ?array $customer): array
    {
        $body = ['tenders' => $tenders];
        if ($customer !== null) {
            $body['customer'] = $customer;
        }
        $sale = $this->sale($this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1, [
            'line_amount_paisa' => $amount, 'pack_price_paisa' => $amount * 10, 'pack_mrp_paisa' => $amount * 10,
        ])], body: $body);
        $this->sendSale($this->device, $sale)->assertOk();
        $this->assertContains($this->postingOf($sale['doc_id'])->status, ['posted', 'posted_flagged']);

        return $sale;
    }

    private function customerWithBalance(string $name, int $balance, int $sequence = 1): int
    {
        $customer = $this->makeCustomer($this->acme, $name);
        $this->setCreditLimit($customer, 1_000_000);
        $this->postSale($sequence, $balance, [['method' => 'udhaar', 'amount_paisa' => $balance]], $this->existingCustomer($customer));

        return $customer;
    }

    /** @return array<int, array{0: int, 1: int}> credit_limits by customer_id: [limit, balance] */
    private function creditLimitsOf(TestResponse $response): array
    {
        $limits = [];
        foreach ($response->json('changes.credit_limits') as $item) {
            $limits[$item['customer_id']] = [$item['limit_paisa'], $item['balance_paisa']];
        }
        ksort($limits);

        return $limits;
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

    public function test_ACC_1_khata_payment_accepted_at_stage_1(): void
    {
        $payment = $this->khataPayment($this->device, 1, 5, 25_000);
        $bytes = $this->bytesOf($payment);

        $this->send($this->device, [$this->item($this->device, $payment)])
            ->assertOk()
            ->assertJsonPath('results.0.doc_id', $payment['doc_id'])
            ->assertJsonPath('results.0.status', 'acknowledged')
            ->assertJsonPath('results.0.ack.sha256', hash('sha256', $bytes));

        $row = $this->fixture()->selectOne(
            "select doc_type, schema_version, device_sequence, encode(raw_bytes, 'hex') as raw from inbox where doc_id = ?",
            [$payment['doc_id']],
        );
        $this->assertSame(['khata_payment', 1, 1, bin2hex($bytes)], [$row->doc_type, $row->schema_version, $row->device_sequence, $row->raw]);

        // A re-send of the same bytes is a duplicate (TXN-2); a forged signature is rejected (TXN-1).
        $this->send($this->device, [$this->item($this->device, $payment)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'duplicate');
        $forged = $this->khataPayment($this->device, 2, 5, 100);
        $this->send($this->device, [$this->item($this->device, $forged, signature: self::b64url(str_repeat("\0", 64)))])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'rejected_signature');
    }

    public function test_ACC_1_khata_payment_posts_negative_khata_entry_and_tender_entry(): void
    {
        $customer = $this->customerWithBalance('Imran', 245_000);
        $shift = (string) Str::uuid7();

        $cash = $this->khataPayment($this->device, 2, $customer, 100_000, ['method' => 'cash'], ['shift_id' => $shift]);
        $this->sendSale($this->device, $cash)->assertOk();

        $this->assertSame('posted', $this->postingOf($cash['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($cash['doc_id']));
        $document = $this->documentOf($cash['doc_id']);
        $this->assertSame(['khata_payment', 'device', $customer], [$document->doc_type, $document->source, $document->customer_id]);

        $khata = $this->khataEntriesOf($cash['doc_id']);
        $this->assertCount(1, $khata);
        $this->assertSame([$customer, $document->id, -100_000], [$khata[0]->customer_id, $khata[0]->document_id, $khata[0]->amount_paisa]);
        $this->assertSame([$document->occurred_at, '2026-12-10', $document->posted_at], [$khata[0]->occurred_at, $khata[0]->business_date, $khata[0]->posted_at]);
        $this->assertSame(145_000, $this->khataBalance($customer));

        $tenders = $this->tenderEntriesOf($cash['doc_id']);
        $this->assertCount(1, $tenders);
        $this->assertSame(
            [$document->id, $this->device['device_id'], $shift, 'cash', 100_000, null],
            [$tenders[0]->document_id, $tenders[0]->device_id, $tenders[0]->shift_id, $tenders[0]->method, $tenders[0]->amount_paisa, $tenders[0]->reference],
        );

        // A card payment carries its reference into the tender sub-ledger.
        $card = $this->khataPayment($this->device, 3, $customer, 45_000, ['method' => 'card', 'reference' => 'AUTH 4471']);
        $this->sendSale($this->device, $card)->assertOk();
        $this->assertSame('posted', $this->postingOf($card['doc_id'])->status);
        $this->assertSame([['card', 45_000, 'AUTH 4471']], array_map(fn ($e) => [$e->method, $e->amount_paisa, $e->reference], $this->tenderEntriesOf($card['doc_id'])));
        $this->assertSame(100_000, $this->khataBalance($customer));

        // No stock and no posting facts move for a payment.
        $this->assertSame(0, $this->fixture()->table('stock_movements')->where('document_id', $document->id)->count());
        $this->assertSame([], $this->postingFactsOf($cash['doc_id']));

        // The document, its khata entry, the balance, its tender entry and its posting status commit together (TXN-5).
        $xids = $this->fixture()->select(
            'select xmin::text as x from documents where id = ? union all select xmin::text from khata_entries where document_id = ?
             union all select xmin::text from tender_entries where document_id = ?
             union all select p.xmin::text from document_postings p where p.inbox_id = ?',
            [$document->id, $document->id, $document->id, $document->inbox_id],
        );
        $this->assertCount(4, $xids);
        $this->assertCount(1, array_unique(array_column($xids, 'x')));
    }

    public function test_ACC_1_khata_payment_unknown_customer_posts_against_suspense_flagged(): void
    {
        $payment = $this->khataPayment($this->device, 1, 424242, 5_000);

        $this->sendSale($this->device, $payment)->assertOk();

        $this->assertSame('posted_flagged', $this->postingOf($payment['doc_id'])->status);
        $this->assertSame(['UNKNOWN_CUSTOMER'], array_map(fn ($f) => $f->flag, $this->flagsOf($payment['doc_id'])));
        $suspense = $this->suspenseCustomerId($this->acme);
        $this->assertNotNull($suspense);
        $this->assertSame([[$suspense, -5_000]], array_map(fn ($e) => [$e->customer_id, $e->amount_paisa], $this->khataEntriesOf($payment['doc_id'])));
        $this->assertSame($suspense, $this->documentOf($payment['doc_id'])->customer_id);
        $this->assertSame([['cash', 5_000]], array_map(fn ($e) => [$e->method, $e->amount_paisa], $this->tenderEntriesOf($payment['doc_id'])));
    }

    public function test_ACC_1_khata_payment_above_balance_posts_as_sent(): void
    {
        $customer = $this->customerWithBalance('Sara', 10_000);

        // Two counters each took the whole balance at once: both post, the balance goes below 0.
        $payment = $this->khataPayment($this->device, 2, $customer, 10_000);
        $again = $this->khataPayment($this->device, 3, $customer, 10_000);
        $this->sendSale($this->device, $payment)->assertOk();
        $this->sendSale($this->device, $again)->assertOk();

        $this->assertSame('posted', $this->postingOf($payment['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($again['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($again['doc_id']));
        $this->assertSame(-10_000, $this->khataBalance($customer));
    }

    public function test_ACC_1_khata_payment_failing_schema_goes_to_review(): void
    {
        // The decoder validates against a copy shipped with the server; it must be the contract, byte for byte.
        foreach (['khata_payment.schema.json' => 'khata_payment.v1.schema.json', 'shift_close.v3.schema.json' => 'shift_close.v3.schema.json'] as $contract => $copy) {
            $this->assertFileExists(resource_path("contracts/{$copy}"));
            $this->assertSame(hash_file('sha256', base_path("../docs/contracts/{$contract}")), hash_file('sha256', resource_path("contracts/{$copy}")), $copy);
        }

        $without = function (int $s, string $key) {
            $payment = $this->khataPayment($this->device, $s, 5, 100);
            unset($payment['body'][$key]);

            return $payment;
        };
        $cases = [
            'zero amount' => fn ($s) => $this->khataPayment($this->device, $s, 5, 0),
            'negative amount' => fn ($s) => $this->khataPayment($this->device, $s, 5, -100),
            'amount above 10^12' => fn ($s) => $this->khataPayment($this->device, $s, 5, 1_000_000_000_001),
            'udhaar is not a payment' => fn ($s) => $this->khataPayment($this->device, $s, 5, 100, ['method' => 'udhaar']),
            'card without a reference' => fn ($s) => $this->khataPayment($this->device, $s, 5, 100, ['method' => 'card']),
            'raast with an empty reference' => fn ($s) => $this->khataPayment($this->device, $s, 5, 100, ['method' => 'raast', 'reference' => '']),
            'tender carries an amount' => fn ($s) => $this->khataPayment($this->device, $s, 5, 100, ['method' => 'cash', 'amount_paisa' => 100]),
            'customer not a server ID' => fn ($s) => $this->khataPayment($this->device, $s, 0, 100),
            'missing customer' => fn ($s) => $without($s, 'customer_id'),
            'missing tender' => fn ($s) => $without($s, 'tender'),
            'missing cashier' => fn ($s) => $without($s, 'cashier_user_id'),
            'unknown body property' => function ($s) {
                $payment = $this->khataPayment($this->device, $s, 5, 100);
                $payment['body']['note'] = 'thanks';

                return $payment;
            },
            'unknown schema version' => fn ($s) => array_replace($this->khataPayment($this->device, $s, 5, 100), ['schema_version' => 2]),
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

        $this->assertSame(0, $this->fixture()->table('khata_entries')->count());
        $this->assertSame(0, $this->fixture()->table('tender_entries')->count());
    }

    public function test_ACC_1_khata_payment_resends_customer_in_credit_limits(): void
    {
        $customer = $this->customerWithBalance('Hamza', 46_500);
        $first = $this->state($this->device)->assertOk();
        $this->assertSame([$customer => [1_000_000, 46_500]], $this->creditLimitsOf($first));

        $this->sendSale($this->device, $this->khataPayment($this->device, 2, $customer, 6_500))->assertOk();

        $second = $this->state($this->device, $first->json('cursor'))->assertOk();
        $this->assertSame([$customer => [1_000_000, 40_000]], $this->creditLimitsOf($second));
    }

    public function test_ACC_1_sale_with_customer_records_document_customer_id(): void
    {
        $bilal = $this->makeCustomer($this->acme, 'Bilal');

        // A cash sale with a customer, an udhaar sale, a new offline customer, an unknown one and a walk-in.
        $cashSale = $this->postSale(1, 300, [['method' => 'cash', 'amount_paisa' => 300]], $this->existingCustomer($bilal));
        $this->setCreditLimit($bilal, 10_000);
        $udhaarSale = $this->postSale(2, 200, [['method' => 'udhaar', 'amount_paisa' => 200]], $this->existingCustomer($bilal));
        $uuid = (string) Str::uuid7();
        $offline = $this->postSale(3, 100, [['method' => 'cash', 'amount_paisa' => 100]], $this->newCustomer($uuid, 'Ayesha', '0300-7654321'));
        $unknown = $this->postSale(4, 100, [['method' => 'cash', 'amount_paisa' => 100]], $this->existingCustomer(424242));
        $walkIn = $this->postSale(5, 100, [['method' => 'cash', 'amount_paisa' => 100]], null);

        $this->assertSame($bilal, $this->documentOf($cashSale['doc_id'])->customer_id);
        $this->assertSame($bilal, $this->documentOf($udhaarSale['doc_id'])->customer_id);
        $ayesha = $this->fixture()->selectOne('select id from customers where client_uuid = ?', [$uuid])->id;
        $this->assertSame($ayesha, $this->documentOf($offline['doc_id'])->customer_id);
        $this->assertSame($this->suspenseCustomerId($this->acme), $this->documentOf($unknown['doc_id'])->customer_id);
        $this->assertNull($this->documentOf($walkIn['doc_id'])->customer_id);

        // Pay-outs and closings carry none.
        $payout = $this->payout($this->device, 6);
        $this->sendSale($this->device, $payout)->assertOk();
        $this->assertNull($this->documentOf($payout['doc_id'])->customer_id);

        // The column is a nullable reference to customers, indexed for the last bill.
        $fk = $this->fixture()->selectOne(
            "select pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'documents'::regclass and contype = 'f'
             and pg_get_constraintdef(oid) like '%customer_id%'"
        );
        $this->assertNotNull($fk);
        $this->assertStringContainsString('REFERENCES customers(tenant_id, id)', $fk->def);
        $this->assertNotNull($this->fixture()->selectOne(
            "select 1 from pg_indexes where tablename = 'documents' and indexdef like '%(tenant_id, customer_id, occurred_at)%'"
        ));
    }

    public function test_SYN_6_shift_close_v3_stored_with_khata_payments(): void
    {
        $body = [
            'cashier_user_id' => 7,
            'opened_at' => '2026-12-10T08:30:00+05:00',
            'opening_float_paisa' => 500_000,
            'expected_cash_paisa' => 700_000,
            'counted_cash_paisa' => 700_000,
            'variance_paisa' => 0,
            'tender_totals' => [['method' => 'cash', 'amount_paisa' => 100_000]],
            'sale_count' => 3,
            'payout_total_paisa' => 0,
            'refund_total_paisa' => 0,
            'closed_at' => '2026-12-10T21:00:00+05:00',
            'clock_confirmation' => null,
            'khata_payment_count' => 2,
            'khata_payment_totals' => [['method' => 'cash', 'amount_paisa' => 100_000], ['method' => 'jazzcash', 'amount_paisa' => 25_000]],
        ];
        $close = $this->shiftClose($this->device, 1, $body, ['schema_version' => 3]);
        $this->sendSale($this->device, $close)->assertOk();

        $this->assertSame('posted', $this->postingOf($close['doc_id'])->status);
        $closing = $this->closingOf($close['doc_id']);
        $this->assertSame(2, $closing->khata_payment_count);
        $this->assertSame($body['khata_payment_totals'], json_decode($closing->khata_payment_totals, true));
        $this->assertSame(700_000, $closing->expected_cash_paisa);

        // Version 2 still decodes; its khata columns stay null.
        $v2Body = $body;
        unset($v2Body['khata_payment_count'], $v2Body['khata_payment_totals']);
        $v2 = $this->shiftClose($this->device, 2, $v2Body, ['schema_version' => 2]);
        $this->sendSale($this->device, $v2)->assertOk();
        $this->assertSame('posted', $this->postingOf($v2['doc_id'])->status);
        $this->assertSame([null, null], [$this->closingOf($v2['doc_id'])->khata_payment_count, $this->closingOf($v2['doc_id'])->khata_payment_totals]);

        // Version 3 without the khata fields, or with udhaar among them, goes to review.
        foreach ([
            'missing khata fields' => $v2Body,
            'udhaar khata payment' => array_replace($body, ['khata_payment_totals' => [['method' => 'udhaar', 'amount_paisa' => 1]]]),
        ] as $name => $bad) {
            $doc = $this->shiftClose($this->device, $name === 'missing khata fields' ? 3 : 4, $bad, ['schema_version' => 3]);
            $this->sendSale($this->device, $doc)->assertOk();
            $this->assertSame(['review', 'UNDECODABLE'], [$this->postingOf($doc['doc_id'])->status, $this->postingOf($doc['doc_id'])->review_reason], $name);
        }
    }
}

<?php

namespace Tests\Feature\Returns;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\ReturnFixtures;
use Tests\TestCase;

/**
 * Slice 12: returns, exchanges, voids and cancellations posted from devices (RET-1, RET-2, RET-3,
 * PRM-2, SYN-6; Q-162; return.schema.json, sale_void.schema.json, sale_cancel.schema.json,
 * shift_close.v4.schema.json; core-tables.md sections 5, 15 and 19b; envelope.md; flags.md
 * DOUBLE_REFUND, APPROVAL_MISSING, SELF_APPROVAL, HELD_DEPENDENT, COGS_REVERSAL).
 *
 * Products here are activated with a trade price of Rs 8 per pack of 10 (80 paisa a unit), so a
 * sale line's COGS is 80 paisa per unit unless the product is counted.
 */
class ReturnPostingTest extends TestCase
{
    use CostingFixtures, DeviceFixtures, HardeningFixtures, LedgerFixtures, ProfileFixtures, ReturnFixtures;

    private array $acme;

    private array $w1;

    private array $w2;

    private array $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->w1 = $this->makeDevice($this->acme, 'W1');
        $this->w2 = $this->makeDevice($this->acme, 'W2');
        $this->product = $this->makeProduct();
        $this->activateProduct($this->acme, $this->product);
    }

    /** A posted one-line sale of $units units for $amount paisa. */
    private function postSale(array $device, int $sequence, int $units, int $amount, ?array $tenders = null, ?int $customer = null, array $envelope = []): array
    {
        $body = [];
        if ($tenders !== null) {
            $body['tenders'] = $tenders;
        }
        if ($customer !== null) {
            $body['customer'] = $this->existingCustomer($customer);
        }
        $sale = $this->sale($device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $units, [
            'line_amount_paisa' => $amount,
        ])], $envelope, $body);
        $this->sendSale($device, $sale)->assertOk();
        $this->assertContains($this->postingOf($sale['doc_id'])->status, ['posted', 'posted_flagged'], 'the sale posts');

        return $sale;
    }

    private function lineIdOf(array $sale, int $index = 0): string
    {
        return $sale['body']['lines'][$index]['line_id'];
    }

    private static function karachi(int $daysAgo): array
    {
        $at = CarbonImmutable::now('Asia/Karachi')->subDays($daysAgo)->setTime(11, 0);

        return ['occurred_at' => $at->format('Y-m-d\TH:i:sP'), 'business_date' => $at->format('Y-m-d')];
    }

    public function test_RET_1_sale_posting_records_bill_and_lines(): void
    {
        $customer = $this->makeCustomer($this->acme, 'Imran');
        $this->setCreditLimit($customer, 1_000_000);
        $lineA = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 10, ['line_amount_paisa' => 1000, 'discount_paisa' => 100]);
        $lineB = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 5, ['line_amount_paisa' => 500]);
        $sale = $this->sale($this->w1, 1, [$lineA, $lineB], body: [
            'customer' => $this->existingCustomer($customer),
            'tenders' => [['method' => 'udhaar', 'amount_paisa' => 600], ['method' => 'cash', 'amount_paisa' => 800]],
        ]);
        $this->sendSale($this->w1, $sale)->assertOk();
        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);

        $bill = $this->saleBillOf($sale['doc_id']);
        $this->assertNotNull($bill, 'a posted sale has a sale_bills row');
        $this->assertSame(
            [(int) $this->documentOf($sale['doc_id'])->id, $this->w1['device_id'], $sale['receipt_number'], $customer, 1400, 600, false],
            [(int) $bill->document_id, (int) $bill->device_id, $bill->receipt_number, (int) $bill->customer_id, (int) $bill->total_paisa, (int) $bill->udhaar_paisa, (bool) $bill->voided],
        );

        $lines = [];
        foreach ($this->saleLinesOf($sale['doc_id']) as $l) {
            $lines[$l->line_id] = [(int) $l->product_id, (int) $l->pack_units, (int) $l->quantity_base_units, (int) $l->paid_paisa, (int) $l->cost_paisa, (int) $l->returned_base_units, (int) $l->returned_cost_paisa];
        }
        $this->assertSame([
            $lineA['line_id'] => [$this->product['product_id'], 10, 10, 900, 800, 0, 0],
            $lineB['line_id'] => [$this->product['product_id'], 10, 5, 500, 400, 0, 0],
        ], $lines, 'paid amount after discount, cost from the COGS facts');

        // A walk-in cash sale has no customer and no udhaar.
        $walkIn = $this->postSale($this->w1, 2, 2, 200);
        $this->assertSame([null, 0], [$this->saleBillOf($walkIn['doc_id'])->customer_id, (int) $this->saleBillOf($walkIn['doc_id'])->udhaar_paisa]);
    }

    /**
     * Sales posted before the returns tables existed get their bill and lines from a later
     * migration, as posting would have written them, so they can be returned (RET-1; owner
     * testing slice 12, 2026-12-15). Running it again adds nothing.
     */
    public function test_RET_1_sales_posted_before_returns_tables_are_backfilled(): void
    {
        $customer = $this->makeCustomer($this->acme, 'Imran');
        $this->setCreditLimit($customer, 1_000_000);
        $lineA = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 10, ['line_amount_paisa' => 1000, 'discount_paisa' => 100]);
        $lineB = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 5, ['line_amount_paisa' => 500]);
        $onKhata = $this->sale($this->w1, 1, [$lineA, $lineB], body: [
            'customer' => $this->existingCustomer($customer),
            'tenders' => [['method' => 'udhaar', 'amount_paisa' => 600], ['method' => 'cash', 'amount_paisa' => 800]],
        ]);
        $this->sendSale($this->w1, $onKhata)->assertOk();
        $walkIn = $this->postSale($this->w1, 2, 2, 200);
        $otherCounter = $this->postSale($this->w2, 1, 3, 300);

        $columns = 'b.tenant_id, b.legal_entity_id, b.branch_id, b.document_id, b.doc_id, b.device_id, b.receipt_number, b.occurred_at,
                    b.customer_id, b.total_paisa, b.udhaar_paisa, b.voided';
        $lineColumns = 'b.doc_id, l.line_id, l.product_id, l.batch_id, l.pack_units, l.quantity_base_units, l.paid_paisa, l.cost_paisa,
                        l.returned_base_units, l.returned_cost_paisa';
        $snapshot = fn () => [
            $this->fixture()->select("select {$columns} from sale_bills b order by b.doc_id"),
            $this->fixture()->select("select {$lineColumns} from sale_lines l join sale_bills b on b.tenant_id = l.tenant_id and b.id = l.sale_bill_id order by b.doc_id, l.line_id"),
        ];
        [$bills, $lines] = $snapshot();
        $this->assertCount(3, $bills);
        $this->assertCount(4, $lines);

        // As before the returns tables: two of the bills were never written; one already was.
        $migration = $this->backfillMigration();
        $this->fixture()->delete(
            'delete from sale_lines where sale_bill_id in (select id from sale_bills where doc_id in (?, ?))',
            [$onKhata['doc_id'], $otherCounter['doc_id']],
        );
        $this->fixture()->delete('delete from sale_bills where doc_id in (?, ?)', [$onKhata['doc_id'], $otherCounter['doc_id']]);
        $this->fixture()->table('migrations')->where('migration', $migration)->delete();

        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]), Artisan::output());

        $this->assertEquals([$bills, $lines], $snapshot(), 'the bills and lines are as posting writes them, with no duplicates');
        $this->assertNotNull($this->saleBillOf($walkIn['doc_id']));
    }

    private function backfillMigration(): string
    {
        $files = collect(glob(database_path('migrations/*.php')))
            ->map(fn (string $path) => basename($path, '.php'))
            ->filter(fn (string $name) => strcmp($name, '2026_12_15_000024_create_returns_tables') > 0 && str_contains($name, 'sale_bills'))
            ->values()
            ->all();
        $this->assertCount(1, $files, 'one migration after the returns tables, with "sale_bills" in its file name, backfills them');

        return $files[0];
    }

    public function test_RET_1_return_puts_units_into_quarantine_at_original_line_cost(): void
    {
        $sale = $this->postSale($this->w1, 1, 10, 1000);
        $line = $this->lineIdOf($sale);
        $this->assertSame(-10, $this->balance($this->acme, $this->product['product_id']));

        $first = $this->returnDoc($this->w1, 2, $sale, [$this->returnedLine($line, 3, 300)]);
        $this->sendSale($this->w1, $first)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');

        $this->assertSame('posted', $this->postingOf($first['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($first['doc_id']));
        $this->assertSame('return', $this->documentOf($first['doc_id'])->doc_type);
        $this->assertSame([['quarantine', 3]], $this->stockMovesOf($first['doc_id']), 'returned units go to quarantine, never saleable');
        $this->assertSame(3, $this->balance($this->acme, $this->product['product_id'], 'quarantine'));
        $this->assertSame(-10, $this->balance($this->acme, $this->product['product_id']));
        $this->assertSame([240], $this->factsOfDoc($first['doc_id'], 'COGS_REVERSAL'), 'floor(800 x 3 / 10)');

        $lots = $this->returnLinesOf($first['doc_id']);
        $this->assertCount(1, $lots);
        $this->assertSame(
            [$first['body']['returned_lines'][0]['line_id'], $line, $this->product['product_id'], 3, 240, 'quarantine', null],
            [$lots[0]->line_id, $lots[0]->original_line_id, (int) $lots[0]->product_id, (int) $lots[0]->quantity_base_units, (int) $lots[0]->cost_paisa, $lots[0]->state, $lots[0]->resolved_document_id],
        );
        $this->assertSame([3, 240], [(int) $this->saleLineRow($line)->returned_base_units, (int) $this->saleLineRow($line)->returned_cost_paisa]);

        // The last return of the line takes the remainder of the cost: 800 - 240.
        $rest = $this->returnDoc($this->w1, 3, $sale, [$this->returnedLine($line, 7, 700)]);
        $this->sendSale($this->w1, $rest)->assertOk();
        $this->assertSame('posted', $this->postingOf($rest['doc_id'])->status);
        $this->assertSame([560], $this->factsOfDoc($rest['doc_id'], 'COGS_REVERSAL'));
        $this->assertSame(10, $this->balance($this->acme, $this->product['product_id'], 'quarantine'));
        $this->assertSame([10, 800], [(int) $this->saleLineRow($line)->returned_base_units, (int) $this->saleLineRow($line)->returned_cost_paisa]);
    }

    public function test_RET_1_return_refund_tenders_and_khata_reduction(): void
    {
        $customer = $this->makeCustomer($this->acme, 'Imran');
        $this->setCreditLimit($customer, 1_000_000);
        $sale = $this->postSale($this->w1, 1, 10, 1000, [['method' => 'udhaar', 'amount_paisa' => 600], ['method' => 'cash', 'amount_paisa' => 400]], $customer);
        $this->assertSame(600, $this->khataBalance($customer));

        // The whole bill back: the udhaar part comes off the khata, the rest is paid in cash (Q-162).
        $return = $this->returnDoc($this->w1, 2, $sale, [$this->returnedLine($this->lineIdOf($sale), 10, 1000)], [
            'customer' => $this->existingCustomer($customer),
            'tenders' => [['method' => 'udhaar', 'amount_paisa' => -600], ['method' => 'cash', 'amount_paisa' => -400]],
        ]);
        $this->sendSale($this->w1, $return)->assertOk();

        $this->assertSame('posted', $this->postingOf($return['doc_id'])->status);
        $this->assertSame($customer, (int) $this->documentOf($return['doc_id'])->customer_id);
        $this->assertSame([-600], array_map(fn ($e) => (int) $e->amount_paisa, $this->khataEntriesOf($return['doc_id'])));
        $this->assertSame(0, $this->khataBalance($customer));
        $tenders = $this->tenderEntriesOf($return['doc_id']);
        $this->assertSame([['cash', -400, $return['shift_id']]], array_map(fn ($t) => [$t->method, (int) $t->amount_paisa, $t->shift_id], $tenders));

        // An udhaar refund with an unknown customer goes against the suspense customer, flagged.
        $other = $this->postSale($this->w1, 3, 2, 200);
        $unknown = $this->returnDoc($this->w1, 4, $other, [$this->returnedLine($this->lineIdOf($other), 2, 200)], [
            'customer' => $this->existingCustomer(999_999),
            'tenders' => [['method' => 'udhaar', 'amount_paisa' => -200]],
        ]);
        $this->sendSale($this->w1, $unknown)->assertOk();
        $this->assertSame('posted_flagged', $this->postingOf($unknown['doc_id'])->status);
        $this->assertContains('UNKNOWN_CUSTOMER', $this->flagsOf($unknown['doc_id']));
        $this->assertSame($this->suspenseCustomerId($this->acme), (int) $this->documentOf($unknown['doc_id'])->customer_id);
    }

    public function test_RET_1_return_held_until_original_sale_posts(): void
    {
        // W1's sale has not arrived yet when W2 returns against it (any counter's receipt, RET-1).
        $sale = $this->sale($this->w1, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 10, ['line_amount_paisa' => 1000])]);
        $return = $this->returnDoc($this->w2, 1, $sale, [$this->returnedLine($this->lineIdOf($sale), 4, 400)]);
        $this->sendSale($this->w2, $return)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');

        $posting = $this->postingOf($return['doc_id']);
        $this->assertSame(['held', null], [$posting->status, $posting->review_reason]);
        $this->assertNull($this->documentOf($return['doc_id']));
        $this->assertNull($this->balance($this->acme, $this->product['product_id'], 'quarantine'));

        // W2's later documents keep posting.
        $payout = $this->payout($this->w2, 2);
        $this->sendSale($this->w2, $payout)->assertOk();
        $this->assertSame('posted', $this->postingOf($payout['doc_id'])->status);

        // When the sale posts, the held return posts at once.
        $this->sendSale($this->w1, $sale)->assertOk();
        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($return['doc_id'])->status);
        $this->assertSame(4, $this->balance($this->acme, $this->product['product_id'], 'quarantine'));
        $this->assertSame([320], $this->factsOfDoc($return['doc_id'], 'COGS_REVERSAL'));

        // A return against a sale under review is held with HELD_DEPENDENT (TXN-1).
        $bad = $this->sale($this->w1, 2, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)]);
        $bad['body']['unexpected'] = true;
        $this->sendSale($this->w1, $bad)->assertOk();
        $this->assertSame('review', $this->postingOf($bad['doc_id'])->status);
        $dependent = $this->returnDoc($this->w2, 3, $bad, [$this->returnedLine($this->lineIdOf($bad), 1, 100)]);
        $this->sendSale($this->w2, $dependent)->assertOk();
        $held = $this->postingOf($dependent['doc_id']);
        $this->assertSame(['held', 'HELD_DEPENDENT'], [$held->status, $held->review_reason]);
    }

    public function test_RET_1_returns_above_sold_quantity_flagged_double_refund(): void
    {
        $sale = $this->postSale($this->w1, 1, 10, 1000);
        $line = $this->lineIdOf($sale);

        // Two counters each return 8 of the 10 units offline.
        $atW1 = $this->returnDoc($this->w1, 2, $sale, [$this->returnedLine($line, 8, 800)]);
        $atW2 = $this->returnDoc($this->w2, 1, $sale, [$this->returnedLine($line, 8, 800)]);
        $this->sendSale($this->w1, $atW1)->assertOk();
        $this->sendSale($this->w2, $atW2)->assertOk();

        $this->assertSame('posted', $this->postingOf($atW1['doc_id'])->status);
        $this->assertSame('posted_flagged', $this->postingOf($atW2['doc_id'])->status, 'the second still posts');
        $this->assertSame([[$atW2['body']['returned_lines'][0]['line_id'], 'DOUBLE_REFUND']], $this->lineFlagsOf($atW2['doc_id']));
        $this->assertSame(16, $this->balance($this->acme, $this->product['product_id'], 'quarantine'));
        $this->assertSame([640], $this->factsOfDoc($atW1['doc_id'], 'COGS_REVERSAL'));
        $this->assertSame([160], $this->factsOfDoc($atW2['doc_id'], 'COGS_REVERSAL'), 'the cost reversed never exceeds the line cost');
        $this->assertSame([16, 800], [(int) $this->saleLineRow($line)->returned_base_units, (int) $this->saleLineRow($line)->returned_cost_paisa]);
    }

    public function test_RET_1_exchange_is_one_document_with_return_and_new_lines(): void
    {
        $other = $this->makeProduct('Brufen 400mg', 10, 1500);
        $this->activateProduct($this->acme, $other, 1200);
        $sale = $this->postSale($this->w1, 1, 10, 1000);

        // 5 Panadol back (Rs 5), one strip of Brufen out (Rs 15): the customer pays Rs 10 in cash.
        $newLine = $this->saleLine($other['product_id'], $other['pack_id'], 10, ['line_amount_paisa' => 1500, 'pack_price_paisa' => 1500, 'pack_mrp_paisa' => 1500]);
        $exchange = $this->returnDoc($this->w1, 2, $sale, [$this->returnedLine($this->lineIdOf($sale), 5, 500)], ['new_lines' => [$newLine]]);
        $this->assertSame(1000, $exchange['body']['total_paisa']);
        $this->sendSale($this->w1, $exchange)->assertOk();

        $this->assertSame('posted', $this->postingOf($exchange['doc_id'])->status);
        $this->assertSame(1, (int) $this->fixture()->selectOne(
            'select count(*) as n from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ?',
            [$exchange['doc_id']],
        )->n, 'one document');
        $this->assertSame(5, $this->balance($this->acme, $this->product['product_id'], 'quarantine'));
        $this->assertSame(-10, $this->balance($this->acme, $other['product_id']));
        $this->assertSame([400], $this->factsOfDoc($exchange['doc_id'], 'COGS_REVERSAL'));
        $this->assertSame([1200], $this->factsOfDoc($exchange['doc_id'], 'COGS'));
        $this->assertSame([['cash', 1000]], array_map(fn ($t) => [$t->method, (int) $t->amount_paisa], $this->tenderEntriesOf($exchange['doc_id'])));

        // The new line can itself be returned later: the exchange is a bill too.
        $bill = $this->saleBillOf($exchange['doc_id']);
        $this->assertNotNull($bill);
        $this->assertSame([[$newLine['line_id'], 10, 1500]], array_map(fn ($l) => [$l->line_id, (int) $l->quantity_base_units, (int) $l->paid_paisa], $this->saleLinesOf($exchange['doc_id'])));
    }

    public function test_CAT_3_state_marks_bill_lines_of_items_not_in_the_catalog(): void
    {
        $catalog = $this->saleLine($this->product['product_id'], $this->product['pack_id'], 10);
        $item = $this->saleLine(0, 0, 2, ['item' => ['kind' => 'provisional', 'client_uuid' => (string) Str::uuid7(), 'name' => 'Herbal syrup']]);
        // A product the server does not know posts against the suspense product too, but is not a provisional item.
        $unknown = $this->saleLine(999_999_999, 999_999_999, 1);
        $this->sendSale($this->w1, $this->sale($this->w1, 1, [$catalog, $item, $unknown]))->assertOk();

        $lines = array_column($this->state($this->w2)->assertOk()->json('changes.bills.0.lines'), 'provisional', 'line_id');

        $this->assertEquals([$catalog['line_id'] => false, $item['line_id'] => true, $unknown['line_id'] => false], $lines);
    }

    public function test_RET_1_state_sends_store_bills_of_last_90_days_with_returned_quantities(): void
    {
        $recent = $this->postSale($this->w1, 1, 10, 1000, envelope: self::karachi(10));
        $this->postSale($this->w1, 2, 3, 300, envelope: self::karachi(91));

        $full = $this->state($this->w2)->assertOk();
        $this->assertSame(500_000, $full->json('offline_refund_cap_paisa'), 'default Rs 5,000');
        $bills = $full->json('changes.bills');
        $this->assertCount(1, $bills, 'only bills of the last 90 days');
        $this->assertSame([
            'doc_id' => $recent['doc_id'],
            'device_id' => $this->w1['device_id'],
            'receipt_number' => $recent['receipt_number'],
            'customer_id' => null,
            'total_paisa' => 1000,
            'udhaar_paisa' => 0,
            'voided' => false,
            'lines' => [[
                'line_id' => $this->lineIdOf($recent),
                'product_id' => $this->product['product_id'],
                'pack_units' => 10,
                'quantity_base_units' => 10,
                'paid_paisa' => 1000,
                'returned_base_units' => 0,
                'provisional' => false,
            ]],
        ], array_diff_key($bills[0], ['occurred_at' => true]));
        $this->assertSame(CarbonImmutable::parse(self::karachi(10)['occurred_at'])->getTimestamp(), CarbonImmutable::parse($bills[0]['occurred_at'])->getTimestamp());

        // Nothing changed: an incremental pull sends no bill; after a return, the bill again with its returned units.
        $cursor = $full->json('cursor');
        $this->assertSame([], $this->state($this->w2, $cursor)->json('changes.bills'));
        $return = $this->returnDoc($this->w1, 3, $recent, [$this->returnedLine($this->lineIdOf($recent), 4, 400)]);
        $this->sendSale($this->w1, $return)->assertOk();
        $again = $this->state($this->w2, $cursor)->assertOk()->json('changes.bills');
        $this->assertCount(1, $again);
        $this->assertSame([$recent['doc_id'], 4], [$again[0]['doc_id'], $again[0]['lines'][0]['returned_base_units']]);

        // Another store's bills are never sent.
        $bravo = $this->makeTenant('bravo');
        $this->assertSame([], $this->state($this->makeDevice($bravo, 'W1'))->json('changes.bills'));
    }

    public function test_RET_1_return_documents_failing_schema_go_to_review(): void
    {
        foreach (['return.schema.json' => 'return.v1.schema.json', 'sale_void.schema.json' => 'sale_void.v1.schema.json',
            'sale_cancel.schema.json' => 'sale_cancel.v1.schema.json', 'shift_close.v4.schema.json' => 'shift_close.v4.schema.json'] as $contract => $copy) {
            $this->assertFileExists(resource_path("contracts/{$copy}"));
            $this->assertSame(hash_file('sha256', base_path("../docs/contracts/{$contract}")), hash_file('sha256', resource_path("contracts/{$copy}")), $copy);
        }

        $sale = $this->postSale($this->w1, 1, 10, 1000);
        $line = $this->lineIdOf($sale);
        $cases = [
            'with a bill but no original' => fn ($s) => $this->returnDoc($this->w1, $s, $sale, [$this->returnedLine($line, 1, 100)], ['original' => null]),
            'returned line without its original line' => fn ($s) => $this->returnDoc($this->w1, $s, $sale, [array_diff_key($this->returnedLine($line, 1, 100), ['original_line_id' => 1])]),
            'no returned lines' => fn ($s) => $this->returnDoc($this->w1, $s, $sale, []),
            'card refund' => fn ($s) => $this->returnDoc($this->w1, $s, $sale, [$this->returnedLine($line, 1, 100)], ['tenders' => [['method' => 'card', 'amount_paisa' => -100, 'reference' => 'X1']]]),
            'zero tender' => fn ($s) => $this->returnDoc($this->w1, $s, $sale, [$this->returnedLine($line, 1, 100)], ['tenders' => [['method' => 'cash', 'amount_paisa' => 0]]]),
            'udhaar refund without a customer' => fn ($s) => $this->returnDoc($this->w1, $s, $sale, [$this->returnedLine($line, 1, 100)], ['tenders' => [['method' => 'udhaar', 'amount_paisa' => -100]]]),
            'without a bill and no approval' => fn ($s) => $this->noBillReturn($this->w1, $s, $this->product['product_id'], 1, 100, (string) Str::uuid7(), ['approval_id' => null]),
            'without a bill and no reason' => fn ($s) => $this->noBillReturn($this->w1, $s, $this->product['product_id'], 1, 100, (string) Str::uuid7(), ['reason' => 'because']),
            'void without approval' => fn ($s) => $this->reversalDoc($this->w1, $s, 'sale_void', $sale, [['method' => 'cash', 'amount_paisa' => -1000]]),
            'cancel with a positive refund' => fn ($s) => $this->reversalDoc($this->w1, $s, 'sale_cancel', $sale, [['method' => 'cash', 'amount_paisa' => 1000]]),
        ];
        $sequence = 2;
        foreach ($cases as $name => $make) {
            $doc = $make($sequence++);
            $doc['body'] = array_filter($doc['body'], fn ($v) => $v !== null);
            $this->sendSale($this->w1, $doc)->assertOk();
            $posting = $this->postingOf($doc['doc_id']);
            $this->assertSame(['review', 'UNDECODABLE'], [$posting->status, $posting->review_reason], $name);
        }
    }

    public function test_RET_2_return_without_bill_goes_to_quarantine_at_average_cost(): void
    {
        $counted = $this->makeProduct('Augmentin 625mg', 6, 6000);
        $this->counted($this->acme, $counted['product_id'], 60, 30_000);
        $manager = $this->userWithPin($this->acme, 'manager@acme.example', '4321', 'manager');
        $cashier = $this->userWithPin($this->acme, 'cashier@acme.example', '1111', 'cashier');
        $approval = $this->approvalId($this->w1, 'return_without_bill', $manager, '4321', $cashier);

        $return = $this->noBillReturn($this->w1, 1, $counted['product_id'], 4, 4000, $approval, ['cashier_user_id' => $cashier]);
        $this->sendSale($this->w1, $return)->assertOk();

        $this->assertSame('posted', $this->postingOf($return['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($return['doc_id']));
        $this->assertSame([['quarantine', 4]], $this->stockMovesOf($return['doc_id']), 'never saleable stock directly (RET-2)');
        $this->assertSame([2000], $this->factsOfDoc($return['doc_id'], 'COGS_REVERSAL'), 'at the average cost: 30,000 x 4 / 60');
        $lot = $this->returnLinesOf($return['doc_id'])[0];
        $this->assertSame([null, 4, 2000, 'quarantine'], [$lot->original_line_id, (int) $lot->quantity_base_units, (int) $lot->cost_paisa, $lot->state]);
        $this->assertCostState($this->acme, $counted['product_id'], 60, 30_000, message: 'quarantined stock is not in the cost state');
        $this->assertSame([['cash', -4000]], array_map(fn ($t) => [$t->method, (int) $t->amount_paisa], $this->tenderEntriesOf($return['doc_id'])));
        $this->assertSame((int) $this->documentOf($return['doc_id'])->id, (int) $this->approvalRow($approval)->used_by_document_id);
    }

    public function test_RET_2_return_without_bill_without_valid_approval_flagged(): void
    {
        $manager = $this->userWithPin($this->acme, 'manager@acme.example', '4321', 'manager');
        $cashier = $this->userWithPin($this->acme, 'cashier@acme.example', '1111', 'cashier');
        $used = $this->approvalId($this->w1, 'return_without_bill', $manager, '4321', $cashier);
        $forVoid = $this->approvalId($this->w1, 'void_bill', $manager, '4321', $cashier);
        $atW2 = $this->approvalId($this->w2, 'return_without_bill', $manager, '4321', $cashier);

        $first = $this->noBillReturn($this->w1, 1, $this->product['product_id'], 1, 100, $used, ['cashier_user_id' => $cashier]);
        $this->sendSale($this->w1, $first)->assertOk();
        $this->assertSame('posted', $this->postingOf($first['doc_id'])->status);

        $sequence = 2;
        foreach ([
            'unknown approval' => (string) Str::uuid7(),
            'approval already used' => $used,
            'approval for another action' => $forVoid,
            'approval given to another counter' => $atW2,
        ] as $name => $approval) {
            $doc = $this->noBillReturn($this->w1, $sequence++, $this->product['product_id'], 1, 100, $approval, ['cashier_user_id' => $cashier]);
            $this->sendSale($this->w1, $doc)->assertOk();
            $this->assertSame('posted_flagged', $this->postingOf($doc['doc_id'])->status, $name);
            $this->assertSame(['APPROVAL_MISSING'], $this->flagsOf($doc['doc_id']), $name);
        }
        $this->assertSame(5, $this->balance($this->acme, $this->product['product_id'], 'quarantine'), 'flagged returns still post');
    }

    public function test_RET_3_void_returns_remaining_units_to_saleable_and_refunds(): void
    {
        $counted = $this->makeProduct('Augmentin 625mg', 10, 1000);
        $this->counted($this->acme, $counted['product_id'], 100, 10_000);
        $customer = $this->makeCustomer($this->acme, 'Imran');
        $this->setCreditLimit($customer, 1_000_000);
        $owner = $this->userWithPin($this->acme, 'owner@acme.example', '9999', 'owner');
        $cashier = $this->userWithPin($this->acme, 'cashier@acme.example', '1111', 'cashier');

        $sale = $this->sale($this->w1, 1, [$this->saleLine($counted['product_id'], $counted['pack_id'], 10, ['line_amount_paisa' => 1000])], body: [
            'cashier_user_id' => $cashier,
            'customer' => $this->existingCustomer($customer),
            'tenders' => [['method' => 'udhaar', 'amount_paisa' => 300], ['method' => 'cash', 'amount_paisa' => 700]],
        ]);
        $this->sendSale($this->w1, $sale)->assertOk();
        $this->assertCostState($this->acme, $counted['product_id'], 90, 9_000);

        // Two units came back first (to quarantine), then the bill is voided.
        $return = $this->returnDoc($this->w1, 2, $sale, [$this->returnedLine($this->lineIdOf($sale), 2, 200)], [
            'customer' => $this->existingCustomer($customer),
            'tenders' => [['method' => 'udhaar', 'amount_paisa' => -200]],
        ]);
        $this->sendSale($this->w1, $return)->assertOk();

        $approval = $this->approvalId($this->w1, 'void_bill', $owner, '9999', $cashier);
        $void = $this->reversalDoc($this->w1, 3, 'sale_void', $sale, [['method' => 'udhaar', 'amount_paisa' => -100], ['method' => 'cash', 'amount_paisa' => -700]], $approval, [
            'cashier_user_id' => $cashier,
            'customer' => $this->existingCustomer($customer),
        ]);
        $this->sendSale($this->w1, $void)->assertOk();

        $this->assertSame('posted', $this->postingOf($void['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($void['doc_id']));
        $this->assertSame('sale_void', $this->documentOf($void['doc_id'])->doc_type);
        $this->assertSame([['saleable', 8]], $this->stockMovesOf($void['doc_id']), 'the units not yet returned go back to saleable');
        $this->assertSame([800], $this->factsOfDoc($void['doc_id'], 'COGS_REVERSAL'), 'the remainder of the line cost: 1,000 - 200');
        $this->assertCostState($this->acme, $counted['product_id'], 98, 9_800, message: 'back into the average at the original cost');
        $this->assertSame(0, $this->khataBalance($customer));
        $this->assertSame([['cash', -700]], array_map(fn ($t) => [$t->method, (int) $t->amount_paisa], $this->tenderEntriesOf($void['doc_id'])));
        $this->assertTrue((bool) $this->saleBillOf($sale['doc_id'])->voided);
        $this->assertSame(10, (int) $this->saleLineRow($this->lineIdOf($sale))->returned_base_units);

        // An approval given to the cashier themself is allowed and flagged (PRM-2, Q-162).
        $second = $this->postSale($this->w1, 4, 1, 100);
        $self = $this->approvalId($this->w1, 'void_bill', $owner, '9999', $owner);
        $selfVoid = $this->reversalDoc($this->w1, 5, 'sale_void', $second, [['method' => 'cash', 'amount_paisa' => -100]], $self, ['cashier_user_id' => $owner]);
        $this->sendSale($this->w1, $selfVoid)->assertOk();
        $this->assertSame(['posted_flagged', ['SELF_APPROVAL']], [$this->postingOf($selfVoid['doc_id'])->status, $this->flagsOf($selfVoid['doc_id'])]);
    }

    public function test_RET_3_cancel_of_unsynced_bill_posts_after_its_sale(): void
    {
        $sale = $this->sale($this->w1, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 10, ['line_amount_paisa' => 1000])]);
        $cancel = $this->reversalDoc($this->w1, 2, 'sale_cancel', $sale, [['method' => 'cash', 'amount_paisa' => -1000]]);

        // Both sync together, in one batch.
        $this->send($this->w1, [$this->item($this->w1, $sale), $this->item($this->w1, $cancel)])->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame('posted', $this->postingOf($cancel['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($cancel['doc_id']), 'no approval needed');
        $this->assertSame([['saleable', 10]], $this->stockMovesOf($cancel['doc_id']));
        $this->assertSame(0, $this->balance($this->acme, $this->product['product_id']));
        $this->assertSame([800], $this->factsOfDoc($cancel['doc_id'], 'COGS_REVERSAL'));
        $this->assertSame([['cash', -1000]], array_map(fn ($t) => [$t->method, (int) $t->amount_paisa], $this->tenderEntriesOf($cancel['doc_id'])));
        $this->assertTrue((bool) $this->saleBillOf($sale['doc_id'])->voided);

        // A cancellation of an already-cancelled bill reverses nothing more and is flagged.
        $again = $this->reversalDoc($this->w1, 3, 'sale_cancel', $sale, []);
        $this->sendSale($this->w1, $again)->assertOk();
        $this->assertSame('posted_flagged', $this->postingOf($again['doc_id'])->status);
        $this->assertSame([], $this->stockMovesOf($again['doc_id']));
        $this->assertContains('DOUBLE_REFUND', $this->flagsOf($again['doc_id']));
    }

    public function test_RET_3_ACC_4_void_and_cancel_give_back_a_rounded_bill_exactly(): void
    {
        $owner = $this->userWithPin($this->acme, 'owner@acme.example', '9999', 'owner');
        $cashier = $this->userWithPin($this->acme, 'cashier@acme.example', '1111', 'cashier');
        $lines = [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 10, ['line_amount_paisa' => 1075])];
        $rounded = ['tenders' => [['method' => 'cash', 'amount_paisa' => 1000]], 'cash_rounding_paisa' => -75, 'total_paisa' => 1000];
        $back = [['method' => 'cash', 'amount_paisa' => -1000]];

        $sale = $this->sale($this->w1, 1, $lines, body: $rounded);
        $this->sendSale($this->w1, $sale)->assertOk();
        $void = $this->reversalDoc($this->w1, 2, 'sale_void', $sale, $back, $this->approvalId($this->w1, 'void_bill', $owner, '9999', $cashier), ['cashier_user_id' => $cashier, 'cash_rounding_paisa' => 75]);
        $this->sendSale($this->w1, $void)->assertOk();

        $second = $this->sale($this->w1, 3, $lines, body: $rounded);
        $cancel = $this->reversalDoc($this->w1, 4, 'sale_cancel', $second, $back, null, ['cash_rounding_paisa' => 75]);
        $this->send($this->w1, [$this->item($this->w1, $second), $this->item($this->w1, $cancel)])->assertOk();

        foreach ([[$sale, $void], [$second, $cancel]] as [$bill, $reversal]) {
            $this->assertSame([], $this->flagsOf($reversal['doc_id']), 'the rounding explains the 75 paisa');
            $this->assertSame('posted', $this->postingOf($reversal['doc_id'])->status);
            $this->assertSame([-75], $this->factsOfDoc($bill['doc_id'], 'CASH_ROUNDING'));
            $this->assertSame([75], $this->factsOfDoc($reversal['doc_id'], 'CASH_ROUNDING'), 'the rounding of the bill is undone');
            $this->assertSame([['cash', -1000]], array_map(fn ($t) => [$t->method, (int) $t->amount_paisa], $this->tenderEntriesOf($reversal['doc_id'])));
        }
    }

    public function test_SYN_6_shift_close_v4_stored_with_refunds(): void
    {
        $body = [
            'cashier_user_id' => 7,
            'opened_at' => '2026-12-10T08:30:00+05:00',
            'opening_float_paisa' => 500_000,
            'expected_cash_paisa' => 560_000,
            'counted_cash_paisa' => 560_000,
            'variance_paisa' => 0,
            'tender_totals' => [['method' => 'cash', 'amount_paisa' => 100_000]],
            'sale_count' => 3,
            'payout_total_paisa' => 0,
            'refund_total_paisa' => 40_000,
            'closed_at' => '2026-12-10T21:00:00+05:00',
            'clock_confirmation' => null,
            'khata_payment_count' => 0,
            'khata_payment_totals' => [],
            'return_count' => 2,
            'void_count' => 1,
            'cancel_count' => 1,
            'khata_refund_total_paisa' => 15_000,
        ];
        $close = $this->shiftClose($this->w1, 1, $body, ['schema_version' => 4]);
        $this->sendSale($this->w1, $close)->assertOk();

        $this->assertSame('posted', $this->postingOf($close['doc_id'])->status);
        $closing = $this->fixture()->selectOne(
            'select s.* from shift_closings s join documents d on d.tenant_id = s.tenant_id and d.id = s.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ?',
            [$close['doc_id']],
        );
        $this->assertSame([40_000, 2, 1, 1, 15_000], [(int) $closing->refund_total_paisa, $closing->return_count, $closing->void_count, $closing->cancel_count, (int) $closing->khata_refund_total_paisa]);

        // Version 3 keeps refunds at 0 and the new columns null.
        $v3 = $body;
        unset($v3['return_count'], $v3['void_count'], $v3['cancel_count'], $v3['khata_refund_total_paisa']);
        $v3['refund_total_paisa'] = 0;
        $old = $this->shiftClose($this->w1, 2, $v3, ['schema_version' => 3]);
        $this->sendSale($this->w1, $old)->assertOk();
        $this->assertSame('posted', $this->postingOf($old['doc_id'])->status);
        $oldRow = $this->fixture()->selectOne(
            'select s.* from shift_closings s join documents d on d.tenant_id = s.tenant_id and d.id = s.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ?',
            [$old['doc_id']],
        );
        $this->assertSame([null, null, null, null], [$oldRow->return_count, $oldRow->void_count, $oldRow->cancel_count, $oldRow->khata_refund_total_paisa]);

        // Version 4 without the return counts goes to review.
        $bad = $this->shiftClose($this->w1, 3, $v3, ['schema_version' => 4]);
        $this->sendSale($this->w1, $bad)->assertOk();
        $this->assertSame(['review', 'UNDECODABLE'], [$this->postingOf($bad['doc_id'])->status, $this->postingOf($bad['doc_id'])->review_reason]);
    }
}

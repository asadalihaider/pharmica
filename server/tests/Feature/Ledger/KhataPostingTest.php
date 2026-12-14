<?php

namespace Tests\Feature\Ledger;

use App\Modules\Posting\DeviceStreamPoster;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\TestCase;

/**
 * The khata (customer credit) sub-ledger and the other sub-ledgers in the posting transaction
 * (ACC-1; core-tables.md sections 3, 12 to 15; flags.md CREDIT_LIMIT_EXCEEDED; Q-065, Q-068, Q-069).
 */
class KhataPostingTest extends TestCase
{
    use DeviceFixtures, LedgerFixtures;

    private const LEDGER_TABLES = ['khata_entries', 'khata_balances', 'tender_entries', 'shift_closings'];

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

    /** A sale of $quantity units at 100 paisa each with the given tenders and customer. */
    private function creditSale(int $sequence, int $quantity, array $tenders, ?array $customer, array $device = [], array $body = []): array
    {
        $body = array_replace(['tenders' => $tenders], $customer === null ? [] : ['customer' => $customer], $body);

        return $this->sale($device ?: $this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $quantity)], body: $body);
    }

    private function udhaar(int $amount): array
    {
        return ['method' => 'udhaar', 'amount_paisa' => $amount];
    }

    private function cash(int $amount): array
    {
        return ['method' => 'cash', 'amount_paisa' => $amount];
    }

    public function test_ACC_1_udhaar_tender_writes_khata_entry_and_balance(): void
    {
        $customer = $this->makeCustomer($this->acme);
        $this->setCreditLimit($customer, 100_000);
        $sale = $this->creditSale(1, 5, [$this->cash(200), $this->udhaar(300)], $this->existingCustomer($customer));

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $document = $this->documentOf($sale['doc_id']);
        $entries = $this->khataEntriesOf($sale['doc_id']);
        $this->assertCount(1, $entries);
        $entry = $entries[0];
        $this->assertSame([$customer, $document->id, 300], [$entry->customer_id, $entry->document_id, $entry->amount_paisa]);
        $this->assertSame(
            [$document->occurred_at, '2026-12-10', $document->posted_at],
            [$entry->occurred_at, $entry->business_date, $entry->posted_at],
        );
        $this->assertSame(300, $this->khataBalance($customer));

        // The udhaar part is not a tender entry; the cash part is.
        $this->assertSame([['cash', 200]], array_map(fn ($e) => [$e->method, $e->amount_paisa], $this->tenderEntriesOf($sale['doc_id'])));
    }

    public function test_ACC_1_khata_balance_accumulates_across_sales(): void
    {
        $bilal = $this->makeCustomer($this->acme, 'Bilal');
        $sana = $this->makeCustomer($this->acme, 'Sana');
        $this->setCreditLimit($bilal, 100_000);
        $this->setCreditLimit($sana, 100_000);

        $sales = [
            $this->creditSale(1, 3, [$this->udhaar(300)], $this->existingCustomer($bilal)),
            $this->creditSale(2, 4, [$this->cash(200), $this->udhaar(200)], $this->existingCustomer($bilal)),
            $this->creditSale(3, 9, [$this->udhaar(900)], $this->existingCustomer($sana)),
            // A sale with a customer but no udhaar leaves the khata alone.
            $this->creditSale(4, 1, [$this->cash(100)], $this->existingCustomer($bilal)),
        ];
        $this->sendSale($this->device, $sales[0])->assertOk();
        $this->assertSame(300, $this->khataBalance($bilal));
        $this->assertNull($this->khataBalance($sana));

        $this->send($this->device, array_map(fn ($s) => $this->item($this->device, $s), array_slice($sales, 1)))->assertOk();

        $this->assertSame(500, $this->khataBalance($bilal));
        $this->assertSame(900, $this->khataBalance($sana));
        $this->assertSame(3, $this->fixture()->table('khata_entries')->count());
        $this->assertSame([], $this->khataEntriesOf($sales[3]['doc_id']));
    }

    public function test_ACC_1_khata_balance_matches_sum_of_entries(): void
    {
        $customers = [];
        foreach (['Bilal', 'Sana', 'Imran'] as $name) {
            $customers[] = $id = $this->makeCustomer($this->acme, $name);
            $this->setCreditLimit($id, 5_000);
        }
        $offline = $this->newCustomer();
        $w2 = $this->makeDevice($this->acme, 'W2');

        $items = [[], []];
        foreach (range(1, 15) as $sequence) {
            $udhaar = ($sequence * 37) % 400 + 100;
            $customer = match ($sequence % 5) {
                0 => $offline,
                1 => $this->existingCustomer(424242), // unknown: the suspense customer's khata
                default => $this->existingCustomer($customers[$sequence % 3]),
            };
            $device = $sequence % 2 === 0 ? $w2 : $this->device;
            $quantity = intdiv($udhaar + 199, 100);
            $tenders = [$this->udhaar($udhaar)];
            if ($quantity * 100 > $udhaar) {
                $tenders[] = $this->cash($quantity * 100 - $udhaar);
            }
            $items[$sequence % 2][] = $this->item($device, $this->creditSale(intdiv($sequence + 1, 2), $quantity, $tenders, $customer, $device));
        }
        $this->send($this->device, $items[1])->assertOk();
        $this->send($w2, $items[0])->assertOk();

        $this->assertSame(15, $this->fixture()->table('khata_entries')->count());
        $drift = $this->fixture()->select(
            'select coalesce(b.customer_id, e.customer_id) as customer_id, b.balance_paisa, e.total
             from khata_balances b
             full join (select tenant_id, customer_id, sum(amount_paisa) as total from khata_entries group by 1, 2) e
               on e.tenant_id = b.tenant_id and e.customer_id = b.customer_id
             where b.balance_paisa is distinct from e.total'
        );
        $this->assertSame([], $drift);
        // Three existing customers, the suspense customer and the customer created offline.
        $this->assertSame(5, $this->fixture()->table('khata_balances')->count());
    }

    public function test_ACC_1_udhaar_over_credit_limit_flagged_and_still_posts(): void
    {
        $customer = $this->makeCustomer($this->acme);
        $this->setCreditLimit($customer, 1_000);

        $within = $this->creditSale(1, 6, [$this->udhaar(600)], $this->existingCustomer($customer));
        $over = $this->creditSale(2, 5, [$this->udhaar(500)], $this->existingCustomer($customer));
        // A customer created offline has a limit of 0 (Q-008, Q-069).
        $offline = $this->creditSale(3, 1, [$this->udhaar(100)], $this->newCustomer());
        $this->send($this->device, array_map(fn ($s) => $this->item($this->device, $s), [$within, $over, $offline]))->assertOk();

        $this->assertSame('posted', $this->postingOf($within['doc_id'])->status);
        foreach ([$over, $offline] as $sale) {
            $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status);
            $this->assertSame(['CREDIT_LIMIT_EXCEEDED'], $this->flagsOf($sale['doc_id']));
            $this->assertCount(1, $this->khataEntriesOf($sale['doc_id']), 'the udhaar is still on the khata');
        }
        $flag = $this->fixture()->selectOne("select line_id from document_flags where code = 'CREDIT_LIMIT_EXCEEDED' order by id limit 1");
        $this->assertNull($flag->line_id, 'a document-level flag');

        // The balance goes over the limit; nothing is refused or capped.
        $this->assertSame(1_100, $this->khataBalance($customer));
        $this->assertSame(-12, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_ACC_1_udhaar_within_credit_limit_not_flagged(): void
    {
        $customer = $this->makeCustomer($this->acme);
        $this->setCreditLimit($customer, 1_000);

        // 400 then 600 reaches the limit exactly: only a balance above the limit is flagged.
        $first = $this->creditSale(1, 4, [$this->udhaar(400)], $this->existingCustomer($customer));
        $second = $this->creditSale(2, 6, [$this->udhaar(600)], $this->existingCustomer($customer));
        // A cash sale for a customer at the limit takes nothing on credit.
        $cashOnly = $this->creditSale(3, 2, [$this->cash(200)], $this->existingCustomer($customer));
        $this->send($this->device, array_map(fn ($s) => $this->item($this->device, $s), [$first, $second, $cashOnly]))->assertOk();

        foreach ([$first, $second, $cashOnly] as $sale) {
            $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
            $this->assertSame([], $this->flagsOf($sale['doc_id']));
        }
        $this->assertSame(1_000, $this->khataBalance($customer));
    }

    public function test_ACC_1_udhaar_for_unknown_customer_goes_to_suspense_khata(): void
    {
        $sale = $this->creditSale(1, 3, [$this->udhaar(300)], $this->existingCustomer(424242));

        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertContains($this->postingOf($sale['doc_id'])->status, ['posted_flagged']);
        $this->assertContains('UNKNOWN_CUSTOMER', $this->flagsOf($sale['doc_id']));
        $suspense = $this->suspenseCustomerId($this->acme);
        $this->assertNotNull($suspense);
        $entries = $this->khataEntriesOf($sale['doc_id']);
        $this->assertCount(1, $entries);
        $this->assertSame([$suspense, 300], [$entries[0]->customer_id, $entries[0]->amount_paisa]);
        $this->assertSame(300, $this->khataBalance($suspense));
        $this->assertSame(0, $this->fixture()->table('customers')->where('id', 424242)->count());
    }

    public function test_ACC_1_offline_customer_created_at_posting(): void
    {
        // The device is in a second legal entity and branch; the customer takes the document's.
        $legalEntity2 = $this->fixture()->selectOne('insert into legal_entities (tenant_id) values (?) returning id', [$this->acme['tenant_id']])->id;
        $branch2 = $this->fixture()->selectOne(
            "insert into branches (tenant_id, legal_entity_id, code) values (?, ?, 'B2') returning id",
            [$this->acme['tenant_id'], $legalEntity2],
        )->id;
        $b2 = array_replace($this->acme, ['legal_entity_id' => $legalEntity2, 'branch_id' => $branch2]);
        $device = $this->makeDevice($b2, 'W1');
        $this->activateProduct($b2, $this->product);
        $uuid = (string) Str::uuid7();

        $sale = $this->creditSale(1, 2, [$this->cash(200)], $this->newCustomer($uuid, 'Ayesha Bibi', '03001234567'), $device);
        $this->sendSale($device, $sale)->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($sale['doc_id']));
        $created = $this->fixture()->select('select * from customers where client_uuid = ?', [$uuid]);
        $this->assertCount(1, $created);
        $this->assertSame(
            [$this->acme['tenant_id'], $legalEntity2, $branch2, 'Ayesha Bibi', '03001234567', 0, false],
            [$created[0]->tenant_id, $created[0]->legal_entity_id, $created[0]->branch_id, $created[0]->name, $created[0]->phone, $created[0]->credit_limit_paisa, $created[0]->is_suspense],
        );
        // Created in the posting transaction, with the document.
        $this->assertSame(
            $this->fixture()->selectOne('select xmin::text as x from documents')->x,
            $this->fixture()->selectOne('select xmin::text as x from customers where client_uuid = ?', [$uuid])->x,
        );
        $this->assertNull($this->suspenseCustomerId($this->acme));
    }

    public function test_ACC_1_offline_customer_reused_without_update(): void
    {
        $uuid = (string) Str::uuid7();
        $w2 = $this->makeDevice($this->acme, 'W2');

        $first = $this->creditSale(1, 1, [$this->cash(100)], $this->newCustomer($uuid, 'Ayesha', '03001234567'));
        // The same customer again, with changed details and udhaar, from this and another counter.
        $second = $this->creditSale(2, 2, [$this->udhaar(200)], $this->newCustomer($uuid, 'Ayesha Khan', '03219999999'));
        $third = $this->creditSale(1, 3, [$this->udhaar(300)], $this->newCustomer($uuid, 'A. Khan', '03000000000'), $w2);

        $this->send($this->device, [$this->item($this->device, $first), $this->item($this->device, $second)])->assertOk();
        $this->sendSale($w2, $third)->assertOk();

        $rows = $this->fixture()->select('select id, name, phone, credit_limit_paisa from customers where client_uuid = ?', [$uuid]);
        $this->assertCount(1, $rows);
        $this->assertSame(['Ayesha', '03001234567', 0], [$rows[0]->name, $rows[0]->phone, $rows[0]->credit_limit_paisa]);
        foreach ([$second, $third] as $sale) {
            $entries = $this->khataEntriesOf($sale['doc_id']);
            $this->assertCount(1, $entries);
            $this->assertSame($rows[0]->id, $entries[0]->customer_id);
            $this->assertNotContains('UNKNOWN_CUSTOMER', $this->flagsOf($sale['doc_id']));
        }
        $this->assertSame(500, $this->khataBalance($rows[0]->id));

        // The same client UUID in another tenant is another customer.
        $globex = $this->makeTenant('globex');
        $globexDevice = $this->makeDevice($globex, 'W1');
        $this->activateProduct($globex, $this->product);
        $theirs = $this->creditSale(1, 1, [$this->cash(100)], $this->newCustomer($uuid, 'Someone else', '03110000000'), $globexDevice);
        $this->sendSale($globexDevice, $theirs)->assertOk();
        $this->assertSame('posted', $this->postingOf($theirs['doc_id'])->status);
        $this->assertSame(2, $this->fixture()->table('customers')->where('client_uuid', $uuid)->count());
        $this->assertSame('Someone else', $this->fixture()->selectOne('select name from customers where client_uuid = ? and tenant_id = ?', [$uuid, $globex['tenant_id']])->name);
    }

    public function test_ACC_1_concurrent_postings_create_offline_customer_once(): void
    {
        $uuid = (string) Str::uuid7();
        $w2 = $this->makeDevice($this->acme, 'W2');
        $saleA = $this->creditSale(1, 1, [$this->cash(100)], $this->newCustomer($uuid, 'Ayesha', '03001234567'));
        $saleB = $this->creditSale(1, 2, [$this->cash(200)], $this->newCustomer($uuid, 'Ayesha', '03001234567'), $w2);
        Queue::fake();
        $this->sendSale($this->device, $saleA)->assertOk();
        $this->sendSale($w2, $saleB)->assertOk();

        // Each posting holds its transaction open for a second after inserting the customer, so
        // the other's get-or-create overlaps an uncommitted insert of the same client UUID.
        $this->fixture()->unprepared(<<<'SQL'
            CREATE FUNCTION test_slow_customer() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN PERFORM pg_sleep(1); RETURN NEW; END $$;
            CREATE TRIGGER test_slow_customer AFTER INSERT ON customers FOR EACH ROW EXECUTE FUNCTION test_slow_customer();
        SQL);

        try {
            $tenantId = $this->acme['tenant_id'];
            $this->concurrently(
                fn () => app(DeviceStreamPoster::class)->run($tenantId, $this->device['device_id'], 1),
                fn () => app(DeviceStreamPoster::class)->run($tenantId, $w2['device_id'], 1),
            );
        } finally {
            $this->fixture()->unprepared('DROP TRIGGER test_slow_customer ON customers; DROP FUNCTION test_slow_customer();');
        }

        // Both post at the first attempt and share one customer row.
        foreach ([$saleA, $saleB] as $sale) {
            $posting = $this->postingOf($sale['doc_id']);
            $this->assertSame(['posted', 1], [$posting->status, $posting->attempts]);
        }
        $this->assertSame(1, $this->fixture()->table('customers')->where('client_uuid', $uuid)->count());
    }

    public function test_ACC_1_sub_ledgers_roll_back_with_failed_posting(): void
    {
        $sequence = 0;
        foreach (['khata_balances', 'khata_entries', 'tender_entries', 'posting_facts'] as $table) {
            $uuid = (string) Str::uuid7();
            $sale = $this->creditSale(++$sequence, 5, [
                $this->cash(100),
                ['method' => 'card', 'amount_paisa' => 100, 'reference' => 'C-1'],
                $this->udhaar(296),
            ], $this->newCustomer($uuid, phone: '0300123456'.$sequence), body: ['cash_rounding_paisa' => -4, 'total_paisa' => 496]);

            $this->failLedgerWritesOn($table);
            try {
                $this->sendSale($this->device, $sale)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');

                $posting = $this->postingOf($sale['doc_id']);
                $this->assertSame(['pending', 1], [$posting->status, $posting->attempts], $table);
                $this->assertNull($this->documentOf($sale['doc_id']), $table);
                foreach ($this->rowsBefore as $t => $before) {
                    $this->assertSame($before, $this->fixture()->table($t)->count(), "{$t} after a failure on {$table}");
                }
                $this->assertSame(0, $this->fixture()->table('customers')->where('client_uuid', $uuid)->count(), "customer created offline rolled back ({$table})");
            } finally {
                $this->stopFailingLedgerWrites($table);
            }

            // Once the fault is gone, the sweeper posts it, every sub-ledger in one transaction.
            $this->artisan('inbox:sweep')->assertSuccessful();
            $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status, $table);
            $this->assertSame(['CREDIT_LIMIT_EXCEEDED'], $this->flagsOf($sale['doc_id']), $table);
            $document = $this->documentOf($sale['doc_id']);
            $customer = $this->fixture()->selectOne('select id from customers where client_uuid = ?', [$uuid])->id;
            $xids = $this->fixture()->select(
                'select xmin::text as x from documents where id = ?
                 union all select xmin::text from stock_movements where document_id = ?
                 union all select xmin::text from tender_entries where document_id = ?
                 union all select xmin::text from khata_entries where document_id = ?
                 union all select xmin::text from khata_balances where customer_id = ?
                 union all select xmin::text from customers where id = ?
                 union all select xmin::text from posting_facts where document_id = ?
                 union all select xmin::text from document_flags where document_id = ?
                 union all select xmin::text from document_postings where inbox_id = ?',
                [$document->id, $document->id, $document->id, $document->id, $customer, $customer, $document->id, $document->id, $document->inbox_id],
            );
            // The document, 1 movement, 2 tender entries, 1 khata entry, 1 balance, 1 customer, the CASH_ROUNDING fact, 1 flag, 1 posting.
            $this->assertGreaterThanOrEqual(10, count($xids), $table);
            $this->assertCount(1, $this->postingFactsOf($sale['doc_id'], 'CASH_ROUNDING'), $table);
            $this->assertCount(1, array_unique(array_column($xids, 'x')), "{$table}: all rows written by one transaction");
            $this->snapshotRowCounts();
        }
    }

    /** @var array<string, int> row counts of the ledger tables after the previous round */
    private array $rowsBefore = ['stock_movements' => 0, 'tender_entries' => 0, 'khata_entries' => 0, 'khata_balances' => 0, 'posting_facts' => 0, 'document_flags' => 0];

    private function snapshotRowCounts(): void
    {
        foreach (array_keys($this->rowsBefore) as $t) {
            $this->rowsBefore[$t] = $this->fixture()->table($t)->count();
        }
    }

    public function test_ACC_1_ledger_rows_carry_tenant_legal_entity_and_branch(): void
    {
        // The device sells in a second legal entity and branch of the tenant.
        $legalEntity2 = $this->fixture()->selectOne('insert into legal_entities (tenant_id) values (?) returning id', [$this->acme['tenant_id']])->id;
        $branch2 = $this->fixture()->selectOne(
            "insert into branches (tenant_id, legal_entity_id, code) values (?, ?, 'B2') returning id",
            [$this->acme['tenant_id'], $legalEntity2],
        )->id;
        $b2 = array_replace($this->acme, ['legal_entity_id' => $legalEntity2, 'branch_id' => $branch2]);
        $device = $this->makeDevice($b2, 'W1');
        $here = [$this->acme['tenant_id'], $legalEntity2, $branch2];

        // A customer of the device's own branch, and one created offline at this counter.
        $local = $this->fixture()->selectOne(
            'insert into customers (tenant_id, legal_entity_id, branch_id, name, credit_limit_paisa) values (?, ?, ?, ?, 100000) returning id',
            [$this->acme['tenant_id'], $legalEntity2, $branch2, 'Local'],
        )->id;
        $offlineUuid = (string) Str::uuid7();
        // A customer of the first branch: its balance row carries the customer's own columns.
        $elsewhere = $this->makeCustomer($this->acme, 'Elsewhere');
        $this->setCreditLimit($elsewhere, 100_000);

        $documents = [
            $this->creditSale(1, 5, [$this->cash(100), ['method' => 'card', 'amount_paisa' => 100, 'reference' => 'C-1'], $this->udhaar(296)], $this->existingCustomer($local), $device, ['cash_rounding_paisa' => -4, 'total_paisa' => 496]),
            $this->creditSale(2, 1, [$this->udhaar(100)], $this->newCustomer($offlineUuid), $device),
            $this->creditSale(3, 1, [$this->udhaar(100)], $this->existingCustomer($elsewhere), $device),
            $this->payout($device, 4),
            $this->shiftClose($device, 5),
        ];
        $this->send($device, array_map(fn ($d) => $this->item($device, $d), $documents))->assertOk();
        foreach ($documents as $d) {
            $this->assertContains($this->postingOf($d['doc_id'])->status, ['posted', 'posted_flagged'], $d['doc_type']);
        }

        $columns = fn (object $r) => [$r->tenant_id, $r->legal_entity_id, $r->branch_id];
        $offline = $this->fixture()->selectOne('select * from customers where client_uuid = ?', [$offlineUuid]);
        $this->assertSame($here, $columns($offline));

        foreach (['tender_entries', 'shift_closings', 'posting_facts'] as $table) {
            $rows = $this->fixture()->select("select * from {$table}");
            $this->assertNotEmpty($rows, $table);
            foreach ($rows as $row) {
                $this->assertSame($here, $columns($row), $table);
            }
        }
        $this->assertCount(3, $this->fixture()->select('select * from tender_entries'), 'cash, card and the pay-out');

        foreach ([$local, $offline->id] as $customer) {
            $this->assertSame($here, $columns($this->fixture()->selectOne('select * from khata_entries where customer_id = ?', [$customer])));
            $this->assertSame($here, $columns($this->fixture()->selectOne('select * from khata_balances where customer_id = ?', [$customer])));
        }
        $entry = $this->fixture()->selectOne('select * from khata_entries where customer_id = ?', [$elsewhere]);
        $this->assertSame($this->acme['tenant_id'], $entry->tenant_id);
        $this->assertSame(
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']],
            $columns($this->fixture()->selectOne('select * from khata_balances where customer_id = ?', [$elsewhere])),
            'khata_balances carries the tenancy columns of the customer',
        );
    }

    public function test_ACC_1_ledger_tables_insert_only_for_app_role(): void
    {
        foreach (['khata_entries', 'tender_entries', 'shift_closings'] as $table) {
            $grants = DB::selectOne(
                "select has_table_privilege(?, 'SELECT') as s, has_table_privilege(?, 'INSERT') as i,
                        has_table_privilege(?, 'UPDATE') as u, has_table_privilege(?, 'DELETE') as d,
                        has_table_privilege(?, 'TRUNCATE') as t",
                [$table, $table, $table, $table, $table],
            );
            $this->assertSame([true, true, false, false, false], [$grants->s, $grants->i, $grants->u, $grants->d, $grants->t], $table);
        }

        // The balance projection is updated in place, like stock_balances, but never deleted.
        $balances = DB::selectOne(
            "select has_table_privilege('khata_balances', 'INSERT') as i, has_table_privilege('khata_balances', 'UPDATE') as u,
                    has_table_privilege('khata_balances', 'DELETE') as d, has_table_privilege('khata_balances', 'TRUNCATE') as t"
        );
        $this->assertSame([true, true, false, false], [$balances->i, $balances->u, $balances->d, $balances->t]);

        // Posted rows cannot be changed by the application role, even inside a tenant transaction.
        $customer = $this->makeCustomer($this->acme);
        $this->setCreditLimit($customer, 100_000);
        $this->sendSale($this->device, $this->creditSale(1, 3, [$this->cash(100), $this->udhaar(200)], $this->existingCustomer($customer)))->assertOk();
        $this->assertSame(1, $this->fixture()->table('tender_entries')->count());

        foreach ([
            'update tender_entries set amount_paisa = 1',
            'delete from tender_entries',
            'update khata_entries set amount_paisa = 1',
            'delete from khata_entries',
            'delete from khata_balances',
        ] as $sql) {
            try {
                app(TenantTransaction::class)->run(new TenantContext(tenantId: $this->acme['tenant_id'], role: 'manager'), fn () => DB::statement($sql));
                $this->fail("The app role was allowed to run: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('42501', $e->getMessage(), $sql);
            }
        }
        $this->assertSame(200, $this->khataBalance($customer));
    }

    public function test_ACC_1_ledger_tables_isolated_by_tenant(): void
    {
        $tenants = [];
        foreach (['acme', 'globex'] as $slug) {
            $tenant = $slug === 'acme' ? $this->acme : $this->makeTenant($slug);
            $device = $slug === 'acme' ? $this->device : $this->makeDevice($tenant);
            $customer = $this->makeCustomer($tenant);
            $documents = [
                $this->creditSale(1, 3, [$this->cash(100), $this->udhaar(200)], $this->existingCustomer($customer), $device),
                $this->payout($device, 2),
                $this->shiftClose($device, 3),
            ];
            $this->send($device, array_map(fn ($d) => $this->item($device, $d), $documents))->assertOk();
            $tenants[$slug] = $tenant;
        }

        foreach (self::LEDGER_TABLES as $table) {
            $flags = $this->fixture()->selectOne(
                "select relrowsecurity, relforcerowsecurity from pg_class where oid = ('public.' || quote_ident(?))::regclass",
                [$table],
            );
            $this->assertTrue($flags->relrowsecurity && $flags->relforcerowsecurity, "{$table}: row-level security forced");
            $this->assertSame(2, (int) $this->fixture()->selectOne("select count(distinct tenant_id) as n from {$table}")->n, "{$table} fixture rows");

            // No tenant context: nothing visible.
            $this->assertSame([], DB::select("select * from {$table}"), "{$table} without context");
        }

        foreach ($tenants as $tenant) {
            app(TenantTransaction::class)->run(new TenantContext(tenantId: $tenant['tenant_id'], role: 'manager'), function () use ($tenant) {
                foreach (self::LEDGER_TABLES as $table) {
                    $this->assertEquals(
                        [(object) ['tenant_id' => $tenant['tenant_id']]],
                        DB::select("select distinct tenant_id from {$table}"),
                        "{$table} leaks another tenant's rows",
                    );
                }
            });
        }

        // A row naming another tenant cannot be written from this tenant's context.
        $this->expectException(QueryException::class);
        app(TenantTransaction::class)->run(new TenantContext(tenantId: $this->acme['tenant_id'], role: 'manager'), function () use ($tenants) {
            $g = $tenants['globex'];
            $document = $this->fixture()->selectOne('select id from documents where tenant_id = ? limit 1', [$g['tenant_id']])->id;
            DB::insert(
                "insert into tender_entries (tenant_id, legal_entity_id, branch_id, document_id, device_id, shift_id, method, amount_paisa, occurred_at, business_date, posted_at)
                 values (?, ?, ?, ?, 1, ?, 'cash', 100, now(), current_date, now())",
                [$g['tenant_id'], $g['legal_entity_id'], $g['branch_id'], $document, (string) Str::uuid7()],
            );
        });
    }
}

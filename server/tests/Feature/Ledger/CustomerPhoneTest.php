<?php

namespace Tests\Feature\Ledger;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\TestCase;
use Throwable;

/**
 * Slice 10: one customer per phone number, and a name on the bill (ACC-1; Q-128, Q-150;
 * core-tables.md `customers` and `documents`; sale.schema.json `customer`, `bill_name`).
 *
 * - `customers.phone` is digits only (`CHECK (phone ~ '^[0-9]+$')`), null when there is none, and
 *   unique per tenant when present (partial unique index on `(tenant_id, phone) WHERE phone IS NOT
 *   NULL`). Posting stores a new customer's phone by stripping every non-digit (no +92 rewriting,
 *   Q-150); a phone with no digits is stored as null.
 * - Posting a sale whose customer is `new` takes, in order: the row with its `client_uuid`, else
 *   the row with its phone (digits only), else a new row. A phone that already belongs to a
 *   customer posts against that customer, whose name and phone are not updated (Q-128, Q-069).
 * - The migration that makes the phone digits only and unique first lists the tenants and phone
 *   numbers held by more than one customer (compared as digits only) and stops without changing
 *   anything while any exist; they are merged by hand before it runs again.
 *   For the test, it is its own migration file, dated after 2026_12_14_000018, with `phone` in its
 *   file name. The test undoes what it did (drops the unique index and the CHECK on customers that
 *   mention `phone`, forgets it in `migrations`) and runs `migrate` again as the owner role.
 * - A sale's optional `bill_name` (1 to 80 characters) is accepted and kept as sent in the signed
 *   bytes (`inbox.raw_bytes`, Q-150); a longer one fails the sale schema (review, UNDECODABLE).
 */
class CustomerPhoneTest extends TestCase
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

    /** A customer row written by the fixture connection; returns customers.id. */
    private function customerWithPhone(array $tenant, string $name, ?string $phone, ?string $clientUuid = null): int
    {
        return $this->fixture()->selectOne(
            'insert into customers (tenant_id, legal_entity_id, branch_id, name, phone, client_uuid, credit_limit_paisa)
             values (?, ?, ?, ?, ?, ?, 0) returning id',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $name, $phone, $clientUuid],
        )->id;
    }

    /** A sale of $quantity units at 100 paisa each with these tenders and customer. */
    private function saleFor(int $sequence, int $quantity, array $tenders, ?array $customer, array $body = []): array
    {
        $body = array_replace(['tenders' => $tenders], $customer === null ? [] : ['customer' => $customer], $body);

        return $this->sale($this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], $quantity)], body: $body);
    }

    private function phoneOf(int $customerId): ?string
    {
        return $this->fixture()->selectOne('select phone from customers where id = ?', [$customerId])->phone;
    }

    private function rawBytesOf(string $docId): string
    {
        $raw = $this->fixture()->selectOne('select raw_bytes from inbox where doc_id = ?', [$docId])->raw_bytes;

        return is_resource($raw) ? stream_get_contents($raw) : (string) $raw;
    }

    public function test_ACC_1_customer_phone_stored_as_digits_only(): void
    {
        // Typed with spaces, dashes or a country code: only the digits are kept (no +92 rewriting).
        $cases = [
            ['Ayesha', '0300-123 4567', '03001234567'],
            ['Bilal', '+92 321 7654321', '923217654321'],
            ['Sana', '(042) 3575-1234', '04235751234'],
        ];
        $sequence = 0;
        foreach ($cases as [$name, $typed, $stored]) {
            $uuid = (string) Str::uuid7();
            $sale = $this->saleFor(++$sequence, 1, [$this->cash(100)], $this->newCustomer($uuid, $name, $typed));
            $this->sendSale($this->device, $sale)->assertOk();
            $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status, $typed);
            $row = $this->fixture()->selectOne('select phone from customers where client_uuid = ?', [$uuid]);
            $this->assertNotNull($row, "{$name} created at posting");
            $this->assertSame($stored, $row->phone, "{$typed} is stored as its digits");
        }

        // A phone with no digits at all is stored as null.
        $uuid = (string) Str::uuid7();
        $sale = $this->saleFor(++$sequence, 1, [$this->cash(100)], $this->newCustomer($uuid, 'Zainab', '—'));
        $this->sendSale($this->device, $sale)->assertOk();
        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertNull($this->fixture()->selectOne('select phone from customers where client_uuid = ?', [$uuid])->phone);

        // The table itself refuses anything but digits.
        foreach (['0300-1234567', '+923001234567', '0300 1234567', ''] as $bad) {
            try {
                $this->customerWithPhone($this->acme, 'Bad phone', $bad);
                $this->fail("customers.phone accepted '{$bad}'");
            } catch (QueryException $e) {
                $this->assertSame('23514', $e->getCode(), "check violation for '{$bad}': {$e->getMessage()}");
            }
        }
    }

    public function test_ACC_1_customer_phone_unique_per_tenant(): void
    {
        $bravo = $this->makeTenant('bravo');
        $this->customerWithPhone($this->acme, 'Imran Ali', '03001234567');

        try {
            $this->customerWithPhone($this->acme, 'Imran Ali Khan', '03001234567');
            $this->fail('two customers of one tenant share a phone');
        } catch (QueryException $e) {
            $this->assertSame('23505', $e->getCode(), "unique violation: {$e->getMessage()}");
        }

        // The same phone in another tenant is another customer.
        $this->customerWithPhone($bravo, 'Imran (Bravo)', '03001234567');

        // Customers without a phone are not unique.
        $this->customerWithPhone($this->acme, 'Walk-in regular', null);
        $this->customerWithPhone($this->acme, 'Another regular', null);

        $this->assertSame(1, $this->fixture()->table('customers')->where('tenant_id', $this->acme['tenant_id'])->where('phone', '03001234567')->count());
        $this->assertSame(1, $this->fixture()->table('customers')->where('tenant_id', $bravo['tenant_id'])->where('phone', '03001234567')->count());
        $this->assertSame(2, $this->fixture()->table('customers')->where('tenant_id', $this->acme['tenant_id'])->whereNull('phone')->count());
    }

    /** The slice 10 migration that makes customers.phone digits only and unique per tenant. */
    private function phoneMigration(): string
    {
        $files = collect(File::files(database_path('migrations')))
            ->map(fn ($f) => $f->getFilenameWithoutExtension())
            ->filter(fn (string $name) => strcmp($name, '2026_12_14_000018_add_name_to_tenants') > 0 && str_contains($name, 'phone'))
            ->values()
            ->all();
        $this->assertCount(1, $files, 'one migration, dated after 2026_12_14_000018, with "phone" in its file name, makes customers.phone digits only and unique');

        return $files[0];
    }

    /** @return list<string> definitions of the unique indexes on customers that cover phone */
    private function phoneIndexes(): array
    {
        return $this->fixture()->table('pg_indexes')
            ->where('schemaname', 'public')->where('tablename', 'customers')
            ->where('indexdef', 'ilike', '%unique%')->where('indexdef', 'ilike', '%phone%')
            ->pluck('indexname')->all();
    }

    /** @return list<string> CHECK constraints on customers that mention phone */
    private function phoneChecks(): array
    {
        return collect($this->fixture()->select(
            "select conname, pg_get_constraintdef(oid) as def from pg_constraint
             where conrelid = 'public.customers'::regclass and contype = 'c'",
        ))->filter(fn ($c) => str_contains($c->def, 'phone'))->pluck('conname')->all();
    }

    /** @return array{0: int, 1: string} exit code and everything the migrate command printed or threw */
    private function migrate(): array
    {
        try {
            $exit = Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);

            return [$exit, Artisan::output()];
        } catch (Throwable $e) {
            return [1, Artisan::output()."\n".$e->getMessage()];
        }
    }

    public function test_ACC_1_phone_migration_lists_duplicates_and_stops(): void
    {
        $migration = $this->phoneMigration();
        $this->assertNotEmpty($this->phoneIndexes(), 'the migration has made phones unique per tenant');

        // Back to the state before it: no unique phone index, no digits-only check, not applied.
        foreach ($this->phoneIndexes() as $index) {
            $this->fixture()->statement("DROP INDEX public.\"{$index}\"");
        }
        foreach ($this->phoneChecks() as $check) {
            $this->fixture()->statement("ALTER TABLE customers DROP CONSTRAINT \"{$check}\"");
        }
        $this->fixture()->table('migrations')->where('migration', $migration)->delete();

        try {
            $bravo = $this->makeTenant('bravo');
            // Two Acme customers hold the same number, written two ways; one more is fine.
            $imran = $this->customerWithPhone($this->acme, 'Imran Ali', '0300-1234567');
            $imranAgain = $this->customerWithPhone($this->acme, 'Imran A.', '03001234567');
            $sara = $this->customerWithPhone($this->acme, 'Sara Ahmed', '0321 4567890');
            // The same number in another tenant is not a duplicate.
            $bravoImran = $this->customerWithPhone($bravo, 'Imran (Bravo)', '03001234567');
            $before = $this->fixture()->select('select id, name, phone from customers order by id');

            [$exit, $text] = $this->migrate();

            $this->assertNotSame(0, $exit, "the migration ran with duplicate phones:\n{$text}");
            $this->assertStringContainsString('03001234567', $text, 'the duplicate phone is listed (as digits)');
            $this->assertTrue(
                str_contains($text, 'acme') || preg_match('/tenant\D{0,12}'.$this->acme['tenant_id'].'\b/i', $text) === 1,
                "the tenant holding it is listed:\n{$text}",
            );
            $this->assertStringNotContainsString('04567890', $text, 'a phone held once is not listed');

            // Stopped without changing anything.
            $this->assertEquals($before, $this->fixture()->select('select id, name, phone from customers order by id'));
            $this->assertSame([], $this->phoneIndexes());
            $this->assertFalse($this->fixture()->table('migrations')->where('migration', $migration)->exists());

            // Merged by hand: it runs, and phones are now digits only and unique per tenant.
            $this->fixture()->delete('delete from customers where id = ?', [$imranAgain]);
            [$exit, $text] = $this->migrate();
            $this->assertSame(0, $exit, "the migration did not run after the merge:\n{$text}");
            $this->assertTrue($this->fixture()->table('migrations')->where('migration', $migration)->exists());
            $this->assertSame('03001234567', $this->phoneOf($imran));
            $this->assertSame('03214567890', $this->phoneOf($sara));
            $this->assertSame('03001234567', $this->phoneOf($bravoImran));
            $this->assertNotEmpty($this->phoneIndexes());
            try {
                $this->customerWithPhone($this->acme, 'Imran again', '03001234567');
                $this->fail('a duplicate phone was accepted after the migration');
            } catch (QueryException $e) {
                $this->assertSame('23505', $e->getCode());
            }
        } finally {
            // Leave the database migrated for the other tests, whatever happened above.
            if (! $this->fixture()->table('migrations')->where('migration', $migration)->exists()) {
                $this->fixture()->statement('TRUNCATE customers RESTART IDENTITY CASCADE');
                $this->migrate();
            }
        }
    }

    public function test_ACC_1_offline_customer_with_existing_phone_posts_against_existing_customer(): void
    {
        $imran = $this->customerWithPhone($this->acme, 'Imran Ali', '03001234567');
        $this->setCreditLimit($imran, 100_000);
        $before = $this->fixture()->table('customers')->count();

        // Another counter created "Imran" offline with the same number, typed with a space.
        $uuid = (string) Str::uuid7();
        $first = $this->saleFor(1, 3, [$this->udhaar(300)], $this->newCustomer($uuid, 'Imran', '0300 1234567'));
        $this->sendSale($this->device, $first)->assertOk();

        $this->assertSame('posted', $this->postingOf($first['doc_id'])->status);
        $this->assertSame($before, $this->fixture()->table('customers')->count(), 'no new customer');
        $this->assertFalse($this->fixture()->table('customers')->where('client_uuid', $uuid)->exists());
        $entries = $this->khataEntriesOf($first['doc_id']);
        $this->assertCount(1, $entries);
        $this->assertSame([$imran, 300], [$entries[0]->customer_id, $entries[0]->amount_paisa]);
        $this->assertSame(300, $this->khataBalance($imran));
        $flags = $this->flagsOf($first['doc_id']);
        $this->assertNotContains('UNKNOWN_CUSTOMER', $flags);
        $this->assertNotContains('CREDIT_LIMIT_EXCEEDED', $flags, 'the existing customer\'s limit applies');

        // The existing customer's name and phone are not updated.
        $row = $this->fixture()->selectOne('select name, phone, client_uuid from customers where id = ?', [$imran]);
        $this->assertSame(['Imran Ali', '03001234567', null], [$row->name, $row->phone, $row->client_uuid]);

        // The device keeps sending the same new customer until it links: still the existing one.
        $second = $this->saleFor(2, 2, [$this->udhaar(200)], $this->newCustomer($uuid, 'Imran', '0300 1234567'));
        $this->sendSale($this->device, $second)->assertOk();
        $this->assertSame($imran, $this->khataEntriesOf($second['doc_id'])[0]->customer_id);
        $this->assertSame(500, $this->khataBalance($imran));
        $this->assertSame($before, $this->fixture()->table('customers')->count());

        // A document's client_uuid wins over its phone: an earlier offline customer keeps its sales.
        $ayeshaUuid = (string) Str::uuid7();
        $ayesha = $this->customerWithPhone($this->acme, 'Ayesha', '03111111111', $ayeshaUuid);
        $third = $this->saleFor(3, 1, [$this->udhaar(100)], $this->newCustomer($ayeshaUuid, 'Ayesha', '03001234567'));
        $this->sendSale($this->device, $third)->assertOk();
        $this->assertSame($ayesha, $this->khataEntriesOf($third['doc_id'])[0]->customer_id);
        $this->assertSame('03111111111', $this->phoneOf($ayesha));

        // A phone no one holds creates the customer as before.
        $newUuid = (string) Str::uuid7();
        $fourth = $this->saleFor(4, 1, [$this->cash(100)], $this->newCustomer($newUuid, 'Hina', '03339998888'));
        $this->sendSale($this->device, $fourth)->assertOk();
        $this->assertSame('03339998888', $this->fixture()->selectOne('select phone from customers where client_uuid = ?', [$newUuid])->phone);

        // Another tenant's customer with the same number is not used.
        $bravo = $this->makeTenant('bravo');
        $bravoDevice = $this->makeDevice($bravo, 'W1');
        $this->activateProduct($bravo, $this->product);
        $bravoUuid = (string) Str::uuid7();
        $theirs = $this->sale($bravoDevice, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)], body: [
            'customer' => $this->newCustomer($bravoUuid, 'Imran B', '03001234567'),
        ]);
        $this->sendSale($bravoDevice, $theirs)->assertOk();
        $this->assertSame('posted', $this->postingOf($theirs['doc_id'])->status);
        $created = $this->fixture()->selectOne('select tenant_id, phone from customers where client_uuid = ?', [$bravoUuid]);
        $this->assertSame([$bravo['tenant_id'], '03001234567'], [$created->tenant_id, $created->phone]);
    }

    public function test_ACC_1_sale_bill_name_accepted_and_kept_in_signed_bytes(): void
    {
        $imran = $this->customerWithPhone($this->acme, 'Imran Ali', '03001234567');
        $this->setCreditLimit($imran, 100_000);

        // A family member buys on Imran's khata; the bill carries her name.
        $sale = $this->saleFor(1, 2, [$this->udhaar(200)], $this->existingCustomer($imran), ['bill_name' => 'Nadia Imran']);
        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame([], $this->flagsOf($sale['doc_id']));
        $this->assertSame($imran, $this->khataEntriesOf($sale['doc_id'])[0]->customer_id, 'the bill still goes on the customer\'s khata');
        $raw = $this->rawBytesOf($sale['doc_id']);
        $this->assertSame($this->bytesOf($sale), $raw, 'the signed bytes are kept exactly as sent');
        $this->assertSame('Nadia Imran', json_decode($raw, true)['body']['bill_name']);

        // 80 characters (Urdu letters count as one each) is the most.
        $longest = str_repeat('ن', 80);
        $edge = $this->saleFor(2, 1, [$this->cash(100)], $this->existingCustomer($imran), ['bill_name' => $longest]);
        $this->sendSale($this->device, $edge)->assertOk();
        $this->assertSame('posted', $this->postingOf($edge['doc_id'])->status);
        $this->assertSame($longest, json_decode($this->rawBytesOf($edge['doc_id']), true)['body']['bill_name']);

        // 81 characters, or an empty name, fails the sale schema: review as undecodable.
        foreach ([3 => str_repeat('a', 81), 4 => ''] as $sequence => $bad) {
            $refused = $this->saleFor($sequence, 1, [$this->cash(100)], $this->existingCustomer($imran), ['bill_name' => $bad]);
            $this->sendSale($this->device, $refused)->assertOk();
            $posting = $this->postingOf($refused['doc_id']);
            $this->assertSame(['review', 'UNDECODABLE'], [$posting->status, $posting->review_reason], 'bill_name of '.mb_strlen($bad).' characters');
        }
    }

    private function cash(int $amount): array
    {
        return ['method' => 'cash', 'amount_paisa' => $amount];
    }

    private function udhaar(int $amount): array
    {
        return ['method' => 'udhaar', 'amount_paisa' => $amount];
    }
}

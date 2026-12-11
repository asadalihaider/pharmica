<?php

namespace Tests\Support;

use Illuminate\Support\Str;

/**
 * Reads the khata, tender and shift-closing sub-ledgers (ACC-1, ACC-4, SYN-6; core-tables.md
 * sections 12 to 15, Q-063 to Q-069) through the fixture connection. Use with SalesFixtures
 * (or DeviceFixtures), which builds and sends the documents.
 */
trait LedgerFixtures
{
    /** @return list<object> tender_entries rows of the document, in insert order */
    protected function tenderEntriesOf(string $docId): array
    {
        return $this->fixture()->select(
            'select t.* from tender_entries t
             join documents d on d.tenant_id = t.tenant_id and d.id = t.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? order by t.id',
            [$docId],
        );
    }

    /** @return list<object> khata_entries rows of the document, in insert order */
    protected function khataEntriesOf(string $docId): array
    {
        return $this->fixture()->select(
            'select k.* from khata_entries k
             join documents d on d.tenant_id = k.tenant_id and d.id = k.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? order by k.id',
            [$docId],
        );
    }

    /** The customer's khata_balances projection; null when it has no row. */
    protected function khataBalance(int $customerId): ?int
    {
        $row = $this->fixture()->selectOne('select balance_paisa as b from khata_balances where customer_id = ?', [$customerId]);

        return $row === null ? null : (int) $row->b;
    }

    protected function setCreditLimit(int $customerId, int $limitPaisa): void
    {
        $this->fixture()->update('update customers set credit_limit_paisa = ? where id = ?', [$limitPaisa, $customerId]);
    }

    /** A customer created offline, as it travels inline in a sale (sale.schema.json, Q-008). */
    protected function newCustomer(?string $clientUuid = null, string $name = 'Ayesha', string $phone = '03001234567'): array
    {
        return ['kind' => 'new', 'client_uuid' => $clientUuid ?? (string) Str::uuid7(), 'name' => $name, 'phone' => $phone];
    }

    protected function existingCustomer(int $customerId): array
    {
        return ['kind' => 'existing', 'customer_id' => $customerId];
    }

    /** @return list<object> posting_facts rows of the document, optionally of one category, in insert order */
    protected function postingFactsOf(string $docId, ?string $category = null): array
    {
        return $this->fixture()->select(
            'select f.* from posting_facts f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? and (?::text is null or f.category = ?::text) order by f.id',
            [$docId, $category, $category],
        );
    }

    protected function suspenseCustomerId(array $tenant): ?int
    {
        return $this->fixture()->selectOne('select id from customers where tenant_id = ? and is_suspense', [$tenant['tenant_id']])?->id;
    }

    /** Makes writes to a table fail inside the posting transaction when the condition holds. */
    protected function failLedgerWritesOn(string $table, string $condition = 'true'): void
    {
        $this->fixture()->unprepared(<<<SQL
            CREATE FUNCTION test_fail_ledger_write() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$condition} THEN RAISE EXCEPTION 'injected failure'; END IF;
                RETURN NEW;
            END \$\$;
            CREATE TRIGGER test_fail_ledger_write BEFORE INSERT OR UPDATE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION test_fail_ledger_write();
        SQL);
    }

    protected function stopFailingLedgerWrites(string $table): void
    {
        $this->fixture()->unprepared("DROP TRIGGER IF EXISTS test_fail_ledger_write ON {$table}; DROP FUNCTION IF EXISTS test_fail_ledger_write();");
    }
}

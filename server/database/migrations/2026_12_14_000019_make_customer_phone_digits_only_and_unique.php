<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 10, one customer per phone number (ACC-1, Q-128, Q-150; core-tables.md customers):
 * customers.phone is digits only (non-digits stripped, no +92 rewriting; a phone with no digits
 * becomes null) and unique per tenant when present.
 *
 * First the tenants and phone numbers held by more than one customer (compared as digits only)
 * are listed, and the migration stops without changing anything while any exist: they are merged
 * by hand before it runs again (Q-128). It runs in one transaction, so the stop undoes the
 * row-level security lift below too.
 */
return new class extends Migration
{
    public function up(): void
    {
        // FORCE row-level security hides every row from the owner without a tenant set; lift it
        // for this migration only, in this same transaction.
        DB::unprepared('ALTER TABLE customers NO FORCE ROW LEVEL SECURITY; ALTER TABLE tenants NO FORCE ROW LEVEL SECURITY;');

        $duplicates = DB::select(
            "select c.tenant_id, t.slug, regexp_replace(c.phone, '[^0-9]', '', 'g') as digits,
                    count(*) as customers, string_agg(c.id::text, ', ' order by c.id) as ids
             from customers c join tenants t on t.id = c.tenant_id
             where c.phone is not null and regexp_replace(c.phone, '[^0-9]', '', 'g') <> ''
             group by c.tenant_id, t.slug, regexp_replace(c.phone, '[^0-9]', '', 'g')
             having count(*) > 1
             order by c.tenant_id, digits",
        );

        if ($duplicates !== []) {
            $lines = array_map(
                fn (object $d) => "tenant {$d->tenant_id} ({$d->slug}): phone {$d->digits} is held by {$d->customers} customers (IDs {$d->ids})",
                $duplicates,
            );

            throw new RuntimeException(
                "Customers share a phone number. Merge them by hand, then run the migration again. Nothing was changed.\n"
                .implode("\n", $lines),
            );
        }

        DB::unprepared(<<<'SQL'
            UPDATE customers
               SET phone = nullif(regexp_replace(phone, '[^0-9]', '', 'g'), '')
             WHERE phone IS NOT NULL AND phone !~ '^[0-9]+$';

            ALTER TABLE customers ADD CONSTRAINT customers_phone_digits_only CHECK (phone ~ '^[0-9]+$');
            CREATE UNIQUE INDEX customers_phone_unique ON customers (tenant_id, phone) WHERE phone IS NOT NULL;

            ALTER TABLE customers FORCE ROW LEVEL SECURITY;
            ALTER TABLE tenants FORCE ROW LEVEL SECURITY;
        SQL);
    }
};

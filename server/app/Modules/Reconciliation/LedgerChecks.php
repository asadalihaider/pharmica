<?php

namespace App\Modules\Reconciliation;

use App\Modules\Register\Controlled;
use Illuminate\Database\Connection;

/**
 * The reconciliation checks other than stock value (ACC-2; Q-037, Q-183; core-tables.md section
 * 19e), for one branch. Each returns its differences as subject, expected (worked out from the
 * source documents or movements, or for lots the stock balance), found (what is stored) and
 * details. They read only and never correct.
 */
final class LedgerChecks
{
    /** Each stock_balances row against the sum of its movements (STK-1). */
    public function stockQuantity(Connection $db, object $branch): array
    {
        $rows = $db->select(
            'select coalesce(b.product_id, m.product_id) as product_id, coalesce(b.stock_state, m.stock_state) as stock_state,
                    coalesce(b.quantity_base_units, 0) as balance, coalesce(m.quantity, 0) as movements
             from (select product_id, stock_state, quantity_base_units from stock_balances where tenant_id = ? and branch_id = ?) b
             full join (select product_id, stock_state, sum(quantity_base_units)::bigint as quantity from stock_movements
                        where tenant_id = ? and branch_id = ? group by product_id, stock_state) m
               on m.product_id = b.product_id and m.stock_state = b.stock_state
             where coalesce(b.quantity_base_units, 0) <> coalesce(m.quantity, 0)
             order by 1, 2',
            [$branch->tenant_id, $branch->id, $branch->tenant_id, $branch->id],
        );

        return array_map(fn ($r) => self::difference("product {$r->product_id} {$r->stock_state}", $r->movements, $r->balance), $rows);
    }

    /** Each controlled product's last register balance against its stock on the shelf and in quarantine (SAF-4). */
    public function register(Connection $db, object $branch): array
    {
        $rows = $db->select(
            "select r.product_id, r.balance_base_units as found, coalesce(sum(b.quantity_base_units), 0)::bigint as expected
             from register_balances(?) r
             left join stock_balances b on b.tenant_id = ? and b.branch_id = ? and b.product_id = r.product_id and b.stock_state in ('saleable', 'quarantine')
             where r.product_id in (".Controlled::SQL.')
             group by r.product_id, r.balance_base_units
             having coalesce(sum(b.quantity_base_units), 0) <> r.balance_base_units order by 1',
            [$branch->id, $branch->tenant_id, $branch->id],
        );

        return array_map(fn ($r) => self::difference("product {$r->product_id}", $r->expected, $r->found), $rows);
    }

    /**
     * Per product, the quarantine balance against the units of lots still in quarantine, and the
     * with_supplier balance against the open units of returns to a distributor.
     */
    public function lots(Connection $db, object $branch): array
    {
        $b = [$branch->tenant_id, $branch->id];
        $rows = $db->select(
            "with held as (
                 select product_id, 'quarantine' as stock_state, sum(quantity_base_units)::bigint as units
                 from return_lines where tenant_id = ? and branch_id = ? and state = 'quarantine' group by product_id
                 union all
                 select l.product_id, 'with_supplier', sum(l.units_base_units - coalesce(s.units, 0))::bigint
                 from supplier_return_lines l
                 left join (select supplier_return_line_id, sum(units_base_units) as units from supplier_return_settlements
                            where tenant_id = ? and branch_id = ? group by supplier_return_line_id) s on s.supplier_return_line_id = l.id
                 where l.tenant_id = ? and l.branch_id = ? group by l.product_id
             ),
             balances as (
                 select product_id, stock_state, quantity_base_units as units from stock_balances
                 where tenant_id = ? and branch_id = ? and stock_state in ('quarantine', 'with_supplier')
             )
             select coalesce(b.product_id, h.product_id) as product_id, coalesce(b.stock_state, h.stock_state) as stock_state,
                    coalesce(b.units, 0) as balance, coalesce(h.units, 0) as held
             from balances b full join held h on h.product_id = b.product_id and h.stock_state = b.stock_state
             where coalesce(b.units, 0) <> coalesce(h.units, 0)
             order by 1, 2",
            [...$b, ...$b, ...$b, ...$b],
        );

        return array_map(fn ($r) => self::difference("product {$r->product_id} {$r->stock_state}", $r->balance, $r->held), $rows);
    }

    /**
     * Each khata_balances row against the sum of its entries, then each document's entries against
     * the document: its udhaar tenders, or minus a khata payment's amount.
     */
    public function khata(Connection $db, object $branch): array
    {
        $balances = $db->select(
            'select coalesce(b.customer_id, e.customer_id) as customer_id, coalesce(b.balance_paisa, 0) as balance, coalesce(e.amount, 0) as entries
             from (select customer_id, balance_paisa from khata_balances where tenant_id = ? and branch_id = ?) b
             full join (select customer_id, sum(amount_paisa)::bigint as amount from khata_entries k
                        where tenant_id = ? and exists (select 1 from customers c where c.tenant_id = k.tenant_id and c.id = k.customer_id and c.branch_id = ?)
                        group by customer_id) e on e.customer_id = b.customer_id
             where coalesce(b.balance_paisa, 0) <> coalesce(e.amount, 0)
             order by 1',
            [$branch->tenant_id, $branch->id, $branch->tenant_id, $branch->id],
        );
        $differences = array_map(fn ($r) => self::difference("customer {$r->customer_id}", $r->entries, $r->balance), $balances);

        $documents = $db->select(
            "select d.id, coalesce(src.amount, 0) as expected, coalesce(e.amount, 0) as found
             from documents d
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             left join lateral (
                 select case when d.doc_type = 'khata_payment' then -((signed_document(i.id) -> 'body' ->> 'amount_paisa')::bigint)
                             else (select coalesce(sum((t ->> 'amount_paisa')::bigint), 0) from jsonb_array_elements(signed_document(i.id) -> 'body' -> 'tenders') t
                                   where t ->> 'method' = 'udhaar') end as amount
             ) src on true
             left join (select document_id, sum(amount_paisa)::bigint as amount from khata_entries where tenant_id = ? group by document_id) e on e.document_id = d.id
             where d.tenant_id = ? and d.branch_id = ? and d.doc_type in ('sale', 'return', 'sale_void', 'sale_cancel', 'khata_payment')
               and coalesce(src.amount, 0) <> coalesce(e.amount, 0)
             order by d.id",
            [$branch->tenant_id, $branch->tenant_id, $branch->id],
        );

        return [...$differences, ...array_map(fn ($r) => self::difference("document {$r->id}", $r->expected, $r->found), $documents)];
    }

    /**
     * Each supplier_balances row against the sum of its entries, then each purchase's, credit's and
     * payment's entries against the document (Q-182).
     */
    public function distributor(Connection $db, object $branch): array
    {
        $balances = $db->select(
            'select coalesce(b.supplier_id, e.supplier_id) as supplier_id, coalesce(b.balance_paisa, 0) as balance, coalesce(e.amount, 0) as entries
             from (select supplier_id, balance_paisa from supplier_balances where tenant_id = ? and branch_id = ?) b
             full join (select supplier_id, sum(amount_paisa)::bigint as amount from supplier_entries s
                        where tenant_id = ? and exists (select 1 from suppliers p where p.tenant_id = s.tenant_id and p.id = s.supplier_id and p.branch_id = ?)
                        group by supplier_id) e on e.supplier_id = b.supplier_id
             where coalesce(b.balance_paisa, 0) <> coalesce(e.amount, 0)
             order by 1',
            [$branch->tenant_id, $branch->id, $branch->tenant_id, $branch->id],
        );
        $differences = array_map(fn ($r) => self::difference("supplier {$r->supplier_id}", $r->entries, $r->balance), $balances);

        $documents = $db->select(
            "with source as (
                 select i.document_id, sum(l.billed_packs::bigint * l.rate_paisa - l.discount_paisa + l.tax_paisa)::bigint as amount
                 from supplier_invoices i join supplier_invoice_lines l on l.tenant_id = i.tenant_id and l.supplier_invoice_id = i.id
                 where i.tenant_id = ? and i.branch_id = ? group by i.document_id
                 union all
                 select document_id, -sum(credit_paisa)::bigint from supplier_return_settlements
                 where tenant_id = ? and branch_id = ? and kind = 'credit' group by document_id
                 union all
                 select document_id, -amount_paisa from supplier_payments where tenant_id = ? and branch_id = ?
             ),
             entries as (
                 select document_id, sum(amount_paisa)::bigint as amount from supplier_entries where tenant_id = ? and branch_id = ? group by document_id
             )
             select coalesce(s.document_id, e.document_id) as document_id, coalesce(s.amount, 0) as expected, coalesce(e.amount, 0) as found
             from source s full join entries e on e.document_id = s.document_id
             where coalesce(s.amount, 0) <> coalesce(e.amount, 0)
             order by 1",
            [$branch->tenant_id, $branch->id, $branch->tenant_id, $branch->id, $branch->tenant_id, $branch->id, $branch->tenant_id, $branch->id],
        );

        return [...$differences, ...array_map(fn ($r) => self::difference("document {$r->document_id}", $r->expected, $r->found), $documents)];
    }

    /**
     * Each posted shift closing against its shift's posted documents (SYN-6, ACC-4): expected cash
     * against the opening float plus the shift's cash entries; each sale tender method against the
     * shift's sale and exchange tenders (udhaar from the khata entries); each khata payment method;
     * and the number of sales.
     */
    public function shiftClosing(Connection $db, object $branch): array
    {
        $closings = $db->select(
            'select device_id, shift_id::text as shift_id, opening_float_paisa, expected_cash_paisa, tender_totals, khata_payment_totals, sale_count
             from shift_closings where tenant_id = ? and branch_id = ? order by id',
            [$branch->tenant_id, $branch->id],
        );
        $differences = [];

        foreach ($closings as $closing) {
            $documents = $db->select(
                "select d.id, d.doc_type from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
                 where d.tenant_id = ? and i.device_id = ? and signed_document(i.id) ->> 'shift_id' = ?",
                [$branch->tenant_id, $closing->device_id, $closing->shift_id],
            );
            $ids = array_map(fn ($d) => (int) $d->id, $documents);
            $byType = fn (array $types) => array_values(array_map(fn ($d) => (int) $d->id, array_filter($documents, fn ($d) => in_array($d->doc_type, $types, true))));
            $subject = "shift {$closing->shift_id}";

            $cash = (int) $closing->opening_float_paisa + $this->sum($db, 'tender_entries', "method = 'cash'", $branch, $ids);
            if ($cash !== (int) $closing->expected_cash_paisa) {
                $differences[] = self::difference("{$subject} expected cash", $cash, $closing->expected_cash_paisa);
            }

            $selling = $byType(['sale', 'return']);
            $computed = [];
            foreach ($db->select(
                'select method, sum(amount_paisa)::bigint as amount from tender_entries
                 where tenant_id = ? and document_id = any(?::bigint[]) and amount_paisa > 0 group by method',
                [$branch->tenant_id, self::array($selling)],
            ) as $t) {
                $computed[$t->method] = (int) $t->amount;
            }
            $udhaar = $this->sum($db, 'khata_entries', 'amount_paisa > 0', $branch, $selling);
            if ($udhaar !== 0) {
                $computed['udhaar'] = $udhaar;
            }
            $differences = [...$differences, ...$this->byMethod($subject, $computed, json_decode($closing->tender_totals, true))];

            if ($closing->khata_payment_totals !== null) {
                $payments = [];
                foreach ($db->select(
                    'select method, sum(amount_paisa)::bigint as amount from tender_entries where tenant_id = ? and document_id = any(?::bigint[]) group by method',
                    [$branch->tenant_id, self::array($byType(['khata_payment']))],
                ) as $t) {
                    $payments[$t->method] = (int) $t->amount;
                }
                $differences = [...$differences, ...$this->byMethod("{$subject} khata payments", $payments, json_decode($closing->khata_payment_totals, true))];
            }

            $sales = count($byType(['sale']));
            if ($sales !== (int) $closing->sale_count) {
                $differences[] = self::difference("{$subject} sale count", $sales, $closing->sale_count);
            }
        }

        return $differences;
    }

    /**
     * @param  array<string, int>  $computed
     * @param  list<array{method: string, amount_paisa: int}>  $sent
     */
    private function byMethod(string $subject, array $computed, array $sent): array
    {
        $closing = [];
        foreach ($sent as $t) {
            $closing[$t['method']] = ($closing[$t['method']] ?? 0) + (int) $t['amount_paisa'];
        }
        $differences = [];
        $methods = array_unique([...array_keys($closing), ...array_keys($computed)]);
        foreach ($methods as $method) {
            if (($computed[$method] ?? 0) !== ($closing[$method] ?? 0)) {
                $differences[] = self::difference("{$subject} {$method}", $computed[$method] ?? 0, $closing[$method] ?? 0);
            }
        }

        return $differences;
    }

    /**
     * The sum of a ledger's amounts for the documents, under a condition of the code's own.
     *
     * @param  list<int>  $ids
     */
    private function sum(Connection $db, string $table, string $condition, object $branch, array $ids): int
    {
        return (int) $db->selectOne(
            "select coalesce(sum(amount_paisa), 0) as total from {$table} where tenant_id = ? and document_id = any(?::bigint[]) and {$condition}",
            [$branch->tenant_id, self::array($ids)],
        )->total;
    }

    /** @param  list<int>  $ids */
    private static function array(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }

    /** @return array{subject: string, expected: string, found: string, details: array} */
    private static function difference(string $subject, int|string $expected, int|string $found): array
    {
        return ['subject' => $subject, 'expected' => (string) (int) $expected, 'found' => (string) (int) $found, 'details' => []];
    }
}

<?php

namespace App\Modules\Register;

use App\Modules\Audit\Audit;
use App\Modules\Prescriptions\PrescriptionAccess;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Reading the controlled register on the web (SAF-4, SAF-5, STK-7, PRM-5; Q-245, Q-246;
 * core-tables.md section 19k), for the user's branch, by a QP, manager or owner, in the caller's
 * tenant transaction. The list carries no patient detail. A printout does, and is an audit event.
 */
final class RegisterBook
{
    public const MAX_PRINT_DAYS = 31;

    /** An entry with its medicine, batch and document; `new_line` when it is a line sold in an exchange. */
    private const ENTRY = <<<'SQL'
        select e.id, e.number, e.kind, e.quantity_base_units, e.missing_base_units, e.balance_base_units, e.counted, e.late, e.reissued,
               e.occurred_at, e.numbered_at, p.brand_name as medicine, p.manufacturer, d.doc_type,
               s.document ->> 'receipt_number' as receipt_number,
               coalesce((s.document #> '{body,new_lines}') @> jsonb_build_array(jsonb_build_object('line_id', e.line_id)), false) as new_line,
               coalesce(b.number, (select l #>> '{batch,number}'
                  from jsonb_array_elements(coalesce(s.document #> '{body,lines}', '[]') || coalesce(s.document #> '{body,new_lines}', '[]')) l
                  where l ->> 'line_id' = e.line_id::text limit 1)) as batch,
               (select u.name from suppliers u where u.tenant_id = e.tenant_id and u.id = coalesce(i.supplier_id, q.supplier_id, r.supplier_id, (
                  select r2.supplier_id from supplier_return_settlements t
                  join supplier_return_lines l2 on l2.tenant_id = t.tenant_id and l2.id = t.supplier_return_line_id
                  join supplier_returns r2 on r2.tenant_id = l2.tenant_id and r2.id = l2.supplier_return_id
                  where t.tenant_id = e.tenant_id and t.document_id = e.document_id limit 1))) as supplier,
               i.invoice_number
        SQL;

    private const FROM = <<<'SQL'
        from register_entries e
        join products p on p.id = e.product_id
        join documents d on d.tenant_id = e.tenant_id and d.id = e.document_id
        left join batches b on b.tenant_id = e.tenant_id and b.id = e.batch_id
        left join supplier_invoices i on i.tenant_id = e.tenant_id and i.document_id = e.document_id
        left join quick_receives q on q.tenant_id = e.tenant_id and q.document_id = e.document_id
        left join supplier_returns r on r.tenant_id = e.tenant_id and r.document_id = e.document_id
        left join lateral (select signed_document(d.inbox_id) as document where d.inbox_id is not null) s on true
        SQL;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly Audit $audit,
    ) {}

    /**
     * Newest number first, without patient details.
     *
     * @return LengthAwarePaginator<int, object> ENTRY's columns and `what`
     */
    public function page(User $by, int $page, int $perPage, ?int $productId = null): LengthAwarePaginator
    {
        $this->authorize($by);
        $db = $this->db->connection();
        $where = 'where e.branch_id = ? and (?::bigint is null or e.product_id = ?::bigint)';
        $bindings = [$by->branch_id, $productId, $productId];

        $total = (int) $db->selectOne("select count(*) as n from register_entries e {$where}", $bindings)->n;
        $rows = $db->select(self::ENTRY.' '.self::FROM." {$where} order by e.number desc limit ? offset ?", [...$bindings, $perPage, ($page - 1) * $perPage]);

        return new LengthAwarePaginator(array_map(self::described(...), $rows), $total, $perPage, $page);
    }

    /**
     * The entries numbered on these Asia/Karachi days, in number order, with everything a paper
     * register has, patient details included; logged as `register.print` (SAF-5). By the day of
     * numbering, so a day once over never changes (Q-246).
     *
     * @return list<object> ENTRY's columns, `what`, and the sale's prescriber, registration_number, patient_name, patient_address, original_reference, dispensed_by
     *
     * @throws InvalidArgumentException a range that is reversed, in the future or over MAX_PRINT_DAYS
     */
    public function print(User $by, string $from, string $to, ?int $productId = null): array
    {
        $this->authorize($by);
        if ($from > $to || $to > Carbon::now('Asia/Karachi')->toDateString() || Carbon::parse($from)->diffInDays(Carbon::parse($to)) >= self::MAX_PRINT_DAYS) {
            throw new InvalidArgumentException('Choose up to '.self::MAX_PRINT_DAYS.' days, none in the future.');
        }

        $db = $this->db->connection();
        // Waits for a posting that already has its numbers but has not committed, so a finished
        // day is complete; the same lock record_register_entries takes.
        $key = "hashtextextended('register:' || ? || ':' || ?, 0)";
        $db->select("select pg_advisory_lock_shared({$key})", [(string) $by->tenant_id, (string) $by->branch_id]);
        $db->select("select pg_advisory_unlock_shared({$key})", [(string) $by->tenant_id, (string) $by->branch_id]);

        $rows = $db->select(
            self::ENTRY.', x.prescriber, x.registration_number, x.patient_name, x.patient_address, x.original_reference, x.dispensed_by
             '.self::FROM."
             left join lateral (
                 select o.prescriber_name as prescriber, c.registration_number, a.name as patient_name, a.address as patient_address, o.original_reference,
                        coalesce(u.name, u.email, 'Unknown user ' || l.dispensed_by_user_id) as dispensed_by
                 from prescriptions o
                 join prescription_lines l on l.tenant_id = o.tenant_id and l.prescription_id = o.id
                 left join prescribers c on c.tenant_id = o.tenant_id and c.id = o.prescriber_id
                 left join patients a on a.tenant_id = o.tenant_id and a.id = o.patient_id
                 left join users u on u.tenant_id = l.tenant_id and u.id = l.dispensed_by_user_id
                 where o.tenant_id = e.tenant_id and o.document_id = e.document_id and l.line_id = e.line_id
                   and e.kind = 'movement' and e.quantity_base_units < 0
                 limit 1) x on true
             where e.branch_id = ? and (?::bigint is null or e.product_id = ?::bigint)
               and e.numbered_at >= ?::timestamp at time zone 'Asia/Karachi' and e.numbered_at < (?::date + 1)::timestamp at time zone 'Asia/Karachi'
             order by e.number",
            [$by->branch_id, $productId, $productId, $from, $to],
        );
        $this->audit->record('register.print', 'branch', (int) $by->branch_id, after: ['from' => $from, 'to' => $to, 'product_id' => $productId, 'entries' => count($rows)]);

        return array_map(self::described(...), $rows);
    }

    /** @return array<int, string> product id => name, of medicines controlled now in the branch or ever entered */
    public function medicines(User $by): array
    {
        $this->authorize($by);
        $names = [];
        foreach ($this->db->connection()->select(
            'select p.id, p.brand_name from products p
             where exists (select 1 from register_entries e where e.branch_id = ? and e.product_id = p.id)
                or (p.id in ('.Controlled::SQL.') and exists (select 1 from tenant_products t where t.branch_id = ? and t.product_id = p.id))
             order by p.brand_name, p.id',
            [$by->branch_id, $by->branch_id],
        ) as $row) {
            $names[(int) $row->id] = (string) $row->brand_name;
        }

        return $names;
    }

    /** @return list<string> the branch's controlled medicines never counted (STK-7, Q-245) */
    public function uncounted(User $by): array
    {
        $this->authorize($by);

        return array_map(fn (object $r) => (string) $r->brand_name, $this->db->connection()->select(
            'select p.brand_name from products p
             where p.id in ('.Controlled::SQL.')
               and (exists (select 1 from tenant_products t where t.branch_id = ? and t.product_id = p.id)
                    or exists (select 1 from stock_balances s where s.branch_id = ? and s.product_id = p.id))
               and not exists (select 1 from product_costs c where c.branch_id = ? and c.product_id = p.id and c.counted)
             order by p.brand_name, p.id',
            [$by->branch_id, $by->branch_id, $by->branch_id],
        ));
    }

    /** Adds `what` the entry is, in words. */
    private static function described(object $e): object
    {
        $out = (int) $e->quantity_base_units < 0;
        $missing = (int) $e->missing_base_units;
        $e->what = match (true) {
            $e->kind === 'opening' => 'Opening balance',
            $e->kind === 'discrepancy' => "Discrepancy: {$missing} ".($missing === 1 ? 'unit' : 'units').' sold that the stock did not show',
            in_array($e->doc_type, ['sale', 'return'], true) && $out => 'Sale',
            $e->doc_type === 'sale', $e->new_line => 'Count correction for a bill that arrived late',
            default => [
                'return' => 'Customer return',
                'sale_void' => 'Bill voided',
                'sale_cancel' => 'Bill cancelled',
                'purchase' => 'Received',
                'quick_receive' => 'Received',
                'opening_stock' => 'Opening stock count',
                'stock_count' => 'Stock count',
                'supplier_return' => 'Returned to distributor',
                'supplier_return_cancel' => 'Return to distributor cancelled',
                'quarantine_write_off' => 'Written off',
            ][$e->doc_type] ?? 'Stock movement',
        };

        return $e;
    }

    private function authorize(User $by): void
    {
        if (! PrescriptionAccess::allows($by)) {
            throw new AuthorizationException('Only the QP, a manager or the owner can read the controlled register.');
        }
    }
}

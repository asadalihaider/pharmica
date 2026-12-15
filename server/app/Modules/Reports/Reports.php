<?php

namespace App\Modules\Reports;

use App\Modules\Stock\ReceivingAccess;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Back-office reports for an owner or manager, for the user's branch, inside the request's tenant
 * transaction (ACC-1, ACC-5; Q-167, Q-181, Q-182). Days are business dates: a closed day shows its
 * documents not flagged LATE_DOCUMENT, and lists the late ones below with their own totals.
 */
final class Reports
{
    /** The flags the returns report shows (Q-167). */
    public const RETURN_FLAGS = ['DOUBLE_REFUND', 'APPROVAL_MISSING', 'SELF_APPROVAL'];

    private const SELLING = ['sale', 'return', 'sale_void', 'sale_cancel'];

    private const REFUNDING = ['return', 'sale_void', 'sale_cancel'];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
    ) {}

    /** The daily report for a business date (ACC-5). */
    public function daily(string $date, User $user): array
    {
        $tenancy = $this->access->authorize($user, 'see reports', Permissions::REPORTS);
        $db = $this->db->connection();
        $day = $db->selectOne(
            'select closed_at, closed_by, open_shifts from business_days where tenant_id = ? and branch_id = ? and business_date = ?',
            [$tenancy->tenant_id, $tenancy->branch_id, $date],
        );
        $documents = $this->documents($db, $tenancy, 'd.business_date = ?', [$date]);
        $onTime = array_values(array_filter($documents, fn ($d) => ! $d->late));
        $late = array_values(array_filter($documents, fn ($d) => $d->late));
        $names = $this->names($db);
        $counters = $this->counters($db);

        $byCounter = [];
        foreach ($onTime as $d) {
            if ($d->doc_type !== 'sale') {
                continue;
            }
            $key = $d->counter."\0".$this->cashier($d, $names);
            $byCounter[$key] ??= ['counter' => $d->counter, 'cashier' => $this->cashier($d, $names), 'sales' => 0, 'net_paisa' => 0];
            $byCounter[$key]['sales']++;
            $byCounter[$key]['net_paisa'] += (int) $d->body->total_paisa;
        }
        ksort($byCounter);

        $shifts = [];
        $closings = $this->ids($onTime, ['shift_close']);
        if ($closings !== []) {
            foreach ($db->select(
                'select s.document_id, s.device_id, s.cashier_user_id, s.expected_cash_paisa, s.counted_cash_paisa, s.variance_paisa
                 from shift_closings s where s.tenant_id = ? and s.document_id = any(?::bigint[]) order by s.document_id',
                [$tenancy->tenant_id, self::array($closings)],
            ) as $s) {
                $shifts[] = [
                    'counter' => $counters[(int) $s->device_id] ?? '?',
                    'cashier' => $names[(int) $s->cashier_user_id] ?? "User {$s->cashier_user_id}",
                    'expected_cash_paisa' => (int) $s->expected_cash_paisa,
                    'counted_cash_paisa' => (int) $s->counted_cash_paisa,
                    'variance_paisa' => (int) $s->variance_paisa,
                ];
            }
        }

        $flagged = [];
        foreach ($onTime as $d) {
            if ($d->codes !== []) {
                $flagged[] = ['doc_type' => $d->doc_type, 'receipt_number' => $d->receipt_number, 'codes' => $d->codes];
            }
        }

        return [
            'date' => $date,
            'status' => $day === null ? 'open' : 'closed',
            'closed_at' => $day?->closed_at,
            'closed_by' => $day?->closed_by,
            'open_shifts' => $day === null ? [] : array_map(
                fn (array $o) => ['counter' => $counters[(int) $o['device_id']] ?? '?', 'shift_id' => $o['shift_id']],
                json_decode($day->open_shifts, true),
            ),
            ...$this->totals($db, $tenancy, $onTime),
            'by_counter' => array_values($byCounter),
            'shifts' => $shifts,
            'flagged' => $flagged,
            'late' => [
                'count' => count($late),
                ...$this->totals($db, $tenancy, $late),
                'documents' => array_map(fn ($d) => [
                    'doc_type' => $d->doc_type, 'receipt_number' => $d->receipt_number, 'counter' => $d->counter, 'posted_at' => $d->posted_at,
                ], $late),
            ],
        ];
    }

    /** Every return, exchange, void and cancellation in a range of business dates (Q-167). */
    public function returns(string $from, string $to, User $user): array
    {
        $tenancy = $this->access->authorize($user, 'see reports', Permissions::REPORTS);
        $db = $this->db->connection();
        $documents = array_values(array_filter(
            $this->documents($db, $tenancy, 'd.business_date between ? and ?', [$from, $to]),
            fn ($d) => in_array($d->doc_type, self::REFUNDING, true),
        ));
        $names = $this->names($db);
        $ids = array_map(fn ($d) => $d->id, $documents);
        $money = $this->refundsAndPayments($db, $tenancy, $ids);
        $approvers = [];
        foreach ($db->select('select used_by_document_id, approver_user_id from approvals where tenant_id = ? and used_by_document_id = any(?::bigint[])', [$tenancy->tenant_id, self::array($ids)]) as $a) {
            $approvers[(int) $a->used_by_document_id] = $names[(int) $a->approver_user_id] ?? "User {$a->approver_user_id}";
        }

        $rows = [];
        $byDay = [];
        $byCashier = [];
        $total = ['count' => 0, 'refund_paisa' => 0, 'paid_paisa' => 0];
        foreach ($documents as $d) {
            $row = [
                'business_date' => $d->business_date,
                'kind' => match ($d->doc_type) {
                    'return' => isset($d->body->new_lines) ? 'exchange' : 'return',
                    'sale_void' => 'void',
                    'sale_cancel' => 'cancel',
                },
                'receipt_number' => $d->receipt_number,
                'original_receipt' => $d->body->original->receipt_number ?? null,
                'counter' => $d->counter,
                'cashier' => $this->cashier($d, $names),
                'approver' => $approvers[$d->id] ?? null,
                'reason' => $d->body->reason ?? null,
                'refund_cash_paisa' => $money[$d->id]['cash'] ?? 0,
                'refund_khata_paisa' => $money[$d->id]['khata'] ?? 0,
                'paid_paisa' => $money[$d->id]['paid'] ?? 0,
                'flags' => array_values(array_intersect($d->codes, self::RETURN_FLAGS)),
            ];
            $rows[] = $row;
            $refund = $row['refund_cash_paisa'] + $row['refund_khata_paisa'];
            self::add($byDay, $row['business_date'], $refund);
            self::add($byCashier, $row['cashier'], $refund);
            $total['count']++;
            $total['refund_paisa'] += $refund;
            $total['paid_paisa'] += $row['paid_paisa'];
        }
        ksort($byDay);
        ksort($byCashier);

        return ['rows' => $rows, 'by_day' => $byDay, 'by_cashier' => $byCashier, 'total' => $total];
    }

    /** Each customer's khata over a range of business dates: opening, given, received and closing. */
    public function khata(string $from, string $to, User $user): array
    {
        $tenancy = $this->access->authorize($user, 'see reports', Permissions::REPORTS);
        $rows = array_map(fn ($r) => [
            'customer' => $r->name,
            'opening_paisa' => (int) $r->opening,
            'given_paisa' => (int) $r->given,
            'received_paisa' => (int) $r->received,
            'closing_paisa' => (int) $r->opening + (int) $r->given - (int) $r->received,
        ], $this->db->connection()->select(
            'select c.name,
                    coalesce(sum(e.amount_paisa) filter (where e.business_date < ?), 0) as opening,
                    coalesce(sum(e.amount_paisa) filter (where e.business_date between ? and ? and e.amount_paisa > 0), 0) as given,
                    -coalesce(sum(e.amount_paisa) filter (where e.business_date between ? and ? and e.amount_paisa < 0), 0) as received
             from khata_entries e join customers c on c.tenant_id = e.tenant_id and c.id = e.customer_id
             where e.tenant_id = ? and c.branch_id = ? and e.business_date <= ?
             group by c.id, c.name
             order by c.name, c.id',
            [$from, $from, $to, $from, $to, $tenancy->tenant_id, $tenancy->branch_id, $to],
        ));
        $rows = array_values(array_filter($rows, fn ($r) => $r['opening_paisa'] !== 0 || $r['given_paisa'] !== 0 || $r['received_paisa'] !== 0));

        $totals = ['opening_paisa' => 0, 'given_paisa' => 0, 'received_paisa' => 0, 'closing_paisa' => 0];
        foreach ($rows as $r) {
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $r[$key];
            }
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /** What the store owes each distributor, with the last payment (ACC-1, Q-182). */
    public function dues(User $user): array
    {
        $tenancy = $this->access->authorize($user, 'see reports', Permissions::REPORTS);

        return array_map(fn ($r) => [
            'supplier_id' => (int) $r->id,
            'supplier' => $r->name,
            'balance_paisa' => (int) $r->balance,
            'last_payment_on' => $r->paid_on === null ? null : (string) $r->paid_on,
            'last_payment_paisa' => $r->amount === null ? null : (int) $r->amount,
        ], $this->db->connection()->select(
            'select s.id, s.name, coalesce(b.balance_paisa, 0) as balance, p.paid_on, p.amount_paisa as amount
             from suppliers s
             left join supplier_balances b on b.tenant_id = s.tenant_id and b.supplier_id = s.id
             left join lateral (select paid_on, amount_paisa from supplier_payments x where x.tenant_id = s.tenant_id and x.supplier_id = s.id
                                order by paid_on desc, id desc limit 1) p on true
             where s.tenant_id = ? and s.branch_id = ?
             order by s.name, s.id',
            [$tenancy->tenant_id, $tenancy->branch_id],
        ));
    }

    /** A distributor's statement: invoices, credits and payments, oldest first, with the running balance. */
    public function statement(int $supplierId, User $user): array
    {
        $tenancy = $this->access->authorize($user, 'see reports', Permissions::REPORTS);
        $balance = 0;

        return array_map(function ($r) use (&$balance) {
            $balance += (int) $r->amount_paisa;

            return [
                'date' => (string) $r->date,
                'kind' => match ($r->doc_type) {
                    'purchase' => 'invoice',
                    'supplier_return_credit' => 'credit',
                    'supplier_payment' => 'payment',
                },
                'reference' => $r->reference,
                'amount_paisa' => (int) $r->amount_paisa,
                'balance_paisa' => $balance,
            ];
        }, $this->db->connection()->select(
            "select e.amount_paisa, d.doc_type,
                    coalesce(i.invoice_date, c.credit_note_date, p.paid_on, e.business_date) as date,
                    coalesce(i.invoice_number, c.numbers, p.reference) as reference
             from supplier_entries e
             join documents d on d.tenant_id = e.tenant_id and d.id = e.document_id
             left join supplier_invoices i on i.tenant_id = e.tenant_id and i.document_id = e.document_id
             left join lateral (select max(credit_note_date) as credit_note_date, string_agg(distinct credit_note_number, ', ') as numbers
                                from supplier_return_settlements s where s.tenant_id = e.tenant_id and s.document_id = e.document_id) c on d.doc_type = 'supplier_return_credit'
             left join supplier_payments p on p.tenant_id = e.tenant_id and p.document_id = e.document_id
             where e.tenant_id = ? and e.branch_id = ? and e.supplier_id = ?
             order by e.id",
            [$tenancy->tenant_id, $tenancy->branch_id, $supplierId],
        ));
    }

    /**
     * Sales, refunds, khata, pay-outs and cost over a set of documents.
     *
     * @param  list<object>  $documents
     */
    private function totals(Connection $db, object $tenancy, array $documents): array
    {
        $sales = ['count' => 0, 'gross_paisa' => 0, 'discount_paisa' => 0, 'net_paisa' => 0];
        $tenders = [];
        $payouts = 0;
        $takings = 0;
        foreach ($documents as $d) {
            if ($d->doc_type === 'sale') {
                $sales['count']++;
                foreach ($d->body->lines as $line) {
                    $sales['gross_paisa'] += (int) $line->line_amount_paisa;
                    $sales['discount_paisa'] += (int) $line->discount_paisa;
                }
                $sales['net_paisa'] += (int) $d->body->total_paisa;
                foreach ($d->body->tenders as $t) {
                    $tenders[$t->method] = ($tenders[$t->method] ?? 0) + (int) $t->amount_paisa;
                }
            }
            if ($d->doc_type === 'payout') {
                $payouts += (int) $d->body->amount_paisa;
            }
            if (in_array($d->doc_type, self::SELLING, true)) {
                $takings += (int) $d->body->total_paisa;
            }
        }
        ksort($tenders);

        $refunding = $this->ids($documents, self::REFUNDING);
        $all = array_map(fn ($d) => $d->id, $documents);
        $khata = $db->selectOne(
            "select coalesce(sum(e.amount_paisa) filter (where e.amount_paisa > 0), 0) as given,
                    -coalesce(sum(e.amount_paisa) filter (where d.doc_type = 'khata_payment'), 0) as received
             from khata_entries e join documents d on d.tenant_id = e.tenant_id and d.id = e.document_id
             where e.tenant_id = ? and e.document_id = any(?::bigint[])",
            [$tenancy->tenant_id, self::array($all)],
        );
        $cost = (int) $db->selectOne(
            "select coalesce(sum(case category when 'COGS' then amount_paisa else -amount_paisa end), 0) as v from posting_facts
             where tenant_id = ? and document_id = any(?::bigint[]) and category in ('COGS', 'COGS_REVERSAL')",
            [$tenancy->tenant_id, self::array($this->ids($documents, self::SELLING))],
        )->v;

        return [
            'sales' => $sales,
            'tenders' => $tenders,
            'returns' => [
                'count' => count($refunding),
                'cash_paisa' => array_sum(array_column($money = $this->refundsAndPayments($db, $tenancy, $refunding), 'cash')),
                'khata_paisa' => array_sum(array_column($money, 'khata')),
                'paid_paisa' => array_sum(array_column($money, 'paid')),
            ],
            'khata' => ['given_paisa' => (int) $khata->given, 'received_paisa' => (int) $khata->received],
            'payouts_paisa' => $payouts,
            'net_takings_paisa' => $takings,
            'cost_of_sales_paisa' => $cost,
            'margin_paisa' => $takings - $cost,
        ];
    }

    /**
     * The branch's documents matching the condition, oldest first, with their device fields, body,
     * flag codes and whether they are late.
     *
     * @return list<object>
     */
    private function documents(Connection $db, object $tenancy, string $condition, array $bindings): array
    {
        $rows = $db->select(
            "select d.id, d.doc_type, d.business_date, d.posted_at, v.code as counter,
                    convert_from(i.raw_bytes, 'UTF8') as raw,
                    coalesce((select array_to_json(array_agg(distinct f.code)) from document_flags f where f.tenant_id = d.tenant_id and f.document_id = d.id), '[]') as codes
             from documents d
             left join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             left join devices v on v.tenant_id = i.tenant_id and v.id = i.device_id
             where d.tenant_id = ? and d.branch_id = ? and {$condition}
             order by d.business_date, d.id",
            [$tenancy->tenant_id, $tenancy->branch_id, ...$bindings],
        );

        return array_map(function ($r) {
            $raw = $r->raw === null ? null : json_decode($r->raw);
            $codes = json_decode($r->codes, true);

            return (object) [
                'id' => (int) $r->id,
                'doc_type' => $r->doc_type,
                'business_date' => (string) $r->business_date,
                'posted_at' => $r->posted_at,
                'counter' => $r->counter,
                'receipt_number' => $raw->receipt_number ?? null,
                'body' => $raw->body ?? (object) [],
                'late' => in_array('LATE_DOCUMENT', $codes, true),
                'codes' => array_values(array_filter($codes, fn ($c) => $c !== 'LATE_DOCUMENT')),
            ];
        }, $rows);
    }

    /**
     * Per return, exchange, void or cancellation: what went back to the customer, in money
     * (tender entries paid out) and off their khata, and what the customer paid on an exchange that
     * cost more (tender entries taken in, or put on khata).
     *
     * @param  list<int>  $ids
     * @return array<int, array{cash: int, khata: int, paid: int}>
     */
    private function refundsAndPayments(Connection $db, object $tenancy, array $ids): array
    {
        $money = [];
        foreach ($db->select(
            "select document_id, 'tender' as ledger, amount_paisa from tender_entries where tenant_id = ? and document_id = any(?::bigint[])
             union all
             select document_id, 'khata', amount_paisa from khata_entries where tenant_id = ? and document_id = any(?::bigint[])",
            [$tenancy->tenant_id, self::array($ids), $tenancy->tenant_id, self::array($ids)],
        ) as $r) {
            $amount = (int) $r->amount_paisa;
            $entry = &$money[(int) $r->document_id];
            $entry ??= ['cash' => 0, 'khata' => 0, 'paid' => 0];
            if ($amount > 0) {
                $entry['paid'] += $amount;
            } elseif ($r->ledger === 'tender') {
                $entry['cash'] -= $amount;
            } else {
                $entry['khata'] -= $amount;
            }
            unset($entry);
        }

        return $money;
    }

    /** @return list<int> */
    private function ids(array $documents, array $types): array
    {
        return array_values(array_map(fn ($d) => $d->id, array_filter($documents, fn ($d) => in_array($d->doc_type, $types, true))));
    }

    /** @return array<int, string> user names (or emails) by id */
    private function names(Connection $db): array
    {
        $names = [];
        foreach ($db->select('select id, coalesce(name, email) as name from users') as $u) {
            $names[(int) $u->id] = $u->name;
        }

        return $names;
    }

    /** @return array<int, string> counter codes by device id */
    private function counters(Connection $db): array
    {
        $codes = [];
        foreach ($db->select('select id, code from devices') as $d) {
            $codes[(int) $d->id] = $d->code;
        }

        return $codes;
    }

    private function cashier(object $document, array $names): string
    {
        $id = (int) ($document->body->cashier_user_id ?? 0);

        return $names[$id] ?? "User {$id}";
    }

    /** @param  array<string, array{count: int, refund_paisa: int}>  $group */
    private static function add(array &$group, string $key, int $refund): void
    {
        $group[$key] ??= ['count' => 0, 'refund_paisa' => 0];
        $group[$key]['count']++;
        $group[$key]['refund_paisa'] += $refund;
    }

    /** @param  list<int>  $ids */
    private static function array(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}

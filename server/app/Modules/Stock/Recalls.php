<?php

namespace App\Modules\Stock;

use App\Modules\Audit\Audit;
use App\Modules\Stock\Data\RecallData;
use App\Modules\Stock\Exceptions\RecallRefused;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Recalls (RX-5, SAF-1; Q-222 to Q-227; core-tables.md section 19i), for the user's branch, by a
 * user whose role has `recalls`, in the caller's tenant transaction. A refusal writes nothing, and
 * nothing here is ever deleted.
 *
 * - record: a notice for one medicine with its batch numbers, on record in the store or not.
 *   Counters block them from their next sync.
 * - pull: the units found when the shelf was checked for one number, zero included. A
 *   `recall_pull` document moves them from saleable to quarantine at average cost, and every batch
 *   on record with the number is confirmed gone.
 * - withdraw: the recall no longer blocks anything; the record stays.
 */
final class Recalls
{
    public const ISSUERS = ['drap', 'manufacturer', 'distributor', 'other'];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly BackOfficeDocument $documents,
        private readonly StockLedger $stock,
        private readonly CostLedger $costs,
        private readonly StockMarks $marks,
        private readonly RecalledBatches $recalled,
        private readonly Audit $audit,
    ) {}

    /** @return int the recalls.id */
    public function record(RecallData $data, User $by): int
    {
        $tenancy = $this->authorize($by, 'record a recall');
        $numbers = $this->check($data);
        $db = $this->db->connection();
        if ($db->selectOne('select 1 from products where id = ? and not is_suspense', [$data->productId]) === null) {
            throw new InvalidArgumentException("Product {$data->productId} cannot be recalled.");
        }

        $taken = array_values(array_filter($numbers, fn (string $n) => $this->recalled->covers($tenancy->branch_id, $data->productId, $n)));
        if ($taken !== []) {
            throw new RecallRefused('number_already_recalled', $taken);
        }

        return $db->transaction(function () use ($db, $tenancy, $data, $numbers, $by) {
            $id = (int) $db->selectOne(
                'insert into recalls (tenant_id, legal_entity_id, branch_id, product_id, issued_by, issued_on, reference, reason,
                                      recorded_at, recorded_by_user_id, change_xid)
                 values (?, ?, ?, ?, ?, ?, ?, ?, now(), ?, pg_current_xact_id()) returning id',
                [
                    $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $data->productId, $data->issuedBy, $data->issuedOn,
                    blank($data->reference) ? null : trim($data->reference), trim($data->reason), $by->id,
                ],
            )->id;
            foreach ($numbers as $number) {
                $db->insert(
                    'insert into recall_batches (tenant_id, legal_entity_id, branch_id, recall_id, number, number_key) values (?, ?, ?, ?, ?, upper(?))',
                    [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $id, $number, $number],
                );
            }
            $this->audit->record('recall.record', 'recall', $id, after: [
                'product_id' => $data->productId, 'numbers' => $numbers, 'issued_by' => $data->issuedBy, 'issued_on' => $data->issuedOn, 'reference' => $data->reference,
            ], reason: trim($data->reason), actorUserId: (int) $by->id);

            return $id;
        });
    }

    /**
     * @param  int  $units  base units found on the shelf; 0 when none
     * @return int the documents.id of the recall_pull
     */
    public function pull(int $recallBatchId, int $units, User $by): int
    {
        $tenancy = $this->authorize($by, 'pull a recalled batch');
        if ($units < 0) {
            throw new InvalidArgumentException('The units found cannot be below zero.');
        }
        $db = $this->db->connection();

        return $db->transaction(function () use ($db, $tenancy, $recallBatchId, $units, $by) {
            $batch = $this->batch($db, $tenancy, $recallBatchId);
            $this->standing($db, $tenancy, (int) $batch->recall_id);
            $productId = (int) $batch->product_id;
            $onRecord = array_map(fn ($b) => (int) $b->id, $db->select(
                'select id from batches where branch_id = ? and product_id = ? and upper(btrim(number)) = ? order by id',
                [$tenancy->branch_id, $productId, $batch->number_key],
            ));

            $state = $units === 0 ? null : $this->costs->lock($db, $tenancy, [$productId])[$productId];
            if ($state !== null && $state->counted && $units > $state->quantity) {
                throw new RecallRefused('over_on_hand');
            }

            $document = $this->documents->create($db, $tenancy, 'recall_pull', (int) $by->id);
            if ($state !== null) {
                $this->quarantine($db, $tenancy, $document, $productId, count($onRecord) === 1 ? $onRecord[0] : null, $units, $state);
            }
            foreach ($onRecord as $batchId) {
                $this->marks->confirmGone($db, $tenancy, $productId, $batchId, $by);
            }
            $db->insert(
                'insert into recall_pulls (tenant_id, legal_entity_id, branch_id, recall_batch_id, document_id, units_base_units, pulled_at, pulled_by_user_id, change_xid)
                 values (?, ?, ?, ?, ?, ?, ?, ?, pg_current_xact_id())',
                [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $recallBatchId, $document->id, $units, $document->occurred_at, $by->id],
            );

            return (int) $document->id;
        });
    }

    public function withdraw(int $recallId, string $reason, User $by): void
    {
        $tenancy = $this->authorize($by, 'withdraw a recall');
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Withdrawing a recall needs a reason.');
        }
        $db = $this->db->connection();

        $db->transaction(function () use ($db, $tenancy, $recallId, $reason, $by) {
            $this->standing($db, $tenancy, $recallId);
            $db->update(
                'update recalls set withdrawn_at = now(), withdrawn_by_user_id = ?, withdrawn_reason = ? where id = ?',
                [$by->id, trim($reason), $recallId],
            );
            $this->audit->record('recall.withdraw', 'recall', $recallId, reason: trim($reason), actorUserId: (int) $by->id);
        });
    }

    /**
     * Every recall of the branch, newest first, withdrawn ones included, with its numbers as a pull list.
     *
     * @return list<object>
     */
    public function rows(User $by): array
    {
        $tenancy = $this->authorize($by, 'see recalls');
        $db = $this->db->connection();

        $toPull = [];
        foreach ($this->recalled->standing($tenancy->branch_id) as $s) {
            $toPull[$s->recall_batch_id] = $s->to_pull;
        }
        $batches = [];
        foreach ($db->select(
            'select b.id, b.recall_id, b.number,
                    exists (select 1 from batches x where x.tenant_id = r.tenant_id and x.branch_id = r.branch_id and x.product_id = r.product_id
                              and upper(btrim(x.number)) = b.number_key) as on_record,
                    (select sum(p.units_base_units) from recall_pulls p where p.tenant_id = b.tenant_id and p.recall_batch_id = b.id) as units_found
             from recall_batches b join recalls r on r.tenant_id = b.tenant_id and r.id = b.recall_id
             where r.branch_id = ? order by b.id',
            [$tenancy->branch_id],
        ) as $b) {
            $batches[(int) $b->recall_id][] = (object) [
                'id' => (int) $b->id,
                'number' => (string) $b->number,
                'on_record' => (bool) $b->on_record,
                'to_pull' => $toPull[(int) $b->id] ?? false,
                'units_found' => $b->units_found === null ? null : (int) $b->units_found,
            ];
        }

        return array_map(function (object $r) use ($batches) {
            $r->id = (int) $r->id;
            $r->batches = $batches[$r->id] ?? [];

            return $r;
        }, $db->select(
            'select r.id, p.brand_name as product_name, r.issued_by, r.issued_on::text as issued_on, r.reference, r.reason, r.recorded_at,
                    coalesce(u.name, u.email) as recorded_by, r.withdrawn_at, r.withdrawn_reason, coalesce(w.name, w.email) as withdrawn_by
             from recalls r
             join products p on p.id = r.product_id
             join users u on u.tenant_id = r.tenant_id and u.id = r.recorded_by_user_id
             left join users w on w.tenant_id = r.tenant_id and w.id = r.withdrawn_by_user_id
             where r.branch_id = ? order by r.id desc',
            [$tenancy->branch_id],
        ));
    }

    /** What the pull form names: the number, the medicine and the units of its largest pack. */
    public function pullHint(int $recallBatchId, User $by): object
    {
        $tenancy = $this->authorize($by, 'pull a recalled batch');
        $batch = $this->batch($this->db->connection(), $tenancy, $recallBatchId);

        return (object) [
            'number' => (string) $batch->number,
            'product_name' => (string) $batch->product_name,
            'pack_units' => (int) $this->db->connection()->selectOne('select coalesce(max(pack_units), 1) as u from packs where product_id = ?', [$batch->product_id])->u,
        ];
    }

    /**
     * Read-only (Q-226): the bills whose line names the number, by batch or by scan, voided ones
     * and returned units left out, newest first; and the units sold without a batch since a batch
     * with the number first arrived, which may include it (null when none is on record).
     *
     * @return object{bills: list<object>, unconfirmed_units: ?int}
     */
    public function bills(int $recallBatchId, User $by): object
    {
        $tenancy = $this->authorize($by, 'see the bills of a recalled batch');
        $db = $this->db->connection();
        $batch = $this->batch($db, $tenancy, $recallBatchId);

        // A line whose scanned batch was not on record keeps its number only in the signed sale.
        $lines = 'with sold as (
                select b.id as bill_id, b.receipt_number, b.occurred_at, b.customer_id, l.quantity_base_units - l.returned_base_units as units,
                       case when l.batch_id is not null then (select x.number from batches x where x.tenant_id = l.tenant_id and x.id = l.batch_id)
                            else (select e -> \'batch\' ->> \'number\'
                                  from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id,
                                       lateral (select convert_from(i.raw_bytes, \'UTF8\')::jsonb -> \'body\' as body) j,
                                       lateral jsonb_array_elements(coalesce(j.body -> \'lines\', \'[]\') || coalesce(j.body -> \'new_lines\', \'[]\')) e
                                  where d.tenant_id = b.tenant_id and d.id = b.document_id and e ->> \'line_id\' = l.line_id::text limit 1)
                       end as number
                from sale_lines l join sale_bills b on b.tenant_id = l.tenant_id and b.id = l.sale_bill_id
                where b.branch_id = ? and l.product_id = ? and not b.voided and l.quantity_base_units > l.returned_base_units
             )';
        $bindings = [$tenancy->branch_id, $batch->product_id];

        $bills = $db->select(
            "{$lines} select s.receipt_number, s.occurred_at, sum(s.units)::bigint as units, c.name as customer_name, c.phone as customer_phone
             from sold s left join customers c on c.id = s.customer_id and not c.is_suspense
             where upper(btrim(s.number)) = ?
             group by s.bill_id, s.receipt_number, s.occurred_at, c.name, c.phone order by s.occurred_at desc, s.bill_id desc",
            [...$bindings, $batch->number_key],
        );

        $first = null;
        foreach ($this->batchFacts($tenancy, $batch) as $at) {
            $first = $first === null ? $at : min($first, $at);
        }
        $unconfirmed = $first === null ? null : (int) $db->selectOne(
            "{$lines} select coalesce(sum(units), 0) as u from sold where number is null and occurred_at >= to_timestamp(?)",
            [...$bindings, $first],
        )->u;

        return (object) ['bills' => $bills, 'unconfirmed_units' => $unconfirmed];
    }

    /** @return list<int> when each batch on record with the number first arrived, Unix seconds */
    private function batchFacts(object $tenancy, object $batch): array
    {
        $first = [];
        foreach (app(BatchFacts::class)->forBranch($tenancy->branch_id, [(int) $batch->product_id]) as $f) {
            if ($f->first_at !== null && RecalledBatches::key($f->number) === $batch->number_key) {
                $first[] = $f->first_at;
            }
        }

        return $first;
    }

    /** Moves the units from saleable to quarantine at their cost, as one lot (Q-225). */
    private function quarantine(Connection $db, object $tenancy, object $document, int $productId, ?int $batchId, int $units, CostState $state): void
    {
        $lineId = (string) Str::uuid7();
        $cost = $this->costs->issue($state, $units) ?? 0;
        $this->stock->record($db, $tenancy, $document, [
            ['product_id' => $productId, 'batch_id' => $batchId, 'stock_state' => 'saleable', 'quantity_base_units' => -$units, 'source_line_id' => $lineId],
            ['product_id' => $productId, 'batch_id' => $batchId, 'stock_state' => 'quarantine', 'quantity_base_units' => $units, 'source_line_id' => $lineId],
        ]);
        $this->costs->save($db, $tenancy, $state);
        $db->insert(
            'insert into return_lines (tenant_id, legal_entity_id, branch_id, document_id, line_id, original_line_id, product_id, batch_id, quantity_base_units, cost_paisa)
             values (?, ?, ?, ?, ?, null, ?, ?, ?, ?)',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $document->id, $lineId, $productId, $batchId, $units, $cost],
        );
    }

    /** @return list<string> the numbers trimmed, each once */
    private function check(RecallData $data): array
    {
        $numbers = [];
        foreach ($data->numbers as $number) {
            if (trim($number) === '') {
                throw new InvalidArgumentException('A batch number cannot be blank.');
            }
            $numbers[RecalledBatches::key($number)] ??= trim($number);
        }
        if ($numbers === []) {
            throw new InvalidArgumentException('A recall needs at least one batch number.');
        }
        if (! in_array($data->issuedBy, self::ISSUERS, true)) {
            throw new InvalidArgumentException("[{$data->issuedBy}] does not issue recalls.");
        }
        $issued = DateTimeImmutable::createFromFormat('!Y-m-d', $data->issuedOn);
        if ($issued === false || $issued->format('Y-m-d') !== $data->issuedOn || $data->issuedOn > Carbon::now('Asia/Karachi')->toDateString()) {
            throw new InvalidArgumentException('The issue date must be a date not after today.');
        }
        if (trim($data->reason) === '') {
            throw new InvalidArgumentException('A recall needs its reason.');
        }

        return array_values($numbers);
    }

    private function batch(Connection $db, object $tenancy, int $recallBatchId): object
    {
        return $db->selectOne(
            'select b.*, r.product_id, p.brand_name as product_name from recall_batches b
             join recalls r on r.tenant_id = b.tenant_id and r.id = b.recall_id
             join products p on p.id = r.product_id
             where b.id = ? and b.branch_id = ?',
            [$recallBatchId, $tenancy->branch_id],
        ) ?? throw new InvalidArgumentException("Recalled batch {$recallBatchId} is not in this branch.");
    }

    /** Locks the recall; refused when it has been withdrawn. */
    private function standing(Connection $db, object $tenancy, int $recallId): void
    {
        $recall = $db->selectOne('select withdrawn_at from recalls where id = ? and branch_id = ? for update', [$recallId, $tenancy->branch_id])
            ?? throw new InvalidArgumentException("Recall {$recallId} is not in this branch.");
        if ($recall->withdrawn_at !== null) {
            throw new RecallRefused('withdrawn');
        }
    }

    private function authorize(User $by, string $what): object
    {
        return $this->access->authorize($by, $what, Permissions::RECALLS);
    }
}

<?php

namespace App\Modules\Stock;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The batch numbers a branch's standing (not withdrawn) recalls cover, read by the sync feed,
 * posting, receiving and quarantine (RX-5, SAF-1; Q-222 to Q-225; core-tables.md section 19i).
 * A number matches whatever the batch's expiry, ignoring capitals and outer spaces.
 *
 * A number is to pull until it has a pull and every batch on record with it is confirmed gone.
 */
final class RecalledBatches
{
    public function __construct(private readonly BatchFacts $facts) {}

    /** The form in which numbers are compared; the same as recall_batches.number_key. */
    public static function key(string $number): string
    {
        return mb_strtoupper(trim($number));
    }

    /**
     * @return list<object{recall_id: int, recall_batch_id: int, product_id: int, number: string, number_key: string, to_pull: bool}> in the order recorded
     */
    public function standing(int $branchId): array
    {
        $rows = DB::select(
            'select r.id as recall_id, b.id as recall_batch_id, r.product_id, b.number, b.number_key,
                    exists (select 1 from recall_pulls p where p.tenant_id = b.tenant_id and p.recall_batch_id = b.id) as pulled
             from recalls r join recall_batches b on b.tenant_id = r.tenant_id and b.recall_id = r.id
             where r.branch_id = ? and r.withdrawn_at is null order by b.id',
            [$branchId],
        );
        $facts = $this->facts->forBranch($branchId, array_values(array_unique(array_map(fn ($r) => (int) $r->product_id, $rows))));

        return array_map(fn (object $r) => (object) [
            'recall_id' => (int) $r->recall_id,
            'recall_batch_id' => (int) $r->recall_batch_id,
            'product_id' => (int) $r->product_id,
            'number' => (string) $r->number,
            'number_key' => (string) $r->number_key,
            'to_pull' => ! $r->pulled || self::anyOnShelf($facts, (int) $r->product_id, (string) $r->number_key),
        ], $rows);
    }

    /**
     * The recalls of these products that stood at a moment: recorded at or before it and not
     * withdrawn by then.
     *
     * @param  list<int>  $productIds
     * @return array<int, array<string, object{recall_id: int, number: string}>> by product id, then number key
     */
    public function at(int $branchId, array $productIds, DateTimeInterface $moment): array
    {
        // In UTC: a counter may send any RFC 3339 offset, and PostgreSQL refuses the largest.
        $at = CarbonImmutable::instance($moment)->utc()->format('Y-m-d H:i:s.u').'+00';
        $covering = [];
        foreach (DB::select(
            'select r.id, r.product_id, b.number, b.number_key
             from recalls r join recall_batches b on b.tenant_id = r.tenant_id and b.recall_id = r.id
             where r.branch_id = ? and r.product_id = any(?::bigint[])
               and r.recorded_at <= ?::timestamptz and (r.withdrawn_at is null or r.withdrawn_at > ?::timestamptz)
             order by b.id',
            [$branchId, '{'.implode(',', $productIds).'}', $at, $at],
        ) as $r) {
            $covering[(int) $r->product_id][(string) $r->number_key] ??= (object) ['recall_id' => (int) $r->id, 'number' => (string) $r->number];
        }

        return $covering;
    }

    /** Whether a standing recall of the product names this batch number. */
    public function covers(int $branchId, int $productId, string $number): bool
    {
        return (bool) DB::selectOne(
            'select exists (select 1 from recalls r join recall_batches b on b.tenant_id = r.tenant_id and b.recall_id = r.id
                            where r.branch_id = ? and r.product_id = ? and r.withdrawn_at is null and b.number_key = ?) as e',
            [$branchId, $productId, self::key($number)],
        )->e;
    }

    /**
     * Whether a standing recall holds a quarantine lot: one that pulled it, or one that names its
     * batch (Q-225).
     *
     * @param  object  $lot  a return_lines row
     */
    public function holds(object $lot): bool
    {
        return (bool) DB::selectOne(
            'select exists (
                select 1 from recalls r join recall_batches b on b.tenant_id = r.tenant_id and b.recall_id = r.id
                where r.branch_id = ? and r.product_id = ? and r.withdrawn_at is null
                  and (exists (select 1 from recall_pulls p where p.tenant_id = b.tenant_id and p.recall_batch_id = b.id and p.document_id = ?)
                       or b.number_key = (select upper(btrim(x.number)) from batches x where x.id = ?))
             ) as e',
            [$lot->branch_id, $lot->product_id, $lot->document_id, $lot->batch_id],
        )->e;
    }

    /** @param array<int, object> $facts BatchFacts::forBranch */
    private static function anyOnShelf(array $facts, int $productId, string $key): bool
    {
        foreach ($facts as $f) {
            if ($f->product_id === $productId && ! $f->confirmed_gone && self::key($f->number) === $key) {
                return true;
            }
        }

        return false;
    }
}

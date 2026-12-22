<?php

namespace App\Modules\Stock;

use App\Modules\Stock\Data\ReceivedBatchData;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Tenancy\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Batches at receiving and receipt lots (STK-2, SAF-2; Q-174 to Q-176; core-tables.md section
 * 19c): checks batch rows, works out the receiving warnings, finds or creates batches, writes
 * lots, and corrects a lot or a batch's MRP. A correction never changes a posted document (TXN-3).
 * Owner and manager only, inside the caller's tenant transaction.
 */
final class ReceiptLots
{
    /** Expiry within this many months of today is a warning (Q-175). */
    private const SOON_MONTHS = 6;

    /** Expiry more than this many years away is a warning (Q-175). */
    private const FAR_YEARS = 5;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly RecalledBatches $recalled,
    ) {}

    /** Whether the store records batches at receiving (Q-176). */
    public function enabled(Connection $db, object $tenancy): bool
    {
        return (bool) $db->selectOne('select batches_at_receiving from tenants where id = ?', [$tenancy->tenant_id])->batches_at_receiving;
    }

    /** "YYYY-MM" as the last day of that month (Q-175). */
    public static function expiryDate(string $month): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) !== 1 || (int) $m[2] < 1 || (int) $m[2] > 12) {
            throw new InvalidArgumentException("Expiry month {$month} is not YYYY-MM.");
        }

        return Carbon::create((int) $m[1], (int) $m[2], 1)->endOfMonth()->toDateString();
    }

    /**
     * A line's rows are complete and sum to its packs (Q-175).
     *
     * @param  list<ReceivedBatchData>  $rows
     */
    public function checkRows(array $rows, int $packs): void
    {
        if ($rows === []) {
            throw new ReceivingRefused('batches_missing');
        }
        $sum = 0;
        foreach ($rows as $row) {
            if ($row->packs < 1) {
                throw new ReceivingRefused('batch_split_mismatch');
            }
            $sum += $row->packs;
            if (! $row->notPrinted) {
                if (blank($row->number) || blank($row->expiryMonth) || $row->mrpPaisa === null || $row->mrpPaisa < 0) {
                    throw new ReceivingRefused('batch_incomplete');
                }
                self::expiryDate($row->expiryMonth);
            }
        }
        if ($sum !== $packs) {
            throw new ReceivingRefused('batch_split_mismatch');
        }
    }

    /** The product's largest pack units (the basis of a printed MRP, Q-061). */
    public function largestPackUnits(Connection $db, int $productId): int
    {
        return (int) $db->selectOne('select max(pack_units) as u from packs where product_id = ?', [$productId])->u;
    }

    /** MRP of the product's latest live lot that has one (its batch's current MRP), or null. */
    public function lastMrp(Connection $db, object $tenancy, int $productId): ?int
    {
        $row = $db->selectOne(
            'select coalesce(b.printed_mrp_paisa, l.printed_mrp_paisa) as mrp
             from receipt_lots l left join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             where l.tenant_id = ? and l.branch_id = ? and l.product_id = ? and l.replaced_by_correction_id is null and not l.not_printed
             order by l.received_at desc, l.id desc limit 1',
            [$tenancy->tenant_id, $tenancy->branch_id, $productId],
        );

        return $row === null ? null : (int) $row->mrp;
    }

    /**
     * Warning codes for one batch number, MRP and expiry received at a rate per pack (Q-175, Q-223).
     *
     * @return list<string>
     */
    public function warnings(Connection $db, object $tenancy, int $productId, int $packUnits, int $ratePaisa, ?int $mrpPaisa, ?string $expiryMonth, ?string $number): array
    {
        $codes = [];
        // A recalled number is recalled from the start (RX-5, Q-223).
        if (filled($number) && $this->recalled->covers($tenancy->branch_id, $productId, $number)) {
            $codes[] = 'batch_recalled';
        }
        if ($expiryMonth !== null) {
            $expiry = Carbon::parse(self::expiryDate($expiryMonth));
            $today = Carbon::today();
            if ($expiry->lt($today)) {
                $codes[] = 'expiry_past';
            } elseif ($expiry->lte($today->copy()->addMonths(self::SOON_MONTHS))) {
                $codes[] = 'expiry_soon';
            } elseif ($expiry->gt($today->copy()->addYears(self::FAR_YEARS))) {
                $codes[] = 'expiry_far';
            }
        }
        if ($mrpPaisa !== null) {
            $last = $this->lastMrp($db, $tenancy, $productId);
            if ($last !== null && $last !== $mrpPaisa) {
                $codes[] = 'mrp_differs_from_last_batch';
            }
            // Per unit: MRP / largest pack units below rate / pack units, in integers.
            if ($mrpPaisa * $packUnits < $ratePaisa * $this->largestPackUnits($db, $productId)) {
                $codes[] = 'mrp_below_rate';
            }
        }

        return $codes;
    }

    /**
     * The batch row of (product, number, expiry), created if new. An existing batch with another
     * MRP is refused unless $updateMrp, which changes it and records a correction (Q-175).
     */
    public function batch(Connection $db, object $tenancy, int $productId, string $number, string $expiryMonth, int $mrpPaisa, bool $updateMrp, int $userId): int
    {
        $expiry = self::expiryDate($expiryMonth);
        $existing = $db->selectOne(
            'select id, printed_mrp_paisa from batches where tenant_id = ? and branch_id = ? and product_id = ? and number = ? and expiry = ? for update',
            [$tenancy->tenant_id, $tenancy->branch_id, $productId, $number, $expiry],
        );

        if ($existing === null) {
            return (int) $db->selectOne(
                'insert into batches (tenant_id, legal_entity_id, branch_id, product_id, number, expiry, printed_mrp_paisa)
                 values (?, ?, ?, ?, ?, ?, ?) returning id',
                [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $productId, $number, $expiry, $mrpPaisa],
            )->id;
        }

        if ((int) $existing->printed_mrp_paisa !== $mrpPaisa) {
            if (! $updateMrp) {
                throw new ReceivingRefused('batch_mrp_differs');
            }
            $this->setBatchMrp($db, $tenancy, (int) $existing->id, (int) $existing->printed_mrp_paisa, $mrpPaisa, $userId);
        }

        return (int) $existing->id;
    }

    /**
     * Writes a lot.
     *
     * @param  array{document_id: int, product_id: int, batch_id: ?int, not_printed: bool, mrp: ?int, units: int, margin_pack_units: int, received_at: string, supplier_id: int, quick_receive_line_id: ?int}  $lot
     */
    public function insert(Connection $db, object $tenancy, array $lot): int
    {
        return (int) $db->selectOne(
            'insert into receipt_lots (tenant_id, legal_entity_id, branch_id, document_id, product_id, batch_id, not_printed, printed_mrp_paisa,
                                       units_base_units, margin_pack_units, received_at, supplier_id, quick_receive_line_id)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
            [
                $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $lot['document_id'], $lot['product_id'], $lot['batch_id'],
                $lot['not_printed'], $lot['mrp'], $lot['units'], $lot['margin_pack_units'], $lot['received_at'], $lot['supplier_id'], $lot['quick_receive_line_id'],
            ],
        )->id;
    }

    /**
     * The batch id (null for "not printed") and MRP of a checked row.
     *
     * @return array{0: ?int, 1: ?int}
     */
    public function resolveRow(Connection $db, object $tenancy, int $productId, ReceivedBatchData $row, int $userId): array
    {
        if ($row->notPrinted) {
            return [null, null];
        }

        return [$this->batch($db, $tenancy, $productId, (string) $row->number, (string) $row->expiryMonth, (int) $row->mrpPaisa, $row->updateBatchMrp, $userId), (int) $row->mrpPaisa];
    }

    /** A new correction row; returns its id. */
    public function correction(Connection $db, object $tenancy, string $kind, int $userId, ?int $documentId = null, ?int $batchId = null, ?int $oldMrp = null, ?int $newMrp = null): int
    {
        return (int) $db->selectOne(
            'insert into lot_corrections (tenant_id, legal_entity_id, branch_id, kind, batch_id, old_mrp_paisa, new_mrp_paisa, document_id, user_id, created_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, now()) returning id',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $kind, $batchId, $oldMrp, $newMrp, $documentId, $userId],
        )->id;
    }

    /** Marks live lots replaced by a correction (Q-175). */
    public function replace(Connection $db, object $tenancy, array $lotIds, int $correctionId): void
    {
        foreach ($lotIds as $lotId) {
            $db->update(
                'update receipt_lots set replaced_by_correction_id = ? where tenant_id = ? and id = ? and replaced_by_correction_id is null',
                [$correctionId, $tenancy->tenant_id, $lotId],
            );
        }
    }

    private function setBatchMrp(Connection $db, object $tenancy, int $batchId, int $old, int $new, int $userId): int
    {
        $db->update('update batches set printed_mrp_paisa = ? where tenant_id = ? and id = ?', [$new, $tenancy->tenant_id, $batchId]);

        return $this->correction($db, $tenancy, 'batch_mrp', $userId, batchId: $batchId, oldMrp: $old, newMrp: $new);
    }

    /** The MRP to prefill for a product: its last batch's, else the largest pack's reference MRP (Q-175). */
    public function suggestedMrp(int $productId, User $by): int
    {
        $tenancy = $this->access->authorize($by);
        $db = $this->db->connection();

        return $this->lastMrp($db, $tenancy, $productId) ?? (int) $db->selectOne(
            'select reference_mrp_paisa from packs where product_id = ? order by pack_units desc, id limit 1',
            [$productId],
        )->reference_mrp_paisa;
    }

    /**
     * Replaces a live lot with rows in packs of the pack it was received in, summing to its units,
     * keeping its document, received time, supplier and quick-receive line (Q-175). A row naming an
     * existing batch of the product uses it (Q-176). Returns the correction id.
     *
     * @param  list<ReceivedBatchData>  $rows
     */
    public function correct(int $lotId, array $rows, User $by): int
    {
        $tenancy = $this->access->authorize($by, 'correct receipt lots');
        $db = $this->db->connection();

        return $db->transaction(function () use ($db, $tenancy, $lotId, $rows, $by) {
            $lot = $db->selectOne(
                'select * from receipt_lots where tenant_id = ? and branch_id = ? and id = ? for update',
                [$tenancy->tenant_id, $tenancy->branch_id, $lotId],
            );
            if ($lot === null) {
                throw new InvalidArgumentException("Receipt lot {$lotId} is not this branch's.");
            }
            if ($lot->replaced_by_correction_id !== null) {
                throw new ReceivingRefused('lot_replaced');
            }
            $packUnits = (int) $lot->margin_pack_units;
            if ((int) $lot->units_base_units % $packUnits !== 0) {
                throw new ReceivingRefused('batch_split_mismatch');
            }
            $this->checkRows($rows, intdiv((int) $lot->units_base_units, $packUnits));

            $correction = $this->correction($db, $tenancy, 'lot', $by->id);
            $this->replace($db, $tenancy, [$lotId], $correction);
            foreach ($rows as $row) {
                [$batchId, $mrp] = $this->resolveRow($db, $tenancy, (int) $lot->product_id, $row, $by->id);
                $this->insert($db, $tenancy, [
                    'document_id' => (int) $lot->document_id, 'product_id' => (int) $lot->product_id, 'batch_id' => $batchId,
                    'not_printed' => $row->notPrinted, 'mrp' => $mrp, 'units' => $row->packs * $packUnits, 'margin_pack_units' => $packUnits,
                    'received_at' => $lot->received_at, 'supplier_id' => (int) $lot->supplier_id, 'quick_receive_line_id' => $lot->quick_receive_line_id,
                ]);
            }

            return $correction;
        });
    }

    /** Corrects a batch's printed MRP; counters get it as they get a receipt (Q-176). Returns the correction id. */
    public function correctBatchMrp(int $batchId, int $mrpPaisa, User $by): int
    {
        $tenancy = $this->access->authorize($by, 'correct a batch MRP');
        if ($mrpPaisa < 0) {
            throw new InvalidArgumentException('An MRP is not negative.');
        }
        $db = $this->db->connection();

        return $db->transaction(function () use ($db, $tenancy, $batchId, $mrpPaisa, $by) {
            $batch = $db->selectOne(
                'select printed_mrp_paisa from batches where tenant_id = ? and branch_id = ? and id = ? for update',
                [$tenancy->tenant_id, $tenancy->branch_id, $batchId],
            );
            if ($batch === null) {
                throw new InvalidArgumentException("Batch {$batchId} is not this branch's.");
            }

            return $this->setBatchMrp($db, $tenancy, $batchId, (int) $batch->printed_mrp_paisa, $mrpPaisa, $by->id);
        });
    }
}

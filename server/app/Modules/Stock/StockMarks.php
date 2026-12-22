<?php

namespace App\Modules\Stock;

use App\Modules\Tenancy\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * A shelf check's known facts (STK-2; Q-174, Q-176, Q-180; core-tables.md section 19d
 * `stock_marks`), by an owner or manager, in the caller's tenant transaction. No stock moves; the
 * shelf estimate reads the marks, and counters get the changed batches and shelf MRPs.
 *
 * - batchGone: the batch's lots received at or before the mark are no longer reached.
 * - oldStockGone: the stock from before lots began is no longer reached, even when uncounted.
 * - batchSeen: a batch seen on the shelf (found or created as at receiving), live until sales
 *   since pass the units seen plus a margin, or stock on hand reaches 0.
 */
final class StockMarks
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly ReceiptLots $lots,
    ) {}

    public function batchGone(int $productId, int $batchId, User $by): void
    {
        $tenancy = $this->access->authorize($by, 'record a shelf check');
        $db = $this->db->connection();
        $batch = $db->selectOne('select product_id from batches where id = ? and branch_id = ?', [$batchId, $tenancy->branch_id]);
        if ($batch === null || (int) $batch->product_id !== $productId) {
            throw new InvalidArgumentException("Batch {$batchId} is not a batch of product {$productId}.");
        }

        $this->mark($db, $tenancy, $productId, 'batch_gone', $batchId, null, null, $by);
    }

    /** For a recall pull (Q-225): the shelf was checked for the batch. The caller has authorised it. */
    public function confirmGone(Connection $db, object $tenancy, int $productId, int $batchId, User $by): void
    {
        $this->mark($db, $tenancy, $productId, 'batch_gone', $batchId, null, null, $by);
    }

    /** For a recalled lot released after the recall was withdrawn (Q-227): the batch is back on the shelf. The caller has authorised it. */
    public function backOnShelf(Connection $db, object $tenancy, int $productId, int $batchId, int $units, User $by): void
    {
        $this->mark($db, $tenancy, $productId, 'batch_seen', $batchId, $units, $this->largestPack($db, $productId), $by);
    }

    public function oldStockGone(int $productId, User $by): void
    {
        $tenancy = $this->access->authorize($by, 'record a shelf check');

        $this->mark($this->db->connection(), $tenancy, $productId, 'old_stock_gone', null, null, null, $by);
    }

    /**
     * @param  string  $expiryMonth  YYYY-MM, the end of that month
     * @param  int  $mrpPaisa  for the product's largest pack (Q-061)
     */
    public function batchSeen(int $productId, string $number, string $expiryMonth, int $mrpPaisa, int $units, User $by, bool $updateBatchMrp = false): void
    {
        $tenancy = $this->access->authorize($by, 'record a shelf check');
        $number = trim($number);
        if ($number === '' || $units < 1 || $mrpPaisa < 0) {
            throw new InvalidArgumentException('A batch seen needs its number, an MRP and at least one unit.');
        }
        $db = $this->db->connection();

        $db->transaction(function () use ($db, $tenancy, $productId, $number, $expiryMonth, $mrpPaisa, $units, $by, $updateBatchMrp) {
            $batchId = $this->lots->batch($db, $tenancy, $productId, $number, $expiryMonth, $mrpPaisa, $updateBatchMrp, $by->id);
            $this->mark($db, $tenancy, $productId, 'batch_seen', $batchId, $units, $this->largestPack($db, $productId), $by);
        });
    }

    private function largestPack(Connection $db, int $productId): int
    {
        return max((int) $db->selectOne('select max(pack_units) as u from packs where product_id = ?', [$productId])->u, 1);
    }

    private function mark(Connection $db, object $tenancy, int $productId, string $kind, ?int $batchId, ?int $units, ?int $margin, User $by): void
    {
        if ($db->selectOne('select 1 from tenant_products where branch_id = ? and product_id = ?', [$tenancy->branch_id, $productId]) === null) {
            throw new InvalidArgumentException("Product {$productId} is not activated in this branch.");
        }

        $db->insert(
            'insert into stock_marks (tenant_id, legal_entity_id, branch_id, product_id, kind, batch_id, units_seen, margin_pack_units,
                                      marked_at, created_by_user_id, change_xid)
             values (?, ?, ?, ?, ?, ?, ?, ?, now(), ?, pg_current_xact_id())',
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $productId, $kind, $batchId, $units, $margin, $by->id],
        );
    }
}

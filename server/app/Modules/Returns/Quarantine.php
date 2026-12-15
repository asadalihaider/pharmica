<?php

namespace App\Modules\Returns;

use App\Modules\Stock\BackOfficeDocument;
use App\Modules\Stock\CostLedger;
use App\Modules\Stock\StockLedger;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Releasing or writing off a quarantine lot on the web (RET-1, STK-4, PRM-2; Q-162; core-tables.md
 * section 19b `return_lines`), by a user whose role has `release_quarantine`, inside the
 * back-office request's tenant transaction. A whole lot at a time:
 *
 * - release: a `quarantine_release` document moves the units from quarantine to saleable and back
 *   into the product's cost state at the lot's cost (as a sale reversed, STK-3);
 * - write off: a `quarantine_write_off` document moves them to written off and posts a WRITE_OFF
 *   fact of the lot's cost; the average is untouched.
 */
final class Quarantine
{
    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly BackOfficeDocument $documents,
        private readonly StockLedger $ledger,
        private readonly CostLedger $costs,
    ) {}

    /** @throws AuthorizationException|InvalidArgumentException */
    public function release(int $lotId, User $by): void
    {
        $this->resolve($lotId, $by, 'quarantine_release', 'released');
    }

    /** @throws AuthorizationException|InvalidArgumentException */
    public function writeOff(int $lotId, User $by): void
    {
        $this->resolve($lotId, $by, 'quarantine_write_off', 'written_off');
    }

    private function resolve(int $lotId, User $by, string $docType, string $state): void
    {
        $this->authorize($by);
        $db = DB::connection();

        $lot = $db->selectOne("select * from return_lines where id = ? and state = 'quarantine' for update", [$lotId]);
        if ($lot === null) {
            throw new InvalidArgumentException("Quarantine lot [{$lotId}] is not in quarantine.");
        }

        $states = $state === 'released' ? $this->costs->lock($db, $lot, [(int) $lot->product_id]) : [];
        $document = $this->documents->create($db, $lot, $docType, (int) $by->id);
        $units = (int) $lot->quantity_base_units;
        $batchId = $lot->batch_id === null ? null : (int) $lot->batch_id;

        $this->ledger->record($db, $lot, $document, [
            ['product_id' => (int) $lot->product_id, 'batch_id' => $batchId, 'stock_state' => 'quarantine', 'quantity_base_units' => -$units, 'source_line_id' => $lot->line_id],
            ['product_id' => (int) $lot->product_id, 'batch_id' => $batchId, 'stock_state' => $state === 'released' ? 'saleable' : 'written_off', 'quantity_base_units' => $units, 'source_line_id' => $lot->line_id],
        ]);

        if ($state === 'released') {
            $cost = $states[(int) $lot->product_id];
            $this->costs->restore($cost, $units, (int) $lot->cost_paisa);
            $this->costs->save($db, $lot, $cost);
        } else {
            $this->costs->fact($db, $lot, $document->id, $lot->line_id, (int) $lot->product_id, 'WRITE_OFF', (int) $lot->cost_paisa);
        }

        $db->update('update return_lines set state = ?, resolved_document_id = ? where id = ?', [$state, $document->id, $lotId]);
    }

    private function authorize(User $by): void
    {
        if (! Permissions::allows($by->role, Permissions::RELEASE_QUARANTINE)) {
            throw new AuthorizationException('Only a user allowed to release quarantine can do this.');
        }

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Quarantine changes run inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

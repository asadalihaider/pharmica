<?php

namespace App\Modules\Sync;

use Illuminate\Support\Facades\DB;

/**
 * Every device's posted-through sequence mark in a branch (TXN-1, STK-10): one mark per
 * (device, install epoch) registered in the branch, the highest device sequence posted, 0 if
 * none. Each device's documents post in sequence order. /sync/state reports these marks and each
 * count records them (Q-098). Runs inside the caller's tenant transaction.
 */
final class PostedThrough
{
    /** @return list<array{device_id: int, install_epoch: int, device_sequence: int}> */
    public function marks(int $branchId): array
    {
        return array_map(fn (object $m) => [
            'device_id' => (int) $m->device_id,
            'install_epoch' => (int) $m->install_epoch,
            'device_sequence' => (int) $m->device_sequence,
        ], DB::select(
            "select e.device_id, e.install_epoch,
                    coalesce((select max(i.device_sequence)
                              from inbox i
                              join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
                              where i.tenant_id = e.tenant_id and i.device_id = e.device_id
                                and i.install_epoch = e.install_epoch
                                and p.status in ('posted', 'posted_flagged')), 0) as device_sequence
             from device_epochs e
             where e.branch_id = ?
             order by e.device_id, e.install_epoch",
            [$branchId],
        ));
    }
}

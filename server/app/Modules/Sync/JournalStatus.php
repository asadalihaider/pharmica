<?php

namespace App\Modules\Sync;

use App\Modules\Posting\PostingRecorder;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The state of the device's journal drive as reported with a batch (SYN-2; sync-api.yaml
 * DocumentBatch journal_status and journal_status_since; core-tables.md devices; Q-077). The
 * latest report replaces the previous one, with the server time it arrived; a batch without a
 * journal_status leaves it as it was. No push alert in R1: the back office reads it.
 */
final class JournalStatus
{
    public const STATUSES = ['ok', 'missing', 'failing'];

    /** Must run inside the device's tenant transaction. */
    public function record(TenantContext $device, string $status, ?string $since): void
    {
        DB::update(
            'update devices set journal_status = ?, journal_status_since = ?, journal_status_reported_at = now() where id = ?',
            [$status, $since === null ? null : PostingRecorder::utc($since), $device->deviceId],
        );
    }
}

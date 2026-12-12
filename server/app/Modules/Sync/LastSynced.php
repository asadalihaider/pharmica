<?php

namespace App\Modules\Sync;

use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * devices.last_synced_at: the server time of the device's latest push or /sync/state call (STK-10,
 * Q-106), for the count screen's warning about devices not synced since the count started.
 */
final class LastSynced
{
    /** Must run inside the device's tenant transaction. */
    public function record(TenantContext $device): void
    {
        DB::update('update devices set last_synced_at = now() where id = ?', [$device->deviceId]);
    }
}

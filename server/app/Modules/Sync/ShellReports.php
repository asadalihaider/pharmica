<?php

namespace App\Modules\Sync;

use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Records what a counter's shell reports on each /sync/state call (Q-176; sync-api.yaml
 * X-Shell-Version and X-Shell-Capabilities; core-tables.md `devices`): its version, for the
 * Devices screen, and whether it has the price fix (`shelf-mrp`). The mark is set the first time
 * the capability is reported and cleared by any call without it, so a counter reinstalled from an
 * old installer stops receiving batches.
 */
final class ShellReports
{
    public const SHELF_MRP = 'shelf-mrp';

    /** Must run inside the device's tenant transaction, before StateFeed::pull. */
    public function record(TenantContext $device, ?string $version, ?string $capabilities): void
    {
        $version = $version === null ? null : mb_substr(trim($version), 0, 50);
        $fixed = in_array(self::SHELF_MRP, array_map('trim', explode(',', (string) $capabilities)), true);

        DB::update(
            'update devices set shell_version = ?,
                    shelf_mrp_since_xid = case when ? then coalesce(shelf_mrp_since_xid, pg_current_xact_id()) else null end
             where id = ?',
            [$version === '' ? null : $version, $fixed, $device->deviceId],
        );
    }
}

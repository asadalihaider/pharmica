<?php

namespace App\Modules\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * The tenant IDs, for scheduled jobs that then run one tenant transaction each (TEN-2).
 * Read through the narrow SECURITY DEFINER function list_tenant_ids() (Q-036).
 */
final class TenantDirectory
{
    /** @return list<int> */
    public function ids(): array
    {
        return array_map(fn ($row) => (int) $row->id, DB::select('select id from list_tenant_ids() as id'));
    }
}

<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Audit\Audit;
use App\Modules\Support\Console\RunsAsStaff;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantHosts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Netrex turns a store's premium activity summary email on or off (AUD-1, Q-188; core-tables.md
 * `tenants.activity_summary`). Run as the owner role; the application role cannot change it. The
 * change is an audit event in the store's trail.
 */
final class SetActivitySummary extends Command
{
    use RunsAsStaff;

    public const FREQUENCIES = ['off', 'daily', 'weekly'];

    protected $signature = 'tenant:activity-summary
        {--tenant= : The store\'s slug}
        {--frequency= : off, daily or weekly}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = "Set how often a store's owners get the activity summary email";

    public function handle(TenantHosts $hosts, Audit $audit): int
    {
        $frequency = (string) $this->option('frequency');
        if (! in_array($frequency, self::FREQUENCIES, true)) {
            $this->error("[{$frequency}] is not off, daily or weekly.");

            return self::FAILURE;
        }
        $tenantId = $hosts->tenantIdForSlug((string) $this->option('tenant'));
        if ($tenantId === null) {
            $this->error('No store has the slug ['.$this->option('tenant').'].');

            return self::FAILURE;
        }

        return $this->asStaff('activity_summary', $tenantId, function () use ($audit, $tenantId, $frequency): int {
            $db = DB::connection('pgsql_owner');
            $before = $db->transaction(function () use ($db, $tenantId, $frequency): string {
                $db->select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]); // tenants has forced RLS
                $before = (string) $db->selectOne('select activity_summary from tenants where id = ?', [$tenantId])->activity_summary;
                $db->update('update tenants set activity_summary = ? where id = ?', [$frequency, $tenantId]);

                return $before;
            });
            $audit->outside('netrex.activity_summary', after: ['activity_summary' => $frequency, 'was' => $before], context: new TenantContext(tenantId: $tenantId, role: ''));
            $this->info("Activity summary for [{$this->option('tenant')}]: {$frequency}.");

            return self::SUCCESS;
        });
    }
}

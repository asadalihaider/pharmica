<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Support\Console\RunsAsStaff;
use App\Modules\Tenancy\StoreOperations;
use App\Modules\Tenancy\TenantHosts;
use Illuminate\Console\Command;

/**
 * Netrex turns a store's premium activity summary email on or off (AUD-1, Q-188; core-tables.md
 * `tenants.activity_summary`). Run as the owner role; the application role cannot change it. The
 * change is an audit event in the store's trail.
 */
final class SetActivitySummary extends Command
{
    use RunsAsStaff;

    protected $signature = 'tenant:activity-summary
        {--tenant= : The store\'s slug}
        {--frequency= : off, daily or weekly}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = "Set how often a store's owners get the activity summary email";

    public function handle(TenantHosts $hosts, StoreOperations $stores): int
    {
        $frequency = (string) $this->option('frequency');
        if (! in_array($frequency, StoreOperations::FREQUENCIES, true)) {
            $this->error("[{$frequency}] is not off, daily or weekly.");

            return self::FAILURE;
        }
        $tenantId = $hosts->tenantIdForSlug((string) $this->option('tenant'));
        if ($tenantId === null) {
            $this->error('No store has the slug ['.$this->option('tenant').'].');

            return self::FAILURE;
        }

        return $this->asStaff('activity_summary', $tenantId, function () use ($stores, $frequency): int {
            $stores->setActivitySummary((string) $this->option('tenant'), $frequency);
            $this->info("Activity summary for [{$this->option('tenant')}]: {$frequency}.");

            return self::SUCCESS;
        });
    }
}

<?php

namespace App\Modules\Audit\Console;

use App\Modules\Audit\AuditChain;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantDirectory;
use App\Modules\Tenancy\TenantHosts;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Console\Command;

/**
 * Re-checks the audit hash chain of one store, or of every store (AUD-1, Q-185). Fails and names
 * the first day whose window no longer matches the rows.
 */
final class VerifyAudit extends Command
{
    protected $signature = 'audit:verify {--tenant= : The store\'s slug; every store when not given}';

    protected $description = 'Re-check the audit hash chain against the audit rows and inbox hashes';

    public function handle(TenantDirectory $tenants, TenantHosts $hosts, TenantTransaction $transaction, AuditChain $chain): int
    {
        $slug = $this->option('tenant');
        $ids = $tenants->ids();
        if (is_string($slug)) {
            $id = $hosts->tenantIdForSlug($slug);
            if ($id === null) {
                $this->error("No store has the slug [{$slug}].");

                return self::FAILURE;
            }
            $ids = [$id];
        }

        $broken = 0;
        foreach ($ids as $tenantId) {
            $date = $transaction->run(new TenantContext(tenantId: $tenantId, role: ''), fn () => $chain->firstBroken());
            if ($date !== null) {
                $this->error("Store {$tenantId}: the audit chain differs from {$date}.");
                $broken++;
            }
        }

        if ($broken > 0) {
            return self::FAILURE;
        }

        $this->info('The audit chain holds.');

        return self::SUCCESS;
    }
}

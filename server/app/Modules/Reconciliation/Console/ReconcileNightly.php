<?php

namespace App\Modules\Reconciliation\Console;

use App\Modules\Reconciliation\Reconciliation;
use App\Modules\Reports\BusinessDays;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantDirectory;
use App\Modules\Tenancy\TenantTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The nightly job (ACC-2, ACC-5; Q-037, Q-181, Q-183): for each tenant, in its own tenant
 * transaction, close the business days that are due (Asia/Karachi), then reconcile. Each difference
 * is logged at error level and the command fails when there is any; nothing is corrected.
 * `monitor:check` alerts on product-quantity and khata differences of the latest run (REC-5, Q-191).
 */
final class ReconcileNightly extends Command
{
    protected $signature = 'reconcile:nightly';

    protected $description = 'Close due business days, then reconcile stock, khata, distributors and shift closings';

    public function handle(TenantDirectory $tenants, TenantTransaction $transaction, BusinessDays $days, Reconciliation $reconciliation): int
    {
        $today = CarbonImmutable::now('Asia/Karachi')->format('Y-m-d');
        $found = 0;

        foreach ($tenants->ids() as $tenantId) {
            $context = new TenantContext(tenantId: $tenantId, role: '');
            $transaction->run($context, fn () => $days->closeDue($today));
            $runs = $transaction->run($context, fn () => $reconciliation->run('nightly'));

            foreach ($runs as $run) {
                foreach ($run['differences'] as $difference) {
                    Log::error('Reconciliation difference (ACC-2)', ['tenant_id' => $tenantId, 'branch_id' => $run['branch_id'], 'run_id' => $run['run_id']] + $difference);
                    $found++;
                }
            }
        }

        if ($found > 0) {
            $this->error("{$found} reconciliation difference(s) found.");

            return self::FAILURE;
        }

        $this->info('Everything reconciles.');

        return self::SUCCESS;
    }
}

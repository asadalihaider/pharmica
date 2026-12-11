<?php

namespace App\Modules\Stock\Console;

use App\Modules\Stock\BalanceRecompute;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantDirectory;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Nightly recompute of stock balances from movements (STK-1). Each difference is logged at
 * error level and the command fails; balances are not corrected (Q-037). The alert channel
 * comes with the REC slice.
 */
final class RecomputeBalances extends Command
{
    protected $signature = 'stock:recompute';

    protected $description = 'Compare stock balances with the sum of stock movements and report every difference';

    public function handle(TenantDirectory $tenants, TenantTransaction $transaction, BalanceRecompute $recompute): int
    {
        $found = 0;

        foreach ($tenants->ids() as $tenantId) {
            $differences = $transaction->run(new TenantContext(tenantId: $tenantId, role: ''), fn () => $recompute->differences());

            foreach ($differences as $difference) {
                Log::error('Stock balance differs from movements (STK-1)', ['tenant_id' => $tenantId] + $difference);
                $found++;
            }
        }

        if ($found > 0) {
            $this->error("{$found} stock balance(s) differ from their movements.");

            return self::FAILURE;
        }

        $this->info('Stock balances match their movements.');

        return self::SUCCESS;
    }
}

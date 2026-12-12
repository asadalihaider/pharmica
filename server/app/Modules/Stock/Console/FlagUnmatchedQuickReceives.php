<?php

namespace App\Modules\Stock\Console;

use App\Modules\Stock\UnmatchedQuickReceives;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantDirectory;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Console\Command;

/** Flags quick-receives unmatched 48 hours after receipt, for every tenant (STK-6, Q-095). Scheduled hourly. */
final class FlagUnmatchedQuickReceives extends Command
{
    protected $signature = 'stock:flag-unmatched-quick-receives';

    protected $description = 'Flag quick-receives with no matching invoice 48 hours after receipt';

    public function handle(TenantDirectory $tenants, TenantTransaction $transaction, UnmatchedQuickReceives $unmatched): int
    {
        $flagged = 0;

        foreach ($tenants->ids() as $tenantId) {
            $flagged += $transaction->run(new TenantContext(tenantId: $tenantId, role: ''), fn () => $unmatched->flag());
        }

        $this->info("{$flagged} quick-receive(s) flagged as unmatched.");

        return self::SUCCESS;
    }
}

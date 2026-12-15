<?php

namespace App\Modules\Audit\Console;

use App\Modules\Audit\AuditChain;
use App\Modules\Audit\AuditDigests;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantDirectory;
use App\Modules\Tenancy\TenantTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Nightly (AUD-1, Q-185): for each tenant, in its own tenant transaction, close the audit windows of
 * every day before today (Asia/Karachi) that has none, then send the owners' digest when it is due.
 */
final class ChainAudit extends Command
{
    protected $signature = 'audit:chain {--today= : Today as YYYY-MM-DD (Asia/Karachi); defaults to now}';

    protected $description = "Close each store's daily audit hash-chain windows and send the owners' digest";

    public function handle(TenantDirectory $tenants, TenantTransaction $transaction, AuditChain $chain, AuditDigests $digests): int
    {
        $today = (string) ($this->option('today') ?? CarbonImmutable::now(AuditChain::TIME_ZONE)->format('Y-m-d'));
        $closed = 0;

        foreach ($tenants->ids() as $tenantId) {
            $context = new TenantContext(tenantId: $tenantId, role: '');
            $digest = $transaction->run($context, function () use ($chain, $digests, $tenantId, $today, &$closed) {
                $windows = $chain->close($tenantId, $today);
                $closed += count($windows);

                return $digests->due($tenantId, $today, $windows);
            });

            if ($digest !== null) {
                $digests->send($digest);
                $transaction->run($context, fn () => $digests->recordSent($digest));
            }
        }

        $this->info("{$closed} audit window(s) closed.");

        return self::SUCCESS;
    }
}

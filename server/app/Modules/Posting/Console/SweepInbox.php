<?php

namespace App\Modules\Posting\Console;

use App\Modules\Posting\Jobs\PostDeviceDocuments;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantDirectory;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Re-queues stage 2 for every (device, install epoch) with unposted inbox rows (TXN-1). Scheduled every minute. */
final class SweepInbox extends Command
{
    protected $signature = 'inbox:sweep';

    protected $description = 'Re-queue posting for every device with pending inbox rows';

    public function handle(TenantDirectory $tenants, TenantTransaction $transaction): int
    {
        foreach ($tenants->ids() as $tenantId) {
            $transaction->run(new TenantContext(tenantId: $tenantId, role: ''), function () use ($tenantId) {
                $streams = DB::select(
                    "select distinct i.device_id, i.install_epoch
                     from inbox i join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
                     where p.status = 'pending'
                     order by 1, 2"
                );

                foreach ($streams as $stream) {
                    PostDeviceDocuments::dispatch($tenantId, $stream->device_id, $stream->install_epoch);
                }
            });
        }

        return self::SUCCESS;
    }
}

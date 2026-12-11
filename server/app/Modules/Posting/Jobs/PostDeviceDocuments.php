<?php

namespace App\Modules\Posting\Jobs;

use App\Modules\Posting\DeviceStreamPoster;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Stage 2 for one device's install epoch, queued after the dispatching transaction commits.
 * It is idempotent: it posts whatever is pending, and the sweeper re-queues anything a lost
 * job left behind, so the queue is never the source of truth (TXN-1). The tenant travels
 * with the job, and each document runs in its own tenant transaction (TEN-2, TXN-5).
 */
final class PostDeviceDocuments implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $deviceId,
        public readonly int $installEpoch,
    ) {}

    public function handle(DeviceStreamPoster $poster): void
    {
        $poster->run($this->tenantId, $this->deviceId, $this->installEpoch);
    }
}

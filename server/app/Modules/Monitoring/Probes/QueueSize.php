<?php

namespace App\Modules\Monitoring\Probes;

use Illuminate\Support\Facades\Queue;

/** The number of jobs waiting on the watched queue (REC-5). */
class QueueSize
{
    public function size(): int
    {
        return Queue::size((string) config('monitoring.queue'));
    }
}

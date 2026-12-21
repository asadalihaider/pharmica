<?php

namespace App\Modules\Monitoring\Checks;

use App\Modules\Monitoring\Probes\QueueSize;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Queue\Failed\FailedJobProviderInterface;

/**
 * Queue backlog (more than 500 jobs waiting) and failed jobs (any job failed since the previous
 * check) (REC-5, Q-207). The failed job IDs already reported are kept in the cache.
 */
final class Queues implements Check
{
    private const SEEN = 'monitoring:failed_job_ids';

    public function __construct(private readonly QueueSize $queue, private readonly Repository $cache) {}

    public function failures(): array
    {
        $failures = [];
        $size = $this->queue->size();
        $limit = (int) config('monitoring.queue_max_jobs');

        if ($size > $limit) {
            $failures['queue_backlog'] = "Queue: {$size} jobs waiting on '".config('monitoring.queue')."' (limit {$limit})";
        }

        /** @var FailedJobProviderInterface $failer */
        $failer = app('queue.failer');
        $ids = array_map('strval', $failer->ids());
        $seen = $this->cache->get(self::SEEN, []);
        $new = array_values(array_diff($ids, $seen));
        $this->cache->forever(self::SEEN, $ids);

        if ($new !== []) {
            $failures['failed_jobs'] = 'Queue: '.count($new).' job(s) failed since the last check (php artisan queue:failed)';
        }

        return $failures;
    }
}

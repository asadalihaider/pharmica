<?php

namespace App\Modules\Monitoring\Checks;

use App\Modules\Monitoring\Probes\ArchiverStatus;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * WAL archive age (REC-2, REC-5; Q-207): with `archive_timeout = 60` a healthy server archives a
 * segment every minute, so the last one must be at most 5 minutes old, and the archiver's failure
 * count must not have risen since the previous check. Off unless MONITOR_WAL_REQUIRED.
 */
final class WalArchive implements Check
{
    private const BASELINE = 'monitoring:wal_failed_count';

    public function __construct(private readonly ArchiverStatus $archiver)
    {
        // The monitor's own store (file by default), so it works while Redis is down.
        $this->cache = Cache::store(config('monitoring.cache_store'));
    }

    private readonly Repository $cache;

    public function failures(): array
    {
        if (! config('monitoring.wal_required')) {
            return [];
        }

        $status = $this->archiver->read();
        $previous = $this->cache->get(self::BASELINE);
        $this->cache->forever(self::BASELINE, $status['failed_count']);
        $limit = (int) config('monitoring.wal_archive_max_minutes');
        $problems = [];

        if ($status['last_archived_at'] === null) {
            $problems[] = 'no WAL segment has been archived';
        } elseif ($status['last_archived_at']->lessThan(CarbonImmutable::now()->subMinutes($limit))) {
            $problems[] = 'the last WAL segment was archived '.$status['last_archived_at']->diffForHumans().", over {$limit} minutes ago";
        }

        if ($previous !== null && $status['failed_count'] > (int) $previous) {
            $problems[] = ($status['failed_count'] - (int) $previous).' archive attempt(s) failed since the last check';
        }

        return $problems === [] ? [] : ['wal_archive' => 'WAL archive: '.implode('; ', $problems)];
    }
}

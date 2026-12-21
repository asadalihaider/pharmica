<?php

namespace App\Modules\Monitoring\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the servers report in `host_status` (REC-2, REC-5; Q-207, Q-210): each host reported in the
 * last 15 minutes and uses at most 80 % of its disk; and, where backups are required, some host
 * has a successful pgBackRest backup and nightly dump in the last 26 hours, not followed by a
 * failure.
 */
final class Hosts implements Check
{
    public function failures(): array
    {
        $now = CarbonImmutable::now();
        $rows = DB::select('select * from host_status order by host');
        $failures = [];
        $staleBefore = $now->subMinutes((int) config('monitoring.host_report_max_minutes'));
        $diskLimit = (int) config('monitoring.disk_max_percent');

        foreach ($rows as $row) {
            $reported = CarbonImmutable::parse($row->reported_at);

            if ($reported->lessThan($staleBefore)) {
                $failures["host:{$row->host}"] = "{$row->host}: no report since {$reported->toDateTimeString()} UTC (its report-host cron may have stopped)";
            }

            if ($row->disk_used_percent !== null && (int) $row->disk_used_percent > $diskLimit) {
                $failures["disk:{$row->host}"] = "{$row->host}: disk {$row->disk_used_percent} % used (limit {$diskLimit} %)";
            }
        }

        if (config('monitoring.backups_required')) {
            foreach (['backup' => 'pgBackRest backup', 'dump' => 'nightly encrypted dump'] as $kind => $label) {
                $problem = $this->freshness($rows, $kind, $now);

                if ($problem !== null) {
                    $failures[$kind] = "Backups: {$label} {$problem}";
                }
            }
        }

        return $failures;
    }

    /** @param  list<object>  $rows */
    private function freshness(array $rows, string $kind, CarbonImmutable $now): ?string
    {
        $ok = null;
        $failed = null;

        foreach ($rows as $row) {
            $rowOk = $row->{"last_{$kind}_ok_at"} === null ? null : CarbonImmutable::parse($row->{"last_{$kind}_ok_at"});
            $rowFailed = $row->{"last_{$kind}_failed_at"} === null ? null : CarbonImmutable::parse($row->{"last_{$kind}_failed_at"});
            $ok = $rowOk !== null && ($ok === null || $rowOk->greaterThan($ok)) ? $rowOk : $ok;
            $failed = $rowFailed !== null && ($failed === null || $rowFailed->greaterThan($failed)) ? $rowFailed : $failed;
        }

        $hours = (int) config('monitoring.backup_max_hours');

        if ($failed !== null && ($ok === null || $failed->greaterThan($ok))) {
            return "failed at {$failed->toDateTimeString()} UTC";
        }

        if ($ok === null) {
            return 'has never succeeded';
        }

        if ($ok->lessThan($now->subHours($hours))) {
            return "last succeeded at {$ok->toDateTimeString()} UTC, over {$hours} hours ago";
        }

        return null;
    }
}

<?php

namespace App\Modules\Monitoring\Probes;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** PostgreSQL's WAL archiver statistics, readable by any role (REC-2, REC-5). */
class ArchiverStatus
{
    /** @return array{last_archived_at: ?CarbonImmutable, failed_count: int} */
    public function read(): array
    {
        $row = DB::selectOne('select last_archived_time, failed_count from pg_stat_archiver');

        return [
            'last_archived_at' => $row->last_archived_time === null ? null : CarbonImmutable::parse($row->last_archived_time),
            'failed_count' => (int) $row->failed_count,
        ];
    }
}

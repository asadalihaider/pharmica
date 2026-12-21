<?php

namespace App\Modules\Monitoring\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The catalog linking queue's same-day target (CAT-3, REC-5; Q-213): any open row past its due
 * time, read through `overdue_link_queue()`, since the application role cannot read the queue.
 */
final class LinkQueue implements Check
{
    public function failures(): array
    {
        $row = DB::selectOne('select overdue, oldest_due_at from overdue_link_queue()');

        if ((int) $row->overdue === 0) {
            return [];
        }

        $oldest = CarbonImmutable::parse($row->oldest_due_at)->setTimezone('Asia/Karachi')->format('Y-m-d H:i');

        return ['link_queue' => "Catalog linking queue: {$row->overdue} items past their same-day target, the oldest due {$oldest} (Asia/Karachi). Run catalog:queue."];
    }
}

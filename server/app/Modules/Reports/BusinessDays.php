<?php

namespace App\Modules\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Closing business days (ACC-5, SYN-8; Q-071, Q-181; core-tables.md section 19e), for the tenant
 * in context. A business date D of a branch closes, oldest first, only while D is before today
 * (Asia/Karachi):
 *
 * - all_shifts_closed: every device with a posted document dated D has a shift_close as its last
 *   posted document dated D (by install epoch, then device sequence);
 * - timeout: otherwise once D is at least two days before today, listing each such device's last
 *   shift dated D.
 *
 * Posting takes the branch's day lock shared (lockShared) and reads isClosed; closing takes it
 * exclusively, so a day never closes while one of its documents is still posting. A document
 * dated a closed day is flagged LATE_DOCUMENT.
 */
final class BusinessDays
{
    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * @return list<array{branch_id: int, business_date: string, closed_by: string}> what was closed
     */
    public function closeDue(string $today): array
    {
        $db = $this->db->connection();
        $cutoff = CarbonImmutable::createFromFormat('!Y-m-d', $today)->subDays(2)->format('Y-m-d');

        return $db->transaction(function () use ($db, $today, $cutoff) {
            $closed = [];

            foreach ($db->select('select tenant_id, legal_entity_id, id from branches order by id') as $branch) {
                $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::lockKey((int) $branch->tenant_id, (int) $branch->id)]);

                $dates = $db->select(
                    'select distinct d.business_date from documents d
                     where d.tenant_id = ? and d.branch_id = ? and d.business_date < ?::date
                       and not exists (select 1 from business_days b where b.tenant_id = d.tenant_id and b.branch_id = d.branch_id and b.business_date = d.business_date)
                     order by d.business_date',
                    [$branch->tenant_id, $branch->id, $today],
                );

                foreach ($dates as $date) {
                    $date = (string) $date->business_date;
                    $open = $this->openShifts($db, (int) $branch->tenant_id, (int) $branch->id, $date);

                    if ($open === []) {
                        $by = 'all_shifts_closed';
                    } elseif ($date <= $cutoff) {
                        $by = 'timeout';
                    } else {
                        continue;
                    }

                    $db->insert(
                        'insert into business_days (tenant_id, legal_entity_id, branch_id, business_date, closed_at, closed_by, open_shifts)
                         values (?, ?, ?, ?, clock_timestamp(), ?, ?::jsonb)',
                        [$branch->tenant_id, $branch->legal_entity_id, $branch->id, $date, $by, json_encode($by === 'timeout' ? $open : [])],
                    );
                    $closed[] = ['branch_id' => (int) $branch->id, 'business_date' => $date, 'closed_by' => $by];
                }
            }

            return $closed;
        });
    }

    /** Taken by stage 2 before it reads isClosed, in the posting transaction. */
    public function lockShared(Connection $db, int $tenantId, int $branchId): void
    {
        $db->select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [self::lockKey($tenantId, $branchId)]);
    }

    /** @return string|null when the branch's business date closed, or null while it is open */
    public function closedAt(Connection $db, int $tenantId, int $branchId, string $date): ?string
    {
        return $db->selectOne(
            'select closed_at from business_days where tenant_id = ? and branch_id = ? and business_date = ?',
            [$tenantId, $branchId, $date],
        )?->closed_at;
    }

    /**
     * Each device whose last posted document dated $date is not a shift_close, with that
     * document's shift.
     *
     * @return list<array{device_id: int, shift_id: string}>
     */
    private function openShifts(Connection $db, int $tenantId, int $branchId, string $date): array
    {
        $rows = $db->select(
            "select distinct on (i.device_id) i.device_id, d.doc_type, convert_from(i.raw_bytes, 'UTF8')::jsonb ->> 'shift_id' as shift_id
             from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where d.tenant_id = ? and d.branch_id = ? and d.business_date = ? and d.source = 'device'
             order by i.device_id, i.install_epoch desc, i.device_sequence desc, d.id desc",
            [$tenantId, $branchId, $date],
        );

        $open = [];
        foreach ($rows as $row) {
            if ($row->doc_type !== 'shift_close') {
                $open[] = ['device_id' => (int) $row->device_id, 'shift_id' => (string) $row->shift_id];
            }
        }

        return $open;
    }

    private static function lockKey(int $tenantId, int $branchId): string
    {
        return "business_day:{$tenantId}:{$branchId}";
    }
}

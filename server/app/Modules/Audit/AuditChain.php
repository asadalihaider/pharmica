<?php

namespace App\Modules\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The daily hash chain over a tenant's audit rows and inbox hashes (AUD-1, Q-185; core-tables.md
 * section 19f `audit_windows`). Runs inside the tenant's transaction, under row-level security. No
 * lock is taken on any write: only days before today are chained, and each once.
 */
final class AuditChain
{
    public const TIME_ZONE = 'Asia/Karachi';

    /**
     * An audit row's line, as the contract gives it. An operator command's server login is
     * appended when there is one, so rows without one hash as they did before (Q-197).
     */
    private const LINE = "(case when server_login is null
        then json_build_array(id, to_char(occurred_at at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US'), actor_user_id,
            staff_user_id, device_id, action, outcome, reason, subject_type, subject_id, before, after)
        else json_build_array(id, to_char(occurred_at at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US'), actor_user_id,
            staff_user_id, device_id, action, outcome, reason, subject_type, subject_id, before, after, server_login)
        end)::text";

    private const FROM = "(?::date)::timestamp at time zone 'Asia/Karachi'";

    private const TO = "((?::date) + 1)::timestamp at time zone 'Asia/Karachi'";

    /**
     * Closes every day before $today that has no window, oldest first.
     *
     * @return list<array{date: string, hash: string, audit_count: int, inbox_count: int}> the windows closed now, hashes in hex
     */
    public function close(int $tenantId, string $today): array
    {
        $last = DB::selectOne("select window_date::text as window_date, encode(sha256, 'hex') as hash from audit_windows order by window_date desc limit 1");
        $yesterday = CarbonImmutable::parse($today)->subDay()->format('Y-m-d');

        if ($last !== null) {
            $day = CarbonImmutable::parse($last->window_date)->addDay();
            $previous = hex2bin($last->hash);
        } else {
            $first = DB::selectOne(
                "select least(
                    (select min((occurred_at at time zone 'Asia/Karachi')::date) from audit_events),
                    (select min((received_at at time zone 'Asia/Karachi')::date) from inbox)
                 )::text as day",
            )->day;
            $day = CarbonImmutable::parse($first !== null && $first < $yesterday ? $first : $yesterday);
            $previous = str_repeat("\0", 32);
        }

        $closed = [];
        for (; $day->format('Y-m-d') < $today; $day = $day->addDay()) {
            $date = $day->format('Y-m-d');
            $window = $this->hash($previous, $date);

            DB::insert(
                'insert into audit_windows (tenant_id, window_date, audit_count, inbox_count, previous_sha256, sha256, closed_at)
                 values (?, ?, ?, ?, ?, ?, now())',
                [$tenantId, $date, $window['audit_count'], $window['inbox_count'], self::bytea($previous), self::bytea($window['hash'])],
            );

            $closed[] = ['date' => $date, 'hash' => bin2hex($window['hash']), 'audit_count' => $window['audit_count'], 'inbox_count' => $window['inbox_count']];
            $previous = $window['hash'];
        }

        return $closed;
    }

    /**
     * Recomputes every window from the rows as they are now.
     *
     * @return string|null the date of the first window that differs, or null when the chain holds
     */
    public function firstBroken(): ?string
    {
        $previous = str_repeat("\0", 32);

        foreach (DB::select("select window_date::text as window_date, audit_count, inbox_count, encode(previous_sha256, 'hex') as previous, encode(sha256, 'hex') as hash from audit_windows order by window_date") as $stored) {
            $window = $this->hash($previous, $stored->window_date);

            if ($stored->previous !== bin2hex($previous)
                || $stored->hash !== bin2hex($window['hash'])
                || (int) $stored->audit_count !== $window['audit_count']
                || (int) $stored->inbox_count !== $window['inbox_count']) {
                return $stored->window_date;
            }

            $previous = hex2bin($stored->hash);
        }

        return null;
    }

    /** @return list<object> the closed windows, newest first, hashes in hex */
    public function windows(int $limit = 60): array
    {
        return DB::select(
            "select window_date::text as window_date, audit_count, inbox_count, encode(sha256, 'hex') as hash, closed_at
             from audit_windows order by window_date desc limit ?",
            [$limit],
        );
    }

    /** @return array{hash: string, audit_count: int, inbox_count: int} hash as 32 raw bytes */
    private function hash(string $previous, string $date): array
    {
        $context = hash_init('sha256');
        hash_update($context, $previous);

        $lines = DB::select(
            'select '.self::LINE.' as line from audit_events
             where occurred_at >= '.self::FROM.' and occurred_at < '.self::TO.' order by id',
            [$date, $date],
        );
        foreach ($lines as $line) {
            hash_update($context, hash('sha256', $line->line, true));
        }

        $inbox = DB::select(
            "select encode(sha256, 'hex') as sha256 from inbox
             where received_at >= ".self::FROM.' and received_at < '.self::TO.' order by id',
            [$date, $date],
        );
        foreach ($inbox as $row) {
            hash_update($context, (string) hex2bin($row->sha256));
        }

        return ['hash' => hash_final($context, true), 'audit_count' => count($lines), 'inbox_count' => count($inbox)];
    }

    private static function bytea(string $bytes): string
    {
        return '\\x'.bin2hex($bytes);
    }
}

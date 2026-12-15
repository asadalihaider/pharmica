<?php

namespace App\Modules\Audit;

use App\Mail\AuditDigest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Who gets the audit digest and for which days (AUD-1, Q-185; core-tables.md
 * `tenants.audit_digest`). Sent once, by the run that closes yesterday's window: daily for
 * yesterday, or on Mondays for the 7 days before. Goes to every enabled owner. Sending is an audit
 * event `audit.digest_sent`.
 */
final class AuditDigests
{
    public function __construct(private readonly Audit $audit) {}

    /**
     * Read inside the tenant's transaction, after the windows are closed.
     *
     * @param  list<array{date: string}>  $closed  the windows closed by this run
     * @return array{store_name: string, emails: list<string>, days: list<array{date: string, hash: string, audit_count: int, inbox_count: int, support_sessions: int}>}|null
     */
    public function due(int $tenantId, string $today, array $closed): ?array
    {
        $yesterday = CarbonImmutable::parse($today)->subDay()->format('Y-m-d');
        if (! in_array($yesterday, array_column($closed, 'date'), true)) {
            return null;
        }

        $tenant = DB::selectOne('select name, audit_digest from tenants where id = ?', [$tenantId]);
        $from = match ($tenant->audit_digest) {
            'daily' => $yesterday,
            'weekly' => CarbonImmutable::parse($today)->isMonday() ? CarbonImmutable::parse($today)->subDays(7)->format('Y-m-d') : null,
            default => null,
        };
        if ($from === null) {
            return null;
        }

        $emails = array_column(DB::select("select email from users where role = 'owner' and disabled_at is null order by id"), 'email');
        if ($emails === []) {
            return null;
        }

        $days = array_map(fn (object $w) => [
            'date' => $w->window_date,
            'hash' => $w->hash,
            'audit_count' => (int) $w->audit_count,
            'inbox_count' => (int) $w->inbox_count,
            'support_sessions' => (int) $w->support_sessions,
        ], DB::select(
            "select w.window_date::text as window_date, encode(w.sha256, 'hex') as hash, w.audit_count, w.inbox_count,
                    (select count(*) from audit_events e
                     where e.action = 'sign_in' and e.outcome = 'done' and e.staff_user_id is not null
                       and (e.occurred_at at time zone 'Asia/Karachi')::date = w.window_date) as support_sessions
             from audit_windows w where w.window_date between ?::date and ?::date order by w.window_date",
            [$from, $yesterday],
        ));

        return ['store_name' => (string) $tenant->name, 'emails' => $emails, 'days' => $days];
    }

    /** @param array{store_name: string, emails: list<string>, days: list<array>} $digest */
    public function send(array $digest): void
    {
        foreach ($digest['emails'] as $email) {
            Mail::to($email)->send(new AuditDigest($digest['store_name'], $digest['days']));
        }
    }

    /** @param array{store_name: string, emails: list<string>, days: list<array{date: string}>} $digest */
    public function recordSent(array $digest): void
    {
        $this->audit->record('audit.digest_sent', after: [
            'recipients' => count($digest['emails']),
            'days' => array_column($digest['days'], 'date'),
        ]);
    }
}

<?php

namespace App\Modules\Audit;

use App\Mail\AuditDigest;
use App\Modules\Catalog\NewItemsSold;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The owners' email after the nightly chain (AUD-1; Q-185, Q-188; core-tables.md
 * `tenants.activity_summary`). Every store's enabled owners get the fingerprints at least weekly, so
 * any later change to the log, by anyone including Netrex, would show:
 * - activity summary off: on Mondays, the fingerprints of the 7 days before;
 * - weekly (premium): on Mondays, the activity summary of those 7 days with their fingerprints;
 * - daily (premium): every day, yesterday's activity summary with its fingerprint.
 * Sent once, by the run that closes yesterday's window. Sending is an audit event `audit.digest_sent`.
 */
final class AuditDigests
{
    /** Refusals counted apart; the rest are "other refusals". */
    private const SIGN_IN = 'sign_in';

    private const WRONG_PIN = 'wrong_pin';

    public function __construct(private readonly Audit $audit) {}

    /**
     * Read inside the tenant's transaction, after the windows are closed.
     *
     * @param  list<array{date: string}>  $closed  the windows closed by this run
     * @return array{store_name: string, emails: list<string>, days: list<array{date: string, hash: string}>, activity: array<string, int>|null, name_only_items: int}|null
     */
    public function due(int $tenantId, string $today, array $closed): ?array
    {
        $day = CarbonImmutable::parse($today);
        $yesterday = $day->subDay()->format('Y-m-d');
        if (! in_array($yesterday, array_column($closed, 'date'), true)) {
            return null;
        }

        $tenant = DB::selectOne('select name, activity_summary from tenants where id = ?', [$tenantId]);
        $weekStart = $day->subDays(7)->format('Y-m-d');
        [$from, $withActivity] = match ($tenant->activity_summary) {
            'daily' => [$yesterday, true],
            'weekly' => [$day->isMonday() ? $weekStart : null, true],
            default => [$day->isMonday() ? $weekStart : null, false],
        };
        if ($from === null) {
            return null;
        }

        $emails = array_column(DB::select("select email from users where role = 'owner' and disabled_at is null order by id"), 'email');
        if ($emails === []) {
            return null;
        }

        $days = array_map(fn (object $w) => ['date' => $w->window_date, 'hash' => $w->hash], DB::select(
            "select window_date::text as window_date, encode(sha256, 'hex') as hash
             from audit_windows where window_date between ?::date and ?::date order by window_date",
            [$from, $yesterday],
        ));

        return [
            'store_name' => (string) $tenant->name,
            'emails' => $emails,
            'days' => $days,
            'activity' => $withActivity ? $this->activity($from, $yesterday) : null,
            // Listed for the owner (CAT-3, Q-215): name-only provisional items sold on these days.
            'name_only_items' => app(NewItemsSold::class)->nameOnlyCount($from, $yesterday),
        ];
    }

    /** @param array{store_name: string, emails: list<string>, days: list<array>, activity: array<string, int>|null} $digest */
    public function send(array $digest): void
    {
        foreach ($digest['emails'] as $email) {
            Mail::to($email)->send(new AuditDigest($digest['store_name'], $digest['days'], $digest['activity'], $digest['name_only_items'] ?? 0));
        }
    }

    /** @param array{store_name: string, emails: list<string>, days: list<array{date: string}>, activity: array<string, int>|null} $digest */
    public function recordSent(array $digest): void
    {
        $this->audit->record('audit.digest_sent', after: [
            'recipients' => count($digest['emails']),
            'days' => array_column($digest['days'], 'date'),
            'activity' => $digest['activity'] !== null,
        ]);
    }

    /**
     * What happened in the store over the business dates (documents) or days (audit events,
     * Asia/Karachi) from $from to $to, all branches.
     *
     * @return array{sales: int, sales_paisa: int, returns: int, voids: int, cancellations: int, wrong_pins: int, failed_sign_ins: int, other_refusals: int, stock_documents: int, setting_changes: int, users_added: int, users_disabled: int, support_grants: int}
     */
    private function activity(string $from, string $to): array
    {
        $docs = DB::selectOne(
            "select count(*) filter (where d.doc_type = 'sale') as sales,
                    coalesce(sum((convert_from(i.raw_bytes, 'UTF8')::jsonb #>> '{body,total_paisa}')::bigint) filter (where d.doc_type = 'sale'), 0) as sales_paisa,
                    count(*) filter (where d.doc_type = 'return') as returns,
                    count(*) filter (where d.doc_type = 'sale_void') as voids,
                    count(*) filter (where d.doc_type = 'sale_cancel') as cancellations
             from documents d left join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where d.business_date between ?::date and ?::date",
            [$from, $to],
        );
        $events = DB::selectOne(
            "select count(*) filter (where outcome = 'refused' and reason = ?) as wrong_pins,
                    count(*) filter (where outcome = 'refused' and action = ?) as failed_sign_ins,
                    count(*) filter (where outcome = 'refused' and action <> ? and reason is distinct from ?) as other_refusals,
                    count(*) filter (where outcome = 'done' and action like 'document.%') as stock_documents,
                    count(*) filter (where outcome = 'done' and action like 'setting.%') as setting_changes,
                    count(*) filter (where outcome = 'done' and action = 'user.create') as users_added,
                    count(*) filter (where outcome = 'done' and action = 'user.disable') as users_disabled,
                    count(*) filter (where outcome = 'done' and action = 'support.grant') as support_grants
             from audit_events
             where (occurred_at at time zone 'Asia/Karachi')::date between ?::date and ?::date",
            [self::WRONG_PIN, self::SIGN_IN, self::SIGN_IN, self::WRONG_PIN, $from, $to],
        );

        return array_map('intval', [...(array) $docs, ...(array) $events]);
    }
}

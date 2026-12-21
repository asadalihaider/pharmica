<?php

namespace Tests\Feature\Audit;

use App\Mail\AuditDigest;
use App\Modules\Audit\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 15: the daily hash chain, the owners' fingerprint email and the activity summary (AUD-1;
 * Q-185, Q-188; core-tables.md section 19f `audit_windows` and `tenants.activity_summary`).
 *
 * `audit:chain --today=D` closes, per tenant, every day before D without a window, oldest first,
 * starting at the day of the tenant's first audit or inbox row (or the day before D when it has
 * none). Days are in Asia/Karachi. A window's hash is SHA-256 of the previous hash (32 zero bytes
 * first), then each audit row's line hash in id order, then each inbox sha256 in id order. After
 * chaining, one email (App\Mail\AuditDigest, public `storeName`, `days`, each day an array with
 * `date` and `hash` in hex, and `activity`, null for fingerprints only) goes to the tenant's enabled
 * owners: with the activity summary off, the fingerprints for the 7 days before D on Mondays; weekly,
 * the summary for those 7 days on Mondays; daily, the summary for the day before D. 2026-12-14 and
 * 2026-12-21 are Mondays. The audit trail is Netrex's: no tenant screen; `audit:trail` under a grant.
 */
class AuditChainTest extends TestCase
{
    use AuditFixtures, CostingFixtures, SalesFixtures, StoreSetupFixtures;

    private const ZERO = '0000000000000000000000000000000000000000000000000000000000000000';

    private array $acme;

    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
    }

    private function event(string $action, string $at): int
    {
        $this->asUser($this->acme, $this->owner, fn () => app(Audit::class)->record($action, 'tenant', $this->acme['tenant_id'], null, ['at' => $at]));
        $id = (int) $this->fixture()->selectOne('select max(id) as id from audit_events where tenant_id = ?', [$this->acme['tenant_id']])->id;
        $this->backdateEvent($id, $at);

        return $id;
    }

    /** The window hash worked out here from the contract (core-tables.md section 19f). */
    private function expectedHash(string $previousHex, string $from, string $to): string
    {
        $context = hash_init('sha256');
        hash_update($context, hex2bin($previousHex));
        $lines = $this->fixture()->select(
            "select json_build_array(id, to_char(occurred_at at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US'), actor_user_id,
                    staff_user_id, device_id, action, outcome, reason, subject_type, subject_id, before, after)::text as line
             from audit_events where tenant_id = ? and occurred_at >= ?::timestamptz and occurred_at < ?::timestamptz order by id",
            [$this->acme['tenant_id'], $from, $to],
        );
        foreach ($lines as $line) {
            hash_update($context, hash('sha256', $line->line, true));
        }
        $inbox = $this->fixture()->select(
            'select sha256 from inbox where tenant_id = ? and received_at >= ?::timestamptz and received_at < ?::timestamptz order by id',
            [$this->acme['tenant_id'], $from, $to],
        );
        foreach ($inbox as $row) {
            hash_update($context, is_resource($row->sha256) ? stream_get_contents($row->sha256) : $row->sha256);
        }

        return hash_final($context);
    }

    public function test_AUD_1_nightly_chain_closes_each_day_over_audit_rows_and_inbox_hashes(): void
    {
        // Two events on the 13th (Karachi), one just before its midnight and one on the 14th.
        $this->event('a.one', '2026-12-13 09:00:00+05');
        $this->event('a.two', '2026-12-13 23:59:59+05');
        $this->event('a.three', '2026-12-14 00:00:00+05');
        $product = $this->makeProduct();
        $device = $this->makeDevice($this->acme);
        $this->sendSale($device, $this->sale($device, 1, [$this->saleLine($product['product_id'], $product['pack_id'], 1)]))->assertOk();
        $this->sendSale($device, $this->sale($device, 2, [$this->saleLine($product['product_id'], $product['pack_id'], 1)]))->assertOk();
        $this->backdateInbox($this->acme, '2026-12-14 10:00:00+05');

        $this->artisan('audit:chain', ['--today' => '2026-12-15'])->assertSuccessful();

        $windows = $this->auditWindows($this->acme);
        $this->assertSame(['2026-12-13', '2026-12-14'], array_column($windows, 'window_date'));
        $this->assertSame([2, 0], [(int) $windows[0]->audit_count, (int) $windows[0]->inbox_count]);
        $this->assertSame([1, 2], [(int) $windows[1]->audit_count, (int) $windows[1]->inbox_count]);
        $this->assertSame(self::ZERO, $windows[0]->previous);
        $this->assertSame($this->expectedHash(self::ZERO, '2026-12-13 00:00:00+05', '2026-12-14 00:00:00+05'), $windows[0]->hash);
        $this->assertSame($windows[0]->hash, $windows[1]->previous);
        $this->assertSame($this->expectedHash($windows[0]->hash, '2026-12-14 00:00:00+05', '2026-12-15 00:00:00+05'), $windows[1]->hash);

        // Today is never closed: an event now is left for tomorrow's run.
        $this->assertNotContains('2026-12-15', array_column($windows, 'window_date'));
    }

    public function test_AUD_1_chain_links_windows_and_catches_up_missed_days(): void
    {
        // No email here (the 14th is a Monday): sending one is an event at the real clock's time,
        // which would fill an "empty" day. With no enabled owner, nothing is sent.
        $this->fixture()->update('update users set disabled_at = now() where id = ?', [$this->owner]);
        $this->event('a.one', '2026-12-12 12:00:00+05');
        $this->artisan('audit:chain', ['--today' => '2026-12-14'])->assertSuccessful();
        $this->assertSame(['2026-12-12', '2026-12-13'], array_column($this->auditWindows($this->acme), 'window_date'));

        // The job did not run for three nights: the next run closes every missed day, empty ones too.
        $this->artisan('audit:chain', ['--today' => '2026-12-17'])->assertSuccessful();
        $this->artisan('audit:chain', ['--today' => '2026-12-17'])->assertSuccessful(); // a second run adds nothing
        $windows = $this->auditWindows($this->acme);
        $this->assertSame(['2026-12-12', '2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16'], array_column($windows, 'window_date'));
        for ($i = 1; $i < count($windows); $i++) {
            $this->assertSame($windows[$i - 1]->hash, $windows[$i]->previous, "window {$windows[$i]->window_date} links the one before");
            $this->assertSame(hash('sha256', hex2bin($windows[$i]->previous)), $windows[$i]->hash, 'an empty day hashes only the previous hash');
        }

        // A store with no rows at all starts with the day before.
        $bravo = $this->makeTenant('bravo');
        $this->artisan('audit:chain', ['--today' => '2026-12-17'])->assertSuccessful();
        $this->assertSame(['2026-12-16'], array_column($this->auditWindows($bravo), 'window_date'));
    }

    public function test_AUD_1_verify_finds_a_changed_row(): void
    {
        $first = $this->event('a.one', '2026-12-12 12:00:00+05');
        $this->event('a.two', '2026-12-13 12:00:00+05');
        $this->artisan('audit:chain', ['--today' => '2026-12-15'])->assertSuccessful();
        $this->artisan('audit:verify', ['--tenant' => 'acme'])->assertSuccessful();

        // Someone with database access changes a past row (the fixture connection can).
        $this->fixture()->update("update audit_events set reason = 'nothing to see' where id = ?", [$first]);
        $this->artisan('audit:verify', ['--tenant' => 'acme'])
            ->expectsOutputToContain('2026-12-12')
            ->assertFailed();

        // Or deletes one.
        $this->fixture()->update('update audit_events set reason = null where id = ?', [$first]);
        $this->artisan('audit:verify', ['--tenant' => 'acme'])->assertSuccessful();
        $this->fixture()->delete('delete from audit_events where id = ?', [$first]);
        $this->artisan('audit:verify', ['--tenant' => 'acme'])
            ->expectsOutputToContain('2026-12-12')
            ->assertFailed();
    }

    public function test_AUD_1_fingerprints_emailed_weekly_to_every_owner(): void
    {
        Mail::fake();
        $this->makeUser($this->acme, 'owner', 'second-owner@acme.example');
        $gone = $this->makeUser($this->acme, 'owner', 'gone@acme.example');
        $this->fixture()->update('update users set disabled_at = now() where id = ?', [$gone]);
        $this->makeUser($this->acme, 'manager');
        $this->assertSame('off', $this->tenantBySlug('acme')->activity_summary, 'the activity summary is off by default');
        $this->event('a.one', '2026-12-13 12:00:00+05');

        // Tuesday the 15th: no email.
        $this->artisan('audit:chain', ['--today' => '2026-12-15'])->assertSuccessful();
        Mail::assertNothingSent();

        // Monday the 21st: the fingerprints of the 14th to the 20th, to each enabled owner, no activity.
        $this->artisan('audit:chain', ['--today' => '2026-12-21'])->assertSuccessful();
        Mail::assertSent(AuditDigest::class, 2);
        $byDate = array_column(array_map(fn ($w) => (array) $w, $this->auditWindows($this->acme)), 'hash', 'window_date');
        Mail::assertSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('owner@acme.example')
            && $mail->storeName === 'Acme Pharmacy'
            && $mail->activity === null
            && array_column($mail->days, 'date') === ['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20']
            && $mail->days[0]['hash'] === $byDate['2026-12-14']);
        Mail::assertSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('second-owner@acme.example'));
        Mail::assertNotSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('gone@acme.example') || $mail->hasTo('manager@acme.example'));
        $this->assertCount(1, $this->auditEvents($this->acme, 'audit.digest_sent'));
    }

    public function test_AUD_1_activity_summary_daily_or_weekly_set_by_netrex(): void
    {
        Mail::fake();
        $bravo = $this->makeTenant('bravo');
        $this->makeUser($bravo, 'owner');

        // Netrex sets it by an operator command; the application role cannot.
        $this->artisan('tenant:activity-summary', ['--tenant' => 'acme', '--frequency' => 'daily', '--staff' => $this->operatorStaff()])->assertSuccessful();
        $this->artisan('tenant:activity-summary', ['--tenant' => 'bravo', '--frequency' => 'weekly', '--staff' => $this->operatorStaff()])->assertSuccessful();
        $this->artisan('tenant:activity-summary', ['--tenant' => 'acme', '--frequency' => 'hourly', '--staff' => $this->operatorStaff()])->assertFailed();
        $this->artisan('tenant:activity-summary', ['--tenant' => 'nobody', '--frequency' => 'daily', '--staff' => $this->operatorStaff()])->assertFailed();
        $this->assertSame('daily', $this->tenantBySlug('acme')->activity_summary);
        try {
            $this->asUser($this->acme, $this->owner, fn () => DB::update("update tenants set activity_summary = 'off'"));
            $this->fail('The application role changed the activity summary.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('permission denied', $e->getMessage());
        }
        $this->assertStringNotContainsString('Activity summary', $this->pageText($this->acme, $this->owner, '/admin/store-settings'), 'not on the store screen');

        // Activity on the 14th (Karachi): a sale, a wrong PIN, a failed sign-in, a setting change.
        $product = $this->makeProduct();
        $device = $this->makeDevice($this->acme);
        $this->sendSale($device, $this->sale($device, 1, [$this->saleLine($product['product_id'], $product['pack_id'], 1)]))->assertOk();
        $this->fixture()->update("update documents set business_date = '2026-12-14' where tenant_id = ?", [$this->acme['tenant_id']]);
        $total = (int) json_decode($this->fixture()->selectOne(
            "select convert_from(i.raw_bytes, 'UTF8') as raw from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where d.tenant_id = ? and d.doc_type = 'sale'",
            [$this->acme['tenant_id']],
        )->raw)->body->total_paisa;
        $this->asUser($this->acme, $this->owner, fn () => app(Audit::class)->refused('approval', 'wrong_pin'));
        $this->asUser($this->acme, $this->owner, fn () => app(Audit::class)->refused('sign_in', 'bad_password'));
        $this->event('setting.return_window', '2026-12-14 11:00:00+05');
        foreach ($this->auditEvents($this->acme) as $e) {
            $this->backdateEvent((int) $e->id, '2026-12-14 12:00:00+05');
        }

        // Tuesday the 15th: acme's daily summary for the 14th; bravo (weekly) nothing.
        $this->artisan('audit:chain', ['--today' => '2026-12-15'])->assertSuccessful();
        Mail::assertSent(AuditDigest::class, 1);
        Mail::assertSent(AuditDigest::class, function (AuditDigest $mail) use ($total) {
            return $mail->hasTo('owner@acme.example')
                && array_column($mail->days, 'date') === ['2026-12-14']
                && $mail->activity['sales'] === 1
                && $mail->activity['sales_paisa'] === $total
                && $mail->activity['wrong_pins'] === 1
                && $mail->activity['failed_sign_ins'] === 1
                && $mail->activity['setting_changes'] === 1
                && $mail->activity['returns'] === 0
                && $mail->activity['support_grants'] === 0;
        });

        // Monday the 21st: acme daily for the 20th, bravo weekly for the 14th to the 20th.
        $this->artisan('audit:chain', ['--today' => '2026-12-21'])->assertSuccessful();
        Mail::assertSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('owner@acme.example') && array_column($mail->days, 'date') === ['2026-12-20'] && $mail->activity['sales'] === 0);
        Mail::assertSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('owner@bravo.example') && $mail->activity !== null && count($mail->days) === 7);
        Mail::assertSent(AuditDigest::class, 3);
    }

    public function test_AUD_1_audit_trail_not_a_tenant_screen_netrex_reads_it_under_grant(): void
    {
        $this->event('user.role', '2026-12-13 12:00:00+05');
        $this->assertSame(404, $this->statusFor($this->acme, $this->owner, '/admin/audit-log'), 'no audit page for the owner');

        $staff = $this->staffUser();
        $this->artisan('audit:trail', ['--tenant' => 'acme', '--staff' => 'ali@netrex.example'])
            ->expectsOutputToContain('no active support grant')
            ->assertFailed();
        $this->assertSame([], $this->auditEvents($this->acme, 'audit.view'));

        $this->grantSupport($this->acme, $this->owner);
        $this->artisan('audit:trail', ['--tenant' => 'acme', '--staff' => 'ali@netrex.example'])
            ->expectsOutputToContain('user.role')
            ->assertSuccessful();
        $this->artisan('audit:trail', ['--tenant' => 'acme', '--staff' => 'nobody@netrex.example'])->assertFailed();

        [$view] = $this->auditEvents($this->acme, 'audit.view');
        $this->assertSame($staff, (int) $view->staff_user_id, 'each reading names the staff member');
    }
}

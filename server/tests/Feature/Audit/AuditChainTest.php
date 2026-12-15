<?php

namespace Tests\Feature\Audit;

use App\Filament\Pages\AuditLog;
use App\Mail\AuditDigest;
use App\Modules\Audit\Audit;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 15: the daily hash chain and the owner's digest (AUD-1; Q-185; core-tables.md section 19f
 * `audit_windows` and `tenants.audit_digest`).
 *
 * `audit:chain --today=D` closes, per tenant, every day before D without a window, oldest first,
 * starting at the day of the tenant's first audit or inbox row (or the day before D when it has
 * none). Days are in Asia/Karachi. A window's hash is SHA-256 of the previous hash (32 zero bytes
 * first), then each audit row's line hash in id order, then each inbox sha256 in id order. After
 * chaining, the digest email (App\Mail\AuditDigest, public `storeName` and `days`, each day an array
 * with `date` and `hash` in hex) goes to the tenant's enabled owners: daily for the day before D,
 * or weekly on Mondays for the 7 days before D, or never ("off"). 2026-12-14 and 2026-12-21 are
 * Mondays.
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
        // No digest here: sending one is an event at the real clock's time, which would fill an "empty" day.
        $this->fixture()->update("update tenants set audit_digest = 'off'");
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

    public function test_AUD_1_digest_email_daily_weekly_or_off(): void
    {
        Mail::fake();
        $this->makeUser($this->acme, 'owner', 'second-owner@acme.example');
        $gone = $this->makeUser($this->acme, 'owner', 'gone@acme.example');
        $this->fixture()->update('update users set disabled_at = now() where id = ?', [$gone]);
        $this->makeUser($this->acme, 'manager');
        $bravo = $this->makeTenant('bravo');
        $this->makeUser($bravo, 'owner');
        $this->fixture()->update("update tenants set audit_digest = 'weekly' where id = ?", [$bravo['tenant_id']]);
        $charlie = $this->makeTenant('charlie');
        $this->makeUser($charlie, 'owner');
        $this->fixture()->update("update tenants set audit_digest = 'off' where id = ?", [$charlie['tenant_id']]);
        $this->assertSame('daily', $this->tenantBySlug('acme')->audit_digest, 'daily is the default');

        // Tuesday the 15th: acme's daily digest for the 14th; nothing weekly.
        $this->artisan('audit:chain', ['--today' => '2026-12-15'])->assertSuccessful();
        Mail::assertSent(AuditDigest::class, 2);
        Mail::assertSent(AuditDigest::class, function (AuditDigest $mail) {
            $window = $this->auditWindows($this->acme)[0];

            return $mail->hasTo('owner@acme.example')
                && $mail->storeName === 'Acme Pharmacy'
                && $mail->days === [['date' => '2026-12-14', 'hash' => $window->hash, 'audit_count' => (int) $window->audit_count, 'inbox_count' => 0, 'support_sessions' => 0]];
        });
        Mail::assertSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('second-owner@acme.example'));
        Mail::assertNotSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('gone@acme.example') || $mail->hasTo('manager@acme.example'));
        $this->assertCount(1, $this->auditEvents($this->acme, 'audit.digest_sent'));

        // Monday the 21st: acme daily for the 20th; bravo weekly for the 14th to the 20th; charlie never.
        $this->artisan('audit:chain', ['--today' => '2026-12-21'])->assertSuccessful();
        Mail::assertSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('owner@acme.example') && array_column($mail->days, 'date') === ['2026-12-20']);
        Mail::assertSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('owner@bravo.example') && array_column($mail->days, 'date') === [
            '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20',
        ]);
        Mail::assertNotSent(AuditDigest::class, fn (AuditDigest $mail) => $mail->hasTo('owner@charlie.example'));
        Mail::assertSent(AuditDigest::class, 5);
    }

    public function test_AUD_1_audit_page_is_owner_only_and_checks_chain(): void
    {
        $manager = $this->makeUser($this->acme, 'manager');
        $this->event('user.role', '2026-12-13 12:00:00+05');
        $this->artisan('audit:chain', ['--today' => '2026-12-15'])->assertSuccessful();

        $this->assertSame(403, $this->statusFor($this->acme, $manager, '/admin/audit-log'));
        $text = $this->pageText($this->acme, $this->owner, '/admin/audit-log');
        $this->assertStringContainsString('user.role', $text);
        $this->assertStringContainsString(substr($this->auditWindows($this->acme)[0]->hash, 0, 16), $text, 'the windows and their hashes are listed');

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(AuditLog::class)
            ->callAction('checkChain')
            ->assertNotified('Audit chain intact'));

        $this->fixture()->update("update audit_events set reason = 'changed' where tenant_id = ?", [$this->acme['tenant_id']]);
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(AuditLog::class)
            ->callAction('checkChain')
            ->assertNotified('Audit chain broken'));
    }
}

<?php

namespace Tests\Feature\Monitoring;

use App\Modules\Monitoring\Mail\MonitorAlert;
use App\Modules\Monitoring\Monitor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CostingFixtures;
use Tests\Support\MonitoringFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * `monitor:check`, scheduled every 5 minutes (REC-5; Q-206): one email to MONITOR_ALERT_EMAIL per
 * run that has news. A failure is sent when it starts, again every 6 hours while it lasts, and once
 * as cleared when it ends. The store's owners and managers see a banner on every back-office page
 * for each counter whose lease ends within 3 days (Q-191 item 2, Q-206).
 */
class MonitorCommandTest extends TestCase
{
    use CostingFixtures;
    use MonitoringFixtures;
    use StoreSetupFixtures;

    /** @var array<string, string> */
    private array $now = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('monitoring.alert_email', 'ops@netrex.example');
        Mail::fake();

        $this->mock(Monitor::class, fn ($mock) => $mock->shouldReceive('failures')->andReturnUsing(fn () => $this->now));
    }

    private function check(): void
    {
        $this->artisan('monitor:check')->assertSuccessful();
    }

    /** @return list<MonitorAlert> */
    private function sent(): array
    {
        return Mail::sent(MonitorAlert::class)->all();
    }

    public function test_REC_5_schedule_runs_every_5_minutes(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('php artisan monitor:check');
        $this->assertMatchesRegularExpression('#^\*/5 \s*\* \s*\* \s*\* \s*\*$#', collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'monitor:check'))?->expression ?? '');
    }

    public function test_REC_5_alert_sent_once_when_check_starts_failing(): void
    {
        $this->check();
        $this->assertCount(0, $this->sent(), 'nothing failing, nothing sent');

        $this->now = ['inbox_backlog:1' => 'Acme Pharmacy: 3 documents pending for more than 10 minutes'];
        $this->check();
        $this->check();
        $this->travel(5)->hours();
        $this->check();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertTrue($sent[0]->hasTo('ops@netrex.example'));
        $this->assertSame(['inbox_backlog:1' => 'Acme Pharmacy: 3 documents pending for more than 10 minutes'], $sent[0]->started);
        $this->assertSame([], $sent[0]->cleared);
    }

    public function test_REC_5_alert_repeats_after_6_hours(): void
    {
        $this->now = ['disk:db1' => 'db1: disk 85 % used'];
        $this->check();
        $this->travel(6)->hours();
        $this->travel(1)->minutes();

        $this->now['wal_archive'] = 'WAL archive: last segment 9 minutes ago';
        $this->check();

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertSame(['wal_archive'], array_keys($sent[1]->started));
        $this->assertSame(['disk:db1'], array_keys($sent[1]->ongoing), 'repeated after 6 hours');
    }

    public function test_REC_5_cleared_email_sent_once(): void
    {
        $this->now = ['disk:db1' => 'db1: disk 85 % used', 'queue_backlog' => '600 jobs waiting'];
        $this->check();

        unset($this->now['disk:db1']);
        $this->check();
        $this->check();

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertSame(['disk:db1'], array_keys($sent[1]->cleared));
        $this->assertSame([], $sent[1]->started);
        $this->assertSame([], $sent[1]->ongoing, 'queue_backlog is not 6 hours old yet');

        $this->now = ['disk:db1' => 'db1: disk 90 % used'];
        $this->check();
        $this->assertSame(['disk:db1'], array_keys($this->sent()[2]->started), 'failing again starts anew');
        $this->assertSame(['queue_backlog'], array_keys($this->sent()[2]->cleared));
    }

    public function test_REC_5_failures_not_marked_sent_without_alert_email(): void
    {
        config()->set('monitoring.alert_email', null);
        $this->now = ['unsynced:1:1' => 'Acme Pharmacy: counter W1 has not synced since 2026-12-15'];
        $this->check();
        $this->assertCount(0, $this->sent());

        config()->set('monitoring.alert_email', 'ops@netrex.example');
        $this->check();
        $this->assertCount(1, $this->sent(), 'sent as soon as there is somewhere to send it');
        $this->assertSame(['unsynced:1:1'], array_keys($this->sent()[0]->started));
    }

    public function test_REC_5_alerts_still_sent_when_redis_is_down(): void
    {
        // The app's cache is Redis, and Redis is down: the monitor keeps its state in the file cache.
        config()->set('database.redis.cache.port', 1);
        config()->set('database.redis.default.port', 1);
        config()->set('cache.default', 'redis');
        config()->set('cache.stores.file.path', $dir = sys_get_temp_dir().'/monitor-cache-'.bin2hex(random_bytes(4)));
        config()->set('monitoring.cache_store', 'file');
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');
        $this->app->forgetInstance('redis');

        $this->now = ['check:Queues' => 'The Queues check could not run: Connection refused'];
        $this->check();
        $this->check();

        $this->assertCount(1, $this->sent(), 'sent once; the state survived between runs without Redis');
        $this->assertSame(['check:Queues'], array_keys($this->sent()[0]->started));

        (new Filesystem)->deleteDirectory($dir);
    }

    public function test_REC_5_store_sees_leases_ending_soon(): void
    {
        $acme = $this->makeTenant('acme');
        $owner = $this->makeUser($acme, 'owner');
        $manager = $this->makeUser($acme, 'manager');
        $w1 = $this->makeDevice($acme, 'W1');
        $w2 = $this->makeDevice($acme, 'W2');
        $this->syncedAt($acme, $w1, CarbonImmutable::now()->subDays(12));
        $this->syncedAt($acme, $w2, CarbonImmutable::now()->subHour());

        foreach ([$owner, $manager] as $user) {
            $text = $this->pageText($acme, $user, '/admin');
            $this->assertStringContainsString('Counter W1: its licence lease ends on', $text);
            $this->assertStringContainsString('Sync it soon', $text);
            $this->assertStringNotContainsString('Counter W2', $text);
        }

        $other = $this->makeTenant('other');
        $otherOwner = $this->makeUser($other, 'owner');
        $this->assertStringNotContainsString('licence lease ends', $this->pageText($other, $otherOwner, '/admin'), 'another store sees nothing');
    }

    public function test_REC_5_manager_sees_only_own_branch_leases(): void
    {
        $acme = $this->makeTenant('acme');
        $owner = $this->makeUser($acme, 'owner');
        $manager = $this->makeUser($acme, 'manager');
        $b2 = $this->fixture()->selectOne(
            "insert into branches (tenant_id, legal_entity_id, code) values (?, ?, 'B2') returning id",
            [$acme['tenant_id'], $acme['legal_entity_id']],
        )->id;
        $w7 = $this->makeDevice(['branch_id' => $b2] + $acme, 'W7');
        $this->syncedAt($acme, $w7, CarbonImmutable::now()->subDays(12));

        $this->assertStringContainsString('Counter W7', $this->pageText($acme, $owner, '/admin'), 'the owner sees every branch');
        $this->assertStringNotContainsString('Counter W7', $this->pageText($acme, $manager, '/admin'), "a manager sees only their own branch's counters, as on the device screen");
    }

    public function test_REC_5_lease_notice_hidden_from_cashier(): void
    {
        $acme = $this->makeTenant('acme');
        $cashier = $this->makeUser($acme, 'cashier');
        $w1 = $this->makeDevice($acme, 'W1');
        $this->syncedAt($acme, $w1, CarbonImmutable::now()->subDays(12));

        $this->assertStringNotContainsString('licence lease ends', $this->pageText($acme, $cashier, '/admin'));
    }
}

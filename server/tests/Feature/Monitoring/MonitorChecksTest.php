<?php

namespace Tests\Feature\Monitoring;

use App\Modules\Monitoring\Probes\ArchiverStatus;
use App\Modules\Monitoring\Probes\QueueSize;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\MonitoringFixtures;
use Tests\TestCase;

/**
 * The monitoring checks (REC-5; Q-191, Q-206, Q-207, Q-210). Each check reports failures as
 * key => message; the keys name the check and, for store-level checks, the store and counter.
 * Limits are the Q-207 defaults: WAL archive 5 minutes, backups and dumps 26 hours, queue 500
 * jobs, inbox pending 10 minutes, 10 documents to review in 24 hours, disk 80 %, any new failed
 * job, counters 24 hours, leases 3 days, host reports 15 minutes.
 */
class MonitorChecksTest extends TestCase
{
    use MonitoringFixtures;

    private array $acme;

    private array $device;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('queue.failed.driver', 'file');
        config()->set('queue.failed.path', tempnam(sys_get_temp_dir(), 'failed-jobs-'));
        $this->app->forgetInstance('queue.failer');

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
        $this->syncedAt($this->acme, $this->device, CarbonImmutable::now()->subHour());
    }

    private function archiver(?CarbonImmutable $lastArchived, int $failedCount = 0): void
    {
        $this->app->instance(ArchiverStatus::class, new class($lastArchived, $failedCount) extends ArchiverStatus
        {
            public function __construct(private readonly ?CarbonImmutable $last, private readonly int $failed) {}

            public function read(): array
            {
                return ['last_archived_at' => $this->last, 'failed_count' => $this->failed];
            }
        });
    }

    private function queueSize(int $size): void
    {
        $this->app->instance(QueueSize::class, new class($size) extends QueueSize
        {
            public function __construct(private readonly int $size) {}

            public function size(): int
            {
                return $this->size;
            }
        });
    }

    public function test_REC_5_nothing_fails_on_a_healthy_system(): void
    {
        $this->assertSame([], $this->failures());
    }

    public function test_REC_5_database_health_fails_when_a_role_cannot_connect(): void
    {
        $this->assertSame([], $this->failing('database'));

        config()->set('database.connections.pgsql_owner.port', 1);
        DB::purge('pgsql_owner');

        $this->assertArrayHasKey('database:pgsql_owner', $this->failures());
        $this->assertArrayNotHasKey('database:pgsql', $this->failures());
    }

    public function test_REC_5_wal_archive_age_over_limit_alerts(): void
    {
        config()->set('monitoring.wal_required', true);

        $this->archiver(CarbonImmutable::now()->subMinutes(4));
        $this->assertSame([], $this->failing('wal_archive'), 'archived 4 minutes ago');

        $this->archiver(CarbonImmutable::now()->subMinutes(6));
        $this->assertArrayHasKey('wal_archive', $this->failures(), 'archived 6 minutes ago');

        $this->archiver(null);
        $this->assertArrayHasKey('wal_archive', $this->failures(), 'nothing archived yet');

        config()->set('monitoring.wal_required', false);
        $this->assertSame([], $this->failing('wal_archive'), 'off on the Mac unless required');
    }

    public function test_REC_5_wal_archive_failure_count_rising_alerts(): void
    {
        config()->set('monitoring.wal_required', true);

        $this->archiver(CarbonImmutable::now()->subMinute(), 3);
        $this->assertSame([], $this->failing('wal_archive'), 'first reading only sets the baseline');

        $this->archiver(CarbonImmutable::now()->subMinute(), 4);
        $this->assertArrayHasKey('wal_archive', $this->failures(), 'the archiver failed since the last check');
    }

    public function test_REC_5_backup_older_than_26_hours_alerts(): void
    {
        config()->set('monitoring.backups_required', true);

        $this->hostReport('db1', ['disk_used_percent' => 40, 'last_backup_ok_at' => CarbonImmutable::now()->subHours(25), 'last_dump_ok_at' => CarbonImmutable::now()->subHours(25)]);
        $this->assertSame([], $this->failing('backup'));
        $this->assertSame([], $this->failing('dump'));

        $this->hostReport('db1', ['last_backup_ok_at' => CarbonImmutable::now()->subHours(27)]);
        $this->assertArrayHasKey('backup', $this->failures());
        $this->assertSame([], $this->failing('dump'));

        $this->hostReport('db1', ['last_dump_ok_at' => CarbonImmutable::now()->subHours(27)]);
        $this->assertArrayHasKey('dump', $this->failures());
    }

    public function test_REC_5_no_backup_reported_alerts_when_required(): void
    {
        config()->set('monitoring.backups_required', true);
        $this->assertArrayHasKey('backup', $this->failures());
        $this->assertArrayHasKey('dump', $this->failures());

        config()->set('monitoring.backups_required', false);
        $this->assertSame([], $this->failing('backup'), 'off on the Mac unless required');
    }

    public function test_REC_5_failed_backup_run_alerts(): void
    {
        config()->set('monitoring.backups_required', true);
        $ok = CarbonImmutable::now()->subHours(2);

        $this->hostReport('db1', ['last_backup_ok_at' => $ok, 'last_backup_failed_at' => $ok->subHour(), 'last_dump_ok_at' => $ok]);
        $this->assertSame([], $this->failing('backup'), 'an older failure was followed by a success');

        $this->hostReport('db1', ['last_backup_failed_at' => $ok->addHour()]);
        $this->assertArrayHasKey('backup', $this->failures());

        $this->hostReport('db1', ['last_dump_failed_at' => $ok->addHour()]);
        $this->assertArrayHasKey('dump', $this->failures());
    }

    public function test_REC_5_queue_backlog_over_limit_alerts(): void
    {
        $this->queueSize(500);
        $this->assertSame([], $this->failing('queue_backlog'));

        $this->queueSize(501);
        $this->assertArrayHasKey('queue_backlog', $this->failures());
    }

    public function test_REC_5_unreachable_queue_alerts_and_failed_jobs_still_checked(): void
    {
        $this->app->instance(QueueSize::class, new class extends QueueSize
        {
            public function size(): int
            {
                throw new \RedisException('Connection refused');
            }
        });
        app('queue.failer')->log('redis', 'default', json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'Probe']), new \RuntimeException('boom'));

        $failures = $this->failures();
        $this->assertArrayHasKey('queue_backlog', $failures);
        $this->assertStringContainsString('Connection refused', $failures['queue_backlog']);
        $this->assertArrayHasKey('failed_jobs', $failures);
    }

    public function test_REC_5_inbox_pending_over_10_minutes_alerts(): void
    {
        $this->inboxRow($this->acme, $this->device, 1, 'pending', CarbonImmutable::now()->subMinutes(9));
        $this->inboxRow($this->acme, $this->device, 2, 'posted', CarbonImmutable::now()->subHours(3));
        $this->assertSame([], $this->failing('inbox_backlog'));

        $this->inboxRow($this->acme, $this->device, 3, 'pending', CarbonImmutable::now()->subMinutes(11));
        $failures = $this->failing('inbox_backlog');
        $this->assertArrayHasKey("inbox_backlog:{$this->acme['tenant_id']}", $failures);
        $this->assertStringContainsString('Acme Pharmacy', $failures["inbox_backlog:{$this->acme['tenant_id']}"]);
    }

    public function test_REC_5_review_queue_growth_alerts(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->inboxRow($this->acme, $this->device, $i, 'review', CarbonImmutable::now()->subHours(2), 'POSTING_FAILED');
        }
        $this->inboxRow($this->acme, $this->device, 10, 'review', CarbonImmutable::now()->subHours(30), 'POSTING_FAILED');
        $this->assertSame([], $this->failing('review_growth'), '9 in the last 24 hours');

        $this->inboxRow($this->acme, $this->device, 11, 'review', CarbonImmutable::now()->subHour(), 'POSTING_FAILED');
        $this->assertArrayHasKey("review_growth:{$this->acme['tenant_id']}", $this->failures(), '10 in the last 24 hours');
    }

    public function test_REC_5_disk_over_80_percent_alerts(): void
    {
        $this->hostReport('app1', ['disk_used_percent' => 80]);
        $this->assertSame([], $this->failing('disk'));

        $this->hostReport('db1', ['disk_used_percent' => 81]);
        $failures = $this->failing('disk');
        $this->assertSame(['disk:db1'], array_keys($failures));
    }

    public function test_REC_5_host_not_reporting_for_15_minutes_alerts(): void
    {
        $this->hostReport('app1', ['reported_at' => CarbonImmutable::now()->subMinutes(14)]);
        $this->assertSame([], $this->failing('host'));

        $this->hostReport('db1', ['reported_at' => CarbonImmutable::now()->subMinutes(16)]);
        $this->assertSame(['host:db1'], array_keys($this->failing('host')));
    }

    public function test_REC_5_app_role_cannot_write_host_status(): void
    {
        $this->hostReport('db1', ['disk_used_percent' => 10]);
        $this->assertSame(1, DB::selectOne('select count(*) as n from host_status')->n, 'the app role reads it');

        foreach ([
            "insert into host_status (host, reported_at) values ('x', now())",
            'update host_status set disk_used_percent = 0',
            'delete from host_status',
        ] as $sql) {
            try {
                DB::statement($sql);
                $this->fail("The app role ran: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }
    }

    public function test_REC_5_failed_job_alerts(): void
    {
        $this->assertSame([], $this->failing('failed_jobs'));

        app('queue.failer')->log('redis', 'default', json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'Probe']), new \RuntimeException('boom'));
        $this->assertArrayHasKey('failed_jobs', $this->failures(), 'a job failed since the last check');
        $this->assertSame([], $this->failing('failed_jobs'), 'already reported, nothing new');

        app('queue.failer')->log('redis', 'default', json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'Probe']), new \RuntimeException('again'));
        $this->assertArrayHasKey('failed_jobs', $this->failures());
    }

    public function test_REC_5_counter_unsynced_over_24_hours_alerts(): void
    {
        $this->syncedAt($this->acme, $this->device, CarbonImmutable::now()->subHours(23));
        $this->assertSame([], $this->failing('unsynced'));

        $this->syncedAt($this->acme, $this->device, CarbonImmutable::now()->subHours(25));
        $key = "unsynced:{$this->acme['tenant_id']}:{$this->device['device_id']}";
        $this->assertArrayHasKey($key, $this->failures());
        $this->assertStringContainsString('W1', $this->failures()[$key]);

        $never = $this->makeDevice($this->acme, 'W2');
        $this->syncedAt($this->acme, $never, null);
        $this->registeredAt($this->acme, $never, CarbonImmutable::now()->subHours(25));
        $this->assertArrayHasKey("unsynced:{$this->acme['tenant_id']}:{$never['device_id']}", $this->failures(), 'enrolled a day ago, never synced');
    }

    public function test_REC_5_revoked_counter_or_lapsed_store_not_alerted(): void
    {
        $revoked = $this->makeDevice($this->acme, 'W2', revoked: true);
        $this->syncedAt($this->acme, $revoked, CarbonImmutable::now()->subDays(3));
        $this->assertSame([], $this->failing('unsynced'), 'a counter whose current token is revoked');

        $lapsed = $this->makeTenant('lapsed');
        $device = $this->makeDevice($lapsed, 'W1');
        $this->syncedAt($lapsed, $device, CarbonImmutable::now()->subDays(3));
        $this->setPaidThrough($lapsed, CarbonImmutable::now('Asia/Karachi')->subDays(30)->toDateString());
        $this->assertSame([], $this->failing('unsynced'), 'a store past its paid-through date and grace');
        $this->assertSame([], $this->failing('lease'));
    }

    public function test_REC_5_reconciliation_quantity_or_khata_difference_alerts(): void
    {
        $this->reconciliationRun($this->acme, [], CarbonImmutable::now()->subDay());
        $this->assertSame([], $this->failing('reconciliation'));

        $this->reconciliationRun($this->acme, ['stock_quantity'], CarbonImmutable::now()->subHours(2));
        $this->assertArrayHasKey("reconciliation:{$this->acme['tenant_id']}", $this->failures());

        $this->reconciliationRun($this->acme, ['khata'], CarbonImmutable::now()->subHour());
        $this->assertArrayHasKey("reconciliation:{$this->acme['tenant_id']}", $this->failures());

        $this->reconciliationRun($this->acme, [], CarbonImmutable::now()->subMinutes(10));
        $this->assertSame([], $this->failing('reconciliation'), 'the latest nightly run is clean');
    }

    public function test_REC_5_reconciliation_value_or_lots_difference_not_alerted(): void
    {
        $this->reconciliationRun($this->acme, ['stock_value', 'lots', 'distributor', 'shift_closing'], CarbonImmutable::now()->subHours(2));
        $this->assertSame([], $this->failing('reconciliation'));

        $this->reconciliationRun($this->acme, ['stock_quantity'], CarbonImmutable::now()->subHour(), 'manual');
        $this->assertSame([], $this->failing('reconciliation'), 'only the nightly run is watched');
    }

    public function test_REC_5_lease_ending_within_3_days_alerts(): void
    {
        // Lease = last sync + 14 days: synced 10 days and 1 hour ago leaves just under 4 days.
        $this->syncedAt($this->acme, $this->device, CarbonImmutable::now()->subDays(10)->subHour());
        $this->assertSame([], $this->failing('lease'));

        $this->syncedAt($this->acme, $this->device, CarbonImmutable::now()->subDays(11)->subHour());
        $key = "lease:{$this->acme['tenant_id']}:{$this->device['device_id']}";
        $this->assertArrayHasKey($key, $this->failures());
        $this->assertStringContainsString('W1', $this->failures()[$key]);
    }

    public function test_REC_5_lease_capped_by_paid_through_date(): void
    {
        // Synced an hour ago (14-day lease), but paid through yesterday: grace 7 days ends in 6.
        $this->setPaidThrough($this->acme, CarbonImmutable::now('Asia/Karachi')->subDay()->toDateString());
        $this->assertSame([], $this->failing('lease'));

        // Paid through 5 days ago: grace ends in 2 days.
        $this->setPaidThrough($this->acme, CarbonImmutable::now('Asia/Karachi')->subDays(5)->toDateString());
        $this->assertArrayHasKey("lease:{$this->acme['tenant_id']}:{$this->device['device_id']}", $this->failures());
    }

    /** Slice 18: a linking-queue row past its same-day target (CAT-3, Q-213). */
    public function test_REC_5_link_queue_overdue_alerts(): void
    {
        $queue = "insert into catalog_link_queue (kind, source, scan_code, requested_at, due_at, linked_at) values ('provisional', 'sale', ?, now() - interval '1 day', ?, ?)";
        $this->fixture()->insert($queue, ['8960000000001', CarbonImmutable::now()->addHour()->toIso8601String(), null]);
        $this->fixture()->insert($queue, ['8960000000002', CarbonImmutable::now()->subDay()->toIso8601String(), CarbonImmutable::now()->subDays(2)->toIso8601String()]);
        $this->assertSame([], $this->failing('link_queue'), 'not yet due, or linked');

        $this->fixture()->insert($queue, ['8960000000003', CarbonImmutable::now()->subMinutes(5)->toIso8601String(), null]);
        $this->fixture()->insert($queue, ['8960000000004', CarbonImmutable::now()->subHours(3)->toIso8601String(), null]);
        $failures = $this->failing('link_queue');
        $this->assertArrayHasKey('link_queue', $failures);
        $this->assertStringContainsString('2 ', $failures['link_queue'], 'counts the overdue rows');
    }
}

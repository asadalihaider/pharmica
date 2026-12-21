<?php

namespace Tests\Ops;

use Carbon\CarbonImmutable;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The backup scripts in server/ops (REC-2, REC-5; Q-208, Q-209, Q-210), run against a throwaway
 * PostgreSQL 18 cluster on port 54329 set up as production will be: archive_mode on,
 * archive_timeout 60, pgBackRest archive-push into an encrypted local repository standing in for
 * object storage (slice 16b). The scripts record results in host_status of the test database as
 * the owner role. Run with `composer test:ops` on the Mac; skipped without pgBackRest or GnuPG.
 */
class BackupScriptsTest extends TestCase
{
    private const PORT = 54329;

    private const RESTORE_PORT = 54330;

    private static ?string $root = null;

    private static string $pgBin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['pgbackrest', 'gpg'] as $tool) {
            if (trim((string) shell_exec('command -v '.$tool)) === '') {
                $this->markTestSkipped("{$tool} is not installed (brew install pgbackrest gnupg)");
            }
        }

        if (self::$root === null) {
            self::bootCluster();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$root !== null) {
            foreach (['data', 'restore'] as $dir) {
                if (is_dir(self::$root.'/'.$dir.'/base')) {
                    self::exec([self::$pgBin.'/pg_ctl', '-D', self::$root.'/'.$dir, '-m', 'immediate', 'stop'], allowFailure: true);
                }
            }
            if (getenv('OPS_KEEP') === false) {
                self::exec(['rm', '-rf', self::$root]);
            }
            self::$root = null;
        }

        parent::tearDownAfterClass();
    }

    private static function bootCluster(): void
    {
        self::$pgBin = is_dir('/opt/homebrew/opt/postgresql@18/bin') ? '/opt/homebrew/opt/postgresql@18/bin' : dirname(trim((string) shell_exec('command -v pg_dump')));
        $root = self::$root = sys_get_temp_dir().'/pharmica-ops-'.bin2hex(random_bytes(4));

        foreach (['repo', 'spool', 'lock', 'log', 'dumps', 'gnupg'] as $dir) {
            mkdir("{$root}/{$dir}", 0700, true);
        }

        $replace = [
            '@REPO_PATH@' => "{$root}/repo", '@REPO_CIPHER_PASS@' => bin2hex(random_bytes(16)), '@SPOOL_PATH@' => "{$root}/spool",
            '@LOCK_PATH@' => "{$root}/lock", '@LOG_PATH@' => "{$root}/log", '@PG_DATA@' => "{$root}/data",
            '@PG_PORT@' => (string) self::PORT, '@PG_SOCKET@' => $root, '@PGBACKREST_CONFIG@' => "{$root}/pgbackrest.conf",
        ];
        $ops = dirname(__DIR__, 2).'/ops';
        file_put_contents("{$root}/pgbackrest.conf", strtr(file_get_contents("{$ops}/pgbackrest.conf.template"), $replace));
        file_put_contents("{$root}/backup.conf", strtr(file_get_contents("{$ops}/postgresql.backup.conf.template"), $replace));

        self::exec([self::$pgBin.'/initdb', '-D', "{$root}/data", '-U', 'postgres', '--auth=trust', '--no-instructions']);
        file_put_contents("{$root}/data/postgresql.conf", "\nport = ".self::PORT."\nunix_socket_directories = '{$root}'\nlisten_addresses = ''\ncheckpoint_timeout = 30s\ninclude '{$root}/backup.conf'\n", FILE_APPEND);
        self::exec([self::$pgBin.'/pg_ctl', '-D', "{$root}/data", '-l', "{$root}/log/postgres.log", '-w', 'start']);
        self::exec(['pgbackrest', '--config='.$root.'/pgbackrest.conf', '--stanza=pharmica', 'stanza-create']);
        self::sql('create table drill (id int primary key, note text)');

        // The Netrex backup key pair; restores use a copy of the private key, which the server never holds.
        self::exec(['gpg', '--homedir', "{$root}/gnupg", '--batch', '--passphrase', '', '--quick-generate-key', 'Netrex backups <backups@netrex.example>', 'default', 'default', 'never']);
        mkdir("{$root}/gnupg-public", 0700);
        $public = self::exec(['gpg', '--homedir', "{$root}/gnupg", '--armor', '--export', 'backups@netrex.example']);
        $import = new Process(['gpg', '--homedir', "{$root}/gnupg-public", '--batch', '--import']);
        $import->setInput($public);
        $import->run(); // gpg may exit 2 only because no agent is running; the listing below is what counts.
        self::exec(['gpg', '--homedir', "{$root}/gnupg-public", '--batch', '--list-keys', 'backups@netrex.example']);
    }

    /** @param list<string> $command */
    private static function exec(array $command, array $env = [], bool $allowFailure = false): string
    {
        $process = new Process($command, null, ['LC_ALL' => 'en_US.UTF-8'] + $env, null, 180);
        $allowFailure ? $process->run() : $process->mustRun();

        return $process->getOutput();
    }

    private static function sql(string $sql, int $port = self::PORT, string $database = 'postgres'): string
    {
        return trim(self::exec([self::$pgBin.'/psql', '-X', '-q', '-t', '-A', '-v', 'ON_ERROR_STOP=1', '-h', self::$root, '-p', (string) $port, '-U', 'postgres', '-d', $database, '-c', $sql]));
    }

    /** The scripts' environment: this cluster, the test database's host_status as the owner role. */
    private function opsEnv(array $overrides = []): array
    {
        $root = self::$root;

        return $overrides + [
            'PHARMICA_OPS_ENV' => '/dev/null',
            'PG_BIN' => self::$pgBin,
            'HOST_NAME' => 'db-test',
            'STATUS_URL' => sprintf('postgresql://%s:%s@127.0.0.1:5432/%s', config('database.connections.pgsql_owner.username'), config('database.connections.pgsql_owner.password'), config('database.connections.pgsql_owner.database')),
            'PGBACKREST_CONFIG' => "{$root}/pgbackrest.conf",
            'PGBACKREST_STANZA' => 'pharmica',
            'DISK_PATHS' => $root,
            'DUMP_URL' => 'postgresql://postgres@/postgres?host='.rawurlencode($root).'&port='.self::PORT,
            'DUMP_DIR' => "{$root}/dumps",
            'DUMP_RECIPIENT' => 'backups@netrex.example',
            'GNUPGHOME' => "{$root}/gnupg-public",
        ];
    }

    private function script(string $name, array $arguments = [], array $env = []): Process
    {
        $process = new Process([dirname(__DIR__, 2).'/ops/'.$name, ...$arguments], null, ['LC_ALL' => 'en_US.UTF-8'] + $this->opsEnv($env), null, 300);
        $process->run();

        return $process;
    }

    private function hostRow(): ?object
    {
        return $this->fixture()->selectOne("select * from host_status where host = 'db-test'");
    }

    private function archivedCount(): int
    {
        return (int) self::sql('select archived_count from pg_stat_archiver');
    }

    private function waitFor(callable $condition, int $seconds): bool
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            if ($condition()) {
                return true;
            }
            usleep(500_000);
        }

        return $condition();
    }

    public function test_REC_2_archive_timeout_ships_a_segment_on_a_quiet_database(): void
    {
        $this->assertSame('1min', self::sql('show archive_timeout'));
        $this->assertSame('on', self::sql('show archive_mode'));

        $before = $this->archivedCount();
        self::sql("insert into drill values (1000, 'quiet write')");

        // No pg_switch_wal(): the timeout alone must ship the segment. The checkpointer starts during
        // startup recovery and first sleeps a whole checkpoint_timeout (30 s on this test cluster,
        // 5 minutes by default) before it honours archive_timeout, so allow both.
        $this->assertTrue($this->waitFor(fn () => $this->archivedCount() > $before, 120), 'a segment was archived within 120 seconds');
        $this->assertSame('0', self::sql('select failed_count from pg_stat_archiver'));
    }

    public function test_REC_2_full_backup_then_point_in_time_restore(): void
    {
        $backup = $this->script('backup-full.sh', ['full']);
        $this->assertSame(0, $backup->getExitCode(), $backup->getErrorOutput());
        $this->assertNotNull($this->hostRow()?->last_backup_ok_at, 'the backup recorded its success');

        self::sql("insert into drill values (1, 'before the target')");
        sleep(1);
        $target = self::sql('select now()');
        sleep(1);
        self::sql("insert into drill values (2, 'after the target')");
        $before = $this->archivedCount();
        self::sql('select pg_switch_wal()');
        $this->assertTrue($this->waitFor(fn () => $this->archivedCount() > $before, 30), 'the last segment was archived');

        $restoreDir = self::$root.'/restore';
        $restore = $this->script('restore-pitr.sh', [$restoreDir, '--time', $target]);
        $this->assertSame(0, $restore->getExitCode(), $restore->getErrorOutput());

        self::exec([self::$pgBin.'/pg_ctl', '-D', $restoreDir, '-l', self::$root.'/log/restore.log', '-w', '-t', '120',
            '-o', '-p '.self::RESTORE_PORT.' -c archive_mode=off', 'start']);
        $this->assertTrue($this->waitFor(fn () => self::sql('select pg_is_in_recovery()', self::RESTORE_PORT) === 'f', 60), 'recovery finished and promoted');

        $this->assertSame('1', self::sql('select string_agg(id::text, \',\' order by id) from drill where id < 1000', self::RESTORE_PORT));

        self::exec([self::$pgBin.'/pg_ctl', '-D', $restoreDir, '-m', 'fast', 'stop']);
    }

    public function test_REC_2_encrypted_dump_round_trip(): void
    {
        self::sql("insert into drill values (10, 'in the dump') on conflict do nothing");

        $dump = $this->script('backup-dump.sh');
        $this->assertSame(0, $dump->getExitCode(), $dump->getErrorOutput());
        $file = trim($dump->getOutput());
        $this->assertMatchesRegularExpression('#/pharmica-\d{8}T\d{6}Z\.dump\.gpg$#', $file);
        $this->assertNotNull($this->hostRow()?->last_dump_ok_at, 'the dump recorded its success');

        self::sql('drop database if exists restored');
        self::sql('create database restored');
        $restore = $this->script('restore-dump.sh', [$file, 'postgresql://postgres@/restored?host='.rawurlencode(self::$root).'&port='.self::PORT], ['GNUPGHOME' => self::$root.'/gnupg']);
        $this->assertSame(0, $restore->getExitCode(), $restore->getErrorOutput());
        $this->assertSame('in the dump', self::sql('select note from drill where id = 10', database: 'restored'));
    }

    public function test_REC_2_dump_unreadable_without_private_key(): void
    {
        $dump = $this->script('backup-dump.sh');
        $this->assertSame(0, $dump->getExitCode(), $dump->getErrorOutput());
        $file = trim($dump->getOutput());

        $this->assertStringNotContainsString('PGDMP', (string) file_get_contents($file), 'not a plain custom-format dump');
        $this->assertStringNotContainsString('in the dump', (string) file_get_contents($file));

        // The server's keyring holds only the public key.
        $decrypt = new Process(['gpg', '--homedir', self::$root.'/gnupg-public', '--batch', '--decrypt', $file]);
        $decrypt->run();
        $this->assertNotSame(0, $decrypt->getExitCode());
    }

    public function test_REC_5_report_host_records_disk_and_backup_times(): void
    {
        $backup = $this->script('backup-full.sh', ['diff']);
        $this->assertSame(0, $backup->getExitCode(), $backup->getErrorOutput());
        $this->fixture()->update("update host_status set last_backup_ok_at = null where host = 'db-test'");

        $report = $this->script('report-host.sh');
        $this->assertSame(0, $report->getExitCode(), $report->getErrorOutput());

        $row = $this->hostRow();
        $this->assertNotNull($row);
        $this->assertGreaterThanOrEqual(1, (int) $row->disk_used_percent);
        $this->assertLessThanOrEqual(100, (int) $row->disk_used_percent);
        $this->assertNotNull($row->last_backup_ok_at, 'taken from pgbackrest info');
        $this->assertTrue(CarbonImmutable::parse($row->last_backup_ok_at)->greaterThan(CarbonImmutable::now()->subMinutes(10)));
        $this->assertTrue(CarbonImmutable::parse($row->reported_at)->greaterThan(CarbonImmutable::now()->subMinute()));
    }

    public function test_REC_5_failed_backup_recorded_in_host_status(): void
    {
        $failed = $this->script('backup-full.sh', ['full'], ['PGBACKREST_STANZA' => 'no-such-stanza']);
        $this->assertNotSame(0, $failed->getExitCode());

        $row = $this->hostRow();
        $this->assertNotNull($row?->last_backup_failed_at);
        $this->assertTrue($row->last_backup_ok_at === null || CarbonImmutable::parse($row->last_backup_failed_at)->greaterThan(CarbonImmutable::parse($row->last_backup_ok_at)));

        $dumpFailed = $this->script('backup-dump.sh', [], ['DUMP_URL' => 'postgresql://postgres@/no_such_database?host='.rawurlencode(self::$root).'&port='.self::PORT]);
        $this->assertNotSame(0, $dumpFailed->getExitCode());
        $this->assertNotNull($this->hostRow()?->last_dump_failed_at);
        $this->assertSame([], glob(self::$root.'/dumps/*.partial'), 'no partial file left');
    }
}

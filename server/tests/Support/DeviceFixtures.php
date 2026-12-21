<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Enrolment, registration and state pulls the way the back office and a device do them
 * (sync-api.yaml /devices/register and /sync/state; core-tables.md enrolment_codes; Q-050 to Q-054).
 *
 * Codes are created with `devices:enrolment-code {tenant} {branch} {--device=} {--user=}`, where
 * tenant, branch, device and user are IDs. The command prints the 8-character code; it must be the
 * only 8-character run of letters and digits in the output.
 */
trait DeviceFixtures
{
    use SalesFixtures;

    /** A further branch of the tenant; returns the tenant array with branch_id replaced. */
    protected function makeBranch(array $tenant, string $code): array
    {
        $branchId = $this->fixture()->selectOne(
            'insert into branches (tenant_id, legal_entity_id, code) values (?, ?, ?) returning id',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $code],
        )->id;

        return array_replace($tenant, ['branch_id' => $branchId]);
    }

    /** @return array{0: int, 1: string} exit code and output of the enrolment-code command */
    protected function runEnrolmentCommand(array $tenant, ?int $userId, ?int $deviceId = null, ?int $branchId = null): array
    {
        $arguments = ['tenant' => (string) $tenant['tenant_id'], 'branch' => (string) ($branchId ?? $tenant['branch_id']), '--staff' => $this->operatorStaff()];

        if ($userId !== null) {
            $arguments['--user'] = (string) $userId;
        }

        if ($deviceId !== null) {
            $arguments['--device'] = (string) $deviceId;
        }

        $exit = Artisan::call('devices:enrolment-code', $arguments);

        return [$exit, Artisan::output()];
    }

    /** Creates an enrolment code through the command and returns the printed code. */
    protected function enrolmentCode(array $tenant, int $userId, ?int $deviceId = null, ?int $branchId = null): string
    {
        [$exit, $output] = $this->runEnrolmentCommand($tenant, $userId, $deviceId, $branchId);
        $this->assertSame(0, $exit, "devices:enrolment-code failed: {$output}");

        return $this->codeFromOutput($output);
    }

    protected function codeFromOutput(string $output): string
    {
        preg_match_all('/(?<![A-Za-z0-9])[A-Za-z0-9]{8}(?![A-Za-z0-9])/', $output, $m);
        $this->assertCount(1, $m[0], "The command output must show exactly one 8-character code: {$output}");

        return $m[0][0];
    }

    /** An 8-character code that no enrolment code row matches. */
    protected function unknownCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $code;
    }

    protected function register(string $code, string $keypair, string $ip = '127.0.0.1'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/v1/devices/register', [
            'enrolment_code' => $code,
            'public_key' => self::b64url(sodium_crypto_sign_publickey($keypair)),
        ]);
    }

    /** A registered device in the shape SalesFixtures uses for signing and sending. */
    protected function registered(TestResponse $response, string $keypair): array
    {
        $response->assertOk();

        return [
            'device_id' => $response->json('device_id'),
            'token' => $response->json('device_token'),
            'secret_key' => sodium_crypto_sign_secretkey($keypair),
            'install_epoch' => $response->json('install_epoch'),
        ];
    }

    protected function enrolmentRows(): array
    {
        return $this->fixture()->select('select * from enrolment_codes order by id');
    }

    protected function state(array $device, ?string $cursor = null): TestResponse
    {
        $query = $cursor === null ? '' : '?cursor='.rawurlencode($cursor);

        return $this->withToken($device['token'])->getJson('/api/v1/sync/state'.$query);
    }

    protected function assertServerMeta(TestResponse $response): void
    {
        $this->assertIsInt($response->json('server_epoch'));
        $this->assertGreaterThanOrEqual(1, $response->json('server_epoch'));
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/',
            (string) $response->json('server_time'),
        );
    }

    protected function assertError(TestResponse $response, int $status): void
    {
        $response->assertStatus($status);
        $this->assertServerMeta($response);
        $this->assertIsString($response->json('error'));
    }

    /**
     * Runs $child in a forked process while the parent runs $parent, both against PostgreSQL
     * on their own connections (the pattern in Posting/PostingTest.php). Returns both results.
     *
     * @return array{0: mixed, 1: mixed} [child result, parent result]
     */
    protected function concurrently(callable $child, callable $parent): array
    {
        $file = tempnam(sys_get_temp_dir(), 'pharmica-fork-');

        DB::disconnect('pgsql');
        DB::disconnect('pgsql_fixture');
        $pid = pcntl_fork();

        if ($pid === 0) {
            DB::purge('pgsql');
            DB::purge('pgsql_fixture');
            try {
                file_put_contents($file, serialize($child()));
            } catch (\Throwable $e) {
                file_put_contents($file, serialize('child failed: '.$e->getMessage()));
            }
            posix_kill(posix_getpid(), SIGKILL);
        }

        $parentResult = $parent();
        pcntl_waitpid($pid, $status);
        $childResult = unserialize((string) file_get_contents($file));
        @unlink($file);

        return [$childResult, $parentResult];
    }

    /** Makes every insert into $table hold its transaction open for a second. */
    protected function slowInserts(string $table, float $seconds = 1): void
    {
        $this->fixture()->unprepared(<<<SQL
            CREATE FUNCTION test_slow_insert() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN PERFORM pg_sleep({$seconds}); RETURN NEW; END \$\$;
            CREATE TRIGGER test_slow_insert BEFORE INSERT ON {$table} FOR EACH ROW EXECUTE FUNCTION test_slow_insert();
        SQL);
    }

    protected function dropSlowInserts(string $table): void
    {
        $this->fixture()->unprepared("DROP TRIGGER IF EXISTS test_slow_insert ON {$table}; DROP FUNCTION IF EXISTS test_slow_insert();");
    }
}

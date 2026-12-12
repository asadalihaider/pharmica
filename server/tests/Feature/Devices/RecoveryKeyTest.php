<?php

namespace Tests\Feature\Devices;

use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\TestCase;

/**
 * The tenant recovery key and the device database key backup (SYN-2; sync-api.yaml
 * RegisterResponse, StateResponse and POST /devices/key-backup; core-tables.md tenant_keys and
 * device_key_backups; Q-047, Q-048). One X25519 recovery key pair per tenant, created when the
 * tenant's first device registers, its private key sealed with RECOVERY_KEK (never APP_KEY). The
 * device seals its 32-byte database key to the recovery public key (libsodium sealed box, 80
 * bytes) and uploads it; storage is insert-only, one row per (tenant, device, install epoch),
 * and a repeat upload keeps the first row.
 */
class RecoveryKeyTest extends TestCase
{
    use DeviceFixtures, HardeningFixtures;

    private array $acme;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    /** @return array{0: array, 1: string} a registered acme device and its tenant's recovery public key */
    private function deviceWithRecoveryKey(string $ip = '127.0.0.1'): array
    {
        [$device, $response] = $this->registerDevice($this->acme, $this->manager, ip: $ip);

        return [$device, $this->publicKeyIn($response, 'recovery_public_key')];
    }

    private function grantsOn(string $table): array
    {
        $g = DB::selectOne(
            "select has_table_privilege(?, 'SELECT') as s, has_table_privilege(?, 'INSERT') as i,
                    has_table_privilege(?, 'UPDATE') as u, has_table_privilege(?, 'DELETE') as d,
                    has_table_privilege(?, 'TRUNCATE') as t",
            [$table, $table, $table, $table, $table],
        );

        return [$g->s, $g->i, $g->u, $g->d, $g->t];
    }

    public function test_SYN_2_register_returns_recovery_and_lease_public_keys(): void
    {
        [$first, $response] = $this->registerDevice($this->acme, $this->manager, ip: '10.7.0.1');

        $response->assertOk();
        $this->assertServerMeta($response);
        $recovery = $this->publicKeyIn($response, 'recovery_public_key');
        $lease = $this->publicKeyIn($response, 'lease_public_key');
        $this->assertNotSame($recovery, $lease);

        // The recovery public key is the tenant's stored key.
        $row = $this->tenantKeyRow($this->acme);
        $this->assertNotNull($row, 'registration created the tenant recovery key');
        $this->assertSame(bin2hex($recovery), $row->public_hex);

        // Another device of the tenant, and a re-enrolment, get the same keys.
        [, $second] = $this->registerDevice($this->acme, $this->manager, ip: '10.7.0.2');
        $this->assertSame([$recovery, $lease], [$this->publicKeyIn($second, 'recovery_public_key'), $this->publicKeyIn($second, 'lease_public_key')]);
        [$again, $reenrolled] = $this->registerDevice($this->acme, $this->manager, $first['device_id'], ip: '10.7.0.3');
        $this->assertSame(2, $again['install_epoch']);
        $this->assertSame([$recovery, $lease], [$this->publicKeyIn($reenrolled, 'recovery_public_key'), $this->publicKeyIn($reenrolled, 'lease_public_key')]);

        // Another tenant has its own recovery key; the lease key is the server's, the same for all.
        $globex = $this->makeTenant('globex');
        [, $other] = $this->registerDevice($globex, $this->makeUser($globex, 'manager'), ip: '10.7.0.4');
        $this->assertNotSame($recovery, $this->publicKeyIn($other, 'recovery_public_key'));
        $this->assertSame($lease, $this->publicKeyIn($other, 'lease_public_key'));
    }

    public function test_SYN_2_tenant_recovery_key_created_once_with_secret_sealed(): void
    {
        $this->assertNull($this->tenantKeyRow($this->acme), 'no recovery key before the first registration');

        $this->registerDevice($this->acme, $this->manager, ip: '10.8.0.1');
        $first = $this->tenantKeyRow($this->acme);
        $this->assertNotNull($first);
        $this->assertNotNull($first->created_at);

        // Later registrations reuse it: one row, unchanged.
        $this->registerDevice($this->acme, $this->manager, ip: '10.8.0.2');
        $this->assertSame(1, $this->fixture()->table('tenant_keys')->where('tenant_id', $this->acme['tenant_id'])->count());
        $second = $this->tenantKeyRow($this->acme);
        $this->assertSame(
            [$first->public_hex, $first->sealed_hex, $first->created_at],
            [$second->public_hex, $second->sealed_hex, $second->created_at],
        );

        // The private key is a secretbox under RECOVERY_KEK with the nonce first: 24 + 32 + 16 bytes.
        $this->assertSame(
            SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_BOX_SECRETKEYBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES,
            strlen($first->sealed),
        );
        $secret = $this->recoverySecret($this->acme);
        $this->assertSame(SODIUM_CRYPTO_BOX_SECRETKEYBYTES, strlen($secret));
        $this->assertSame($first->public, sodium_crypto_box_publickey_from_secretkey($secret), 'the sealed secret belongs to the public key');
        $this->assertFalse(str_contains($first->sealed, $secret), 'the secret is not stored in clear');

        // A sealed box to the public key opens with the recovered secret (journal and key backup rely on it).
        $message = random_bytes(32);
        $keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($secret, $first->public);
        $this->assertSame($message, sodium_crypto_box_seal_open(sodium_crypto_box_seal($message, $first->public), $keypair));

        // Not sealed with APP_KEY.
        $appKey = base64_decode(substr((string) config('app.key'), strlen('base64:')), true);
        foreach ([$appKey, hash('sha256', (string) config('app.key'), true)] as $candidate) {
            if (is_string($candidate) && strlen($candidate) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                $this->assertFalse(self::openSecretbox($first->sealed, $candidate), 'the recovery secret is not sealed with APP_KEY');
            }
        }

        // Another tenant gets its own pair on its first registration.
        $globex = $this->makeTenant('globex');
        $this->registerDevice($globex, $this->makeUser($globex, 'manager'), ip: '10.8.0.3');
        $theirs = $this->tenantKeyRow($globex);
        $this->assertNotNull($theirs);
        $this->assertNotSame($first->public_hex, $theirs->public_hex);
        $this->assertSame(2, $this->fixture()->table('tenant_keys')->count());

        // Insert-only for the application role.
        $this->assertSame([true, true, false, false, false], $this->grantsOn('tenant_keys'));
    }

    public function test_SYN_2_key_backup_stored_per_install_epoch(): void
    {
        [$device, $recovery] = $this->deviceWithRecoveryKey('10.9.0.1');
        $databaseKey = random_bytes(32);
        $sealed = sodium_crypto_box_seal($databaseKey, $recovery);
        $this->assertSame(80, strlen($sealed));

        $response = $this->keyBackup($device, $sealed);

        $response->assertOk();
        $this->assertServerMeta($response);
        $rows = $this->keyBackupsOf($device['device_id']);
        $this->assertCount(1, $rows);
        $this->assertSame(
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $device['device_id'], 1, $sealed],
            [$rows[0]->tenant_id, $rows[0]->legal_entity_id, $rows[0]->branch_id, $rows[0]->device_id, $rows[0]->install_epoch, $rows[0]->sealed_key],
        );
        $this->assertNotNull($rows[0]->created_at);

        // The tenant recovery secret opens it: the key can be recovered after a disk loss.
        $secret = $this->recoverySecret($this->acme);
        $this->assertSame(
            $databaseKey,
            sodium_crypto_box_seal_open($rows[0]->sealed_key, sodium_crypto_box_keypair_from_secretkey_and_publickey($secret, $recovery)),
        );

        // A re-enrolment (install epoch 2) stores its own row under its new token.
        [$reinstalled] = $this->registerDevice($this->acme, $this->manager, $device['device_id'], ip: '10.9.0.2');
        $this->assertSame(2, $reinstalled['install_epoch']);
        $sealedAgain = sodium_crypto_box_seal(random_bytes(32), $recovery);
        $this->keyBackup($reinstalled, $sealedAgain)->assertOk();

        $rows = $this->keyBackupsOf($device['device_id']);
        $this->assertSame([[1, $sealed], [2, $sealedAgain]], array_map(fn ($r) => [$r->install_epoch, $r->sealed_key], $rows));

        // The revoked epoch-1 token stores nothing.
        $this->assertError($this->keyBackup($device, sodium_crypto_box_seal(random_bytes(32), $recovery)), 401);
        $this->assertCount(2, $this->keyBackupsOf($device['device_id']));
    }

    public function test_SYN_2_key_backup_repeat_keeps_first_row(): void
    {
        [$device, $recovery] = $this->deviceWithRecoveryKey();
        $first = sodium_crypto_box_seal(random_bytes(32), $recovery);
        $other = sodium_crypto_box_seal(random_bytes(32), $recovery);

        $this->keyBackup($device, $first)->assertOk();
        $repeat = $this->keyBackup($device, $other);
        $repeat->assertOk();
        $this->assertServerMeta($repeat);
        $this->keyBackup($device, $first)->assertOk();

        $rows = $this->keyBackupsOf($device['device_id']);
        $this->assertCount(1, $rows);
        $this->assertSame($first, $rows[0]->sealed_key);
    }

    public function test_SYN_2_key_backup_rejects_malformed_body(): void
    {
        [$device, $recovery] = $this->deviceWithRecoveryKey();
        $sealed = sodium_crypto_box_seal(random_bytes(32), $recovery);
        $url = '/api/v1/devices/key-backup';

        $malformed = [
            'empty object' => [],
            'sealed_key not a string' => ['sealed_key' => 12345],
            'sealed_key empty' => ['sealed_key' => ''],
            'standard base64 with padding' => ['sealed_key' => base64_encode($sealed)],
            'sealed_key 79 bytes' => ['sealed_key' => self::b64url(substr($sealed, 0, 79))],
            'sealed_key 81 bytes' => ['sealed_key' => self::b64url($sealed."\0")],
            'the raw 32-byte key' => ['sealed_key' => self::b64url(random_bytes(32))],
            'unknown field' => ['sealed_key' => self::b64url($sealed), 'install_epoch' => 7],
        ];

        foreach ($malformed as $name => $body) {
            $response = $this->withToken($device['token'])->postJson($url, $body);
            $this->assertSame(400, $response->getStatusCode(), $name);
            $this->assertError($response, 400);
        }

        $notJson = $this->call('POST', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$device['token'],
        ], '{"sealed_key":');
        $this->assertError($notJson, 400);

        $this->assertSame([], $this->keyBackupsOf($device['device_id']));

        // A well-formed upload is then stored.
        $this->keyBackup($device, $sealed)->assertOk();
        $this->assertCount(1, $this->keyBackupsOf($device['device_id']));
    }

    public function test_SYN_2_key_backup_requires_device_token(): void
    {
        [$device, $recovery] = $this->deviceWithRecoveryKey();
        $body = ['sealed_key' => self::b64url(sodium_crypto_box_seal(random_bytes(32), $recovery))];
        $url = '/api/v1/devices/key-backup';

        $this->assertError($this->withoutToken()->postJson($url, $body), 401);
        $this->assertError($this->withToken('not-a-token')->postJson($url, $body), 401);
        $this->assertError($this->withToken($this->acme['tenant_id'].'.'.self::b64url(random_bytes(32)))->postJson($url, $body), 401);
        $revoked = $this->makeDevice($this->acme, 'W9', revoked: true);
        $this->assertError($this->withToken($revoked['token'])->postJson($url, $body), 401);

        $this->assertSame(0, $this->fixture()->table('device_key_backups')->count());

        $this->withToken($device['token'])->postJson($url, $body)->assertOk();
        $this->assertSame(1, $this->fixture()->table('device_key_backups')->count());
    }

    public function test_SYN_2_key_backups_insert_only_for_app_role(): void
    {
        $this->assertSame([true, true, false, false, false], $this->grantsOn('device_key_backups'));
        $this->assertSame([true, true, false, false, false], $this->grantsOn('tenant_keys'));

        [$device, $recovery] = $this->deviceWithRecoveryKey();
        $sealed = sodium_crypto_box_seal(random_bytes(32), $recovery);
        $this->keyBackup($device, $sealed)->assertOk();
        $tenantKey = $this->tenantKeyRow($this->acme);

        foreach ([
            "update device_key_backups set sealed_key = '\\x00'",
            'delete from device_key_backups',
            "update tenant_keys set recovery_secret_sealed = '\\x00'",
            'delete from tenant_keys',
        ] as $sql) {
            try {
                app(TenantTransaction::class)->run(new TenantContext(tenantId: $this->acme['tenant_id'], role: 'manager'), fn () => DB::statement($sql));
                $this->fail("The app role was allowed to run: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('42501', $e->getMessage(), $sql);
            }
        }

        $this->assertSame($sealed, $this->keyBackupsOf($device['device_id'])[0]->sealed_key);
        $this->assertSame($tenantKey->sealed_hex, $this->tenantKeyRow($this->acme)->sealed_hex);
    }

    public function test_SYN_2_state_carries_recovery_public_key(): void
    {
        [$device, $response] = $this->registerDevice($this->acme, $this->manager);
        $recovery = $this->publicKeyIn($response, 'recovery_public_key');

        $full = $this->state($device);
        $full->assertOk()->assertJsonPath('full', true);
        $this->assertSame($recovery, $this->publicKeyIn($full, 'recovery_public_key'));

        $incremental = $this->state($device, $full->json('cursor'));
        $incremental->assertOk()->assertJsonPath('full', false);
        $this->assertSame($recovery, $this->publicKeyIn($incremental, 'recovery_public_key'));

        // Another tenant's device gets its own tenant's key.
        $globex = $this->makeTenant('globex');
        [$theirs, $theirResponse] = $this->registerDevice($globex, $this->makeUser($globex, 'manager'), ip: '10.10.0.2');
        $theirState = $this->state($theirs);
        $theirState->assertOk();
        $this->assertSame($this->publicKeyIn($theirResponse, 'recovery_public_key'), $this->publicKeyIn($theirState, 'recovery_public_key'));
        $this->assertNotSame($recovery, $this->publicKeyIn($theirState, 'recovery_public_key'));
    }

    public function test_SYN_2_state_pull_creates_missing_recovery_key_once(): void
    {
        // A tenant enrolled before slice 7: a device, but no recovery key (Q-087).
        $device = $this->makeDevice($this->acme, 'W1');
        $this->assertNull($this->tenantKeyRow($this->acme));

        $full = $this->state($device);

        $full->assertOk();
        $row = $this->tenantKeyRow($this->acme);
        $this->assertNotNull($row, 'the state pull created the tenant recovery key');
        $recovery = $this->publicKeyIn($full, 'recovery_public_key');
        $this->assertSame(bin2hex($recovery), $row->public_hex);
        $this->assertSame($row->public, sodium_crypto_box_publickey_from_secretkey($this->recoverySecret($this->acme)), 'its secret is sealed with RECOVERY_KEK');

        // Later pulls, full or incremental, and a registration return the same key: one row, unchanged.
        $again = $this->state($device);
        $again->assertOk();
        $this->assertSame($recovery, $this->publicKeyIn($again, 'recovery_public_key'));
        $incremental = $this->state($device, $full->json('cursor'));
        $incremental->assertOk();
        $this->assertSame($recovery, $this->publicKeyIn($incremental, 'recovery_public_key'));
        [, $registered] = $this->registerDevice($this->acme, $this->manager, ip: '10.12.0.1');
        $this->assertSame($recovery, $this->publicKeyIn($registered, 'recovery_public_key'));
        $this->assertSame(1, $this->fixture()->table('tenant_keys')->where('tenant_id', $this->acme['tenant_id'])->count());
        $after = $this->tenantKeyRow($this->acme);
        $this->assertSame(
            [$row->public_hex, $row->sealed_hex, $row->created_at],
            [$after->public_hex, $after->sealed_hex, $after->created_at],
        );
    }
}

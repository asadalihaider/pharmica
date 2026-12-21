<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;

/**
 * Slice 7 (offline hardening) helpers: registered devices with their recovery and lease public
 * keys, licence leases, the tenant recovery key, cashier PINs and shift_close schema_version 2
 * (SYN-2, SYN-4, SYN-7, SYN-8; sync-api.yaml, core-tables.md, flags.md,
 * shift_close.v2.schema.json; Q-047, Q-048, Q-077 to Q-081, Q-083). Use with DeviceFixtures.
 *
 * Environment the tests assume (set in .env.testing by the implementer):
 * - RECOVERY_KEK: the 32-byte libsodium secretbox key that seals each tenant's recovery private
 *   key (core-tables.md tenant_keys), base64 encoded, optionally prefixed "base64:" like APP_KEY.
 *   The tests read it only to open `tenant_keys.recovery_secret_sealed` (nonce prefixed).
 * - LEASE_SIGNING_KEY: never read by the tests; leases are verified with `lease_public_key` from
 *   RegisterResponse, as the device does.
 *
 * `users:set-pin {tenant} {email} {--pin=}`: tenant is the tenant ID (like devices:enrolment-code),
 * email the user's email in that tenant; PINs are 4 to 6 digits (Q-079). A refusal is a non-zero
 * exit code (an exception also counts as a refusal).
 */
trait HardeningFixtures
{
    /**
     * Registers a new device (or re-enrols $deviceId) in the tenant's branch through an enrolment code.
     *
     * @return array{0: array, 1: TestResponse} the device in the SalesFixtures shape, and the register response
     */
    protected function registerDevice(array $tenant, int $userId, ?int $deviceId = null, string $ip = '127.0.0.1'): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $response = $this->register($this->enrolmentCode($tenant, $userId, $deviceId), $keypair, $ip);

        return [$this->registered($response, $keypair), $response];
    }

    /** Strict base64url without padding (sync-api.yaml Base64Url). */
    protected function fromB64url(mixed $text, string $what = 'value'): string
    {
        $this->assertIsString($text, "{$what} is a string");
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $text, "{$what} is base64url without padding");
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        $this->assertNotFalse($bytes, "{$what} decodes");

        return $bytes;
    }

    /** A 32-byte key from a RegisterResponse or StateResponse field. */
    protected function publicKeyIn(TestResponse $response, string $field): string
    {
        $key = $this->fromB64url($response->json($field), $field);
        $this->assertSame(32, strlen($key), "{$field} is 32 bytes");

        return $key;
    }

    /**
     * Checks the response's lease (sync-api.yaml Lease, Q-078): exactly `bytes` and `signature`,
     * an Ed25519 signature by the lease key over the decoded bytes, and the bytes a JSON object with
     * exactly tenant_id, device_id, install_epoch, issued_at and expires_at. Returns those fields.
     */
    protected function verifiedLease(TestResponse $response, string $leasePublicKey): array
    {
        $lease = $response->json('lease');
        $this->assertIsArray($lease, 'the response carries a lease');
        $keys = array_keys($lease);
        sort($keys);
        $this->assertSame(['bytes', 'signature'], $keys);

        $bytes = $this->fromB64url($lease['bytes'], 'lease.bytes');
        $signature = $this->fromB64url($lease['signature'], 'lease.signature');
        $this->assertSame(SODIUM_CRYPTO_SIGN_BYTES, strlen($signature), 'an Ed25519 signature is 64 bytes');
        $this->assertTrue(
            sodium_crypto_sign_verify_detached($signature, $bytes, $leasePublicKey),
            'the lease signature verifies over the exact bytes with lease_public_key',
        );

        $fields = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($fields);
        $names = array_keys($fields);
        sort($names);
        $this->assertSame(['device_id', 'expires_at', 'install_epoch', 'issued_at', 'tenant_id'], $names);
        foreach (['tenant_id', 'device_id', 'install_epoch'] as $id) {
            $this->assertIsInt($fields[$id], "lease {$id}");
        }
        foreach (['issued_at', 'expires_at'] as $time) {
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/',
                (string) $fields[$time],
                "lease {$time} is RFC 3339",
            );
        }

        return $fields;
    }

    protected static function instant(string $rfc3339): CarbonImmutable
    {
        return CarbonImmutable::parse($rfc3339)->utc();
    }

    /** Milliseconds from $from to $to. */
    protected static function millisBetween(string $from, string $to): int
    {
        return self::instant($to)->getTimestampMs() - self::instant($from)->getTimestampMs();
    }

    /** The RECOVERY_KEK the server seals tenant recovery secrets with (see the class comment). */
    protected function recoveryKek(): string
    {
        $raw = (string) env('RECOVERY_KEK', '');
        $this->assertNotSame('', $raw, 'RECOVERY_KEK must be set for tests (.env.testing)');
        if (str_starts_with($raw, 'base64:')) {
            $raw = substr($raw, 7);
        }
        $kek = base64_decode(strtr($raw, '-_', '+/'), true);
        $this->assertNotFalse($kek, 'RECOVERY_KEK is base64');
        $this->assertSame(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, strlen($kek), 'RECOVERY_KEK is a 32-byte secretbox key');

        return $kek;
    }

    /** Opens a nonce-prefixed secretbox (core-tables.md tenant_keys.recovery_secret_sealed); false if it does not open. */
    protected static function openSecretbox(string $sealed, string $key): string|false
    {
        if (strlen($sealed) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return false;
        }

        return sodium_crypto_secretbox_open(
            substr($sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key,
        );
    }

    /** The tenant's recovery key row with binary columns as raw bytes, or null. */
    protected function tenantKeyRow(array $tenant): ?object
    {
        $row = $this->fixture()->selectOne(
            "select encode(recovery_public_key, 'hex') as public_hex, encode(recovery_secret_sealed, 'hex') as sealed_hex, created_at
             from tenant_keys where tenant_id = ?",
            [$tenant['tenant_id']],
        );
        if ($row === null) {
            return null;
        }
        $row->public = hex2bin($row->public_hex);
        $row->sealed = hex2bin($row->sealed_hex);

        return $row;
    }

    /** The tenant's recovery private key, opened with RECOVERY_KEK. */
    protected function recoverySecret(array $tenant): string
    {
        $row = $this->tenantKeyRow($tenant);
        $this->assertNotNull($row, 'the tenant has a recovery key');
        $secret = self::openSecretbox($row->sealed, $this->recoveryKek());
        $this->assertNotFalse($secret, 'recovery_secret_sealed opens with RECOVERY_KEK');

        return $secret;
    }

    protected function keyBackup(array $device, string $sealedKey): TestResponse
    {
        return $this->withToken($device['token'])->postJson('/api/v1/devices/key-backup', ['sealed_key' => self::b64url($sealedKey)]);
    }

    /** @return list<object> device_key_backups rows of the device, with sealed_key as raw bytes, by install epoch */
    protected function keyBackupsOf(int $deviceId): array
    {
        $rows = $this->fixture()->select(
            "select tenant_id, legal_entity_id, branch_id, device_id, install_epoch, encode(sealed_key, 'hex') as sealed_hex, created_at
             from device_key_backups where device_id = ? order by install_epoch",
            [$deviceId],
        );
        foreach ($rows as $row) {
            $row->sealed_key = hex2bin($row->sealed_hex);
        }

        return $rows;
    }

    /** @return array{0: int, 1: string} exit code and output of users:set-pin; an exception counts as exit 1 */
    protected function setPin(array $tenant, string $email, string $pin): array
    {
        try {
            $exit = Artisan::call('users:set-pin', ['tenant' => (string) $tenant['tenant_id'], 'email' => $email, '--pin' => $pin, '--staff' => $this->operatorStaff()]);

            return [$exit, Artisan::output()];
        } catch (\Throwable $e) {
            return [1, $e->getMessage()];
        }
    }

    /** An Argon2id PHC string as PHP's password_hash makes it, at a low cost to keep tests fast. */
    protected static function cheapPinHash(string $pin): string
    {
        return password_hash($pin, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
    }

    protected function pinHashOf(int $userId): ?string
    {
        return $this->fixture()->selectOne('select pin_hash from users where id = ?', [$userId])->pin_hash;
    }

    /**
     * A shift closing at schema_version 2 (shift_close.v2.schema.json, Q-081): the version 1 body
     * plus closed_at and clock_confirmation (null unless the cashier confirmed the date).
     */
    protected function shiftCloseV2(array $device, int $sequence, array $body = [], array $envelope = []): array
    {
        $close = $this->shiftClose($device, $sequence, array_replace([
            'closed_at' => '2026-12-10T21:00:00+05:00',
            'clock_confirmation' => null,
        ], $body), $envelope);
        $close['schema_version'] = $envelope['schema_version'] ?? 2;

        return $close;
    }
}

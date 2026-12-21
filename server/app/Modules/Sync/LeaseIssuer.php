<?php

namespace App\Modules\Sync;

use App\Modules\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The licence lease (SYN-4, PRM-6; sync-api.yaml Lease; core-tables.md tenants.paid_through_date;
 * Q-078, Q-083). Every POST /sync/documents and GET /sync/state response carries a fresh one: the
 * exact JSON bytes {tenant_id, device_id, install_epoch, issued_at, expires_at}, base64url, with
 * an Ed25519 signature by LEASE_SIGNING_KEY over those bytes. The device verifies the bytes it
 * received; there is no canonical form (TXN-2).
 *
 * expires_at is the earlier of issued_at + 14 days and the end of the tenant's paid_through_date
 * plus LICENCE_GRACE_DAYS, in Asia/Karachi. With no paid_through_date only the 14-day cap applies
 * (Q-083, pending owner review).
 */
final class LeaseIssuer
{
    public const DAYS = 14;

    private const ZONE = 'Asia/Karachi';

    /** The Ed25519 public key that verifies leases, 32 raw bytes. */
    public function publicKey(): string
    {
        return sodium_crypto_sign_publickey(self::keypair());
    }

    /**
     * Must run inside the device's tenant transaction.
     *
     * @return array{bytes: string, signature: string}
     */
    public function issue(TenantContext $device): array
    {
        $issued = CarbonImmutable::now()->utc();

        $paidThrough = DB::selectOne(
            "select to_char(paid_through_date, 'YYYY-MM-DD') as d from tenants where id = ?",
            [$device->tenantId],
        )?->d;

        $expires = self::expiresAt($issued, $paidThrough);

        $bytes = json_encode([
            'tenant_id' => $device->tenantId,
            'device_id' => $device->deviceId,
            'install_epoch' => $device->installEpoch,
            'issued_at' => ServerMeta::time($issued),
            'expires_at' => ServerMeta::time($expires),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [
            'bytes' => Base64Url::encode($bytes),
            'signature' => Base64Url::encode(sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey(self::keypair()))),
        ];
    }

    /**
     * When a lease issued at $issued ends: the earlier of $issued + 14 days and the end of the
     * paid-through date ('YYYY-MM-DD' or null) plus the grace days, in Asia/Karachi. Also used to
     * warn of leases ending soon (REC-5, Q-191).
     */
    public static function expiresAt(CarbonImmutable $issued, ?string $paidThrough): CarbonImmutable
    {
        $expires = $issued->utc()->addDays(self::DAYS);

        if ($paidThrough !== null) {
            $graceEnds = self::graceEnds($paidThrough);

            if ($graceEnds->lessThan($expires)) {
                $expires = $graceEnds;
            }
        }

        return $expires;
    }

    /**
     * The end of the paid-through date ('YYYY-MM-DD') plus the grace days: the start of the next day
     * in Asia/Karachi. No lease runs past it, and the store is unpaid from it (PRM-6, Q-218).
     */
    public static function graceEnds(string $paidThrough): CarbonImmutable
    {
        return CarbonImmutable::parse($paidThrough.' 00:00:00', self::ZONE)
            ->addDays((int) config('sync.licence_grace_days') + 1)
            ->utc();
    }

    private static function keypair(): string
    {
        return sodium_crypto_sign_seed_keypair(ConfiguredKey::bytes('sync.lease_signing_key', SODIUM_CRYPTO_SIGN_SEEDBYTES));
    }
}

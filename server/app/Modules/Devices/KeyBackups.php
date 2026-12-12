<?php

namespace App\Modules\Devices;

use App\Modules\Sync\Base64Url;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * POST /devices/key-backup (SYN-2; sync-api.yaml backupDeviceKey and KeyBackupRequest;
 * core-tables.md device_key_backups; Q-048). The device's 32-byte database key sealed to the
 * tenant recovery public key (a libsodium sealed box, 80 bytes), stored insert-only per (tenant,
 * device, install epoch) from the device token. A repeat upload keeps the first row.
 */
final class KeyBackups
{
    /** A sealed box of a 32-byte key: 32-byte ephemeral public key + 32 + 16-byte MAC. */
    public const SEALED_BYTES = SODIUM_CRYPTO_BOX_SEALBYTES + 32;

    /** The sealed key from a KeyBackupRequest body, or null when the body does not match it. */
    public static function parse(string $body): ?string
    {
        try {
            $data = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($data) || array_keys($data) !== ['sealed_key'] || ! is_string($data['sealed_key'])) {
            return null;
        }

        $sealed = Base64Url::decode($data['sealed_key']);

        return $sealed !== null && strlen($sealed) === self::SEALED_BYTES ? $sealed : null;
    }

    /** Must run inside the device's tenant transaction. */
    public function store(TenantContext $device, string $sealedKey): void
    {
        DB::insert(
            "insert into device_key_backups (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, sealed_key)
             values (?, ?, ?, ?, ?, decode(?, 'hex'))
             on conflict (tenant_id, device_id, install_epoch) do nothing",
            [$device->tenantId, $device->legalEntityId, $device->branchId, $device->deviceId, $device->installEpoch, bin2hex($sealedKey)],
        );
    }
}

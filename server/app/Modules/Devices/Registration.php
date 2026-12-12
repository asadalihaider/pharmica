<?php

namespace App\Modules\Devices;

use App\Modules\Devices\Exceptions\EnrolmentCodeInvalid;
use App\Modules\Sync\Base64Url;
use App\Modules\Sync\LeaseIssuer;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Support\Facades\DB;

/**
 * POST /devices/register (SYN-3, SYN-7; sync-api.yaml registerDevice; core-tables.md devices,
 * device_epochs, enrolment_codes, find_enrolment, lock_branch_for_device_code; Q-023, Q-024,
 * Q-049, Q-051, Q-056).
 *
 * The code is found with find_enrolment before any tenant context exists; tenant, legal entity
 * and branch then come from the code row, never from the request (TEN-3). The claim, the device
 * or its next epoch, the epoch's public key and the new device token are written in one
 * transaction. The response also carries the tenant recovery public key (created on the tenant's
 * first registration) and the lease public key (SYN-2, SYN-4; Q-047, Q-078).
 */
final class Registration
{
    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly RecoveryKeys $recoveryKeys,
        private readonly LeaseIssuer $leases,
    ) {}

    /**
     * @param  string  $publicKey  Ed25519 public key, 32 raw bytes
     * @return array{device_id: int, branch_code: string, device_code: string, install_epoch: int, device_token: string, recovery_public_key: string, lease_public_key: string}
     *
     * @throws EnrolmentCodeInvalid
     */
    public function register(string $code, string $publicKey): array
    {
        $found = DB::selectOne(
            "select tenant_id, enrolment_code_id from find_enrolment(decode(?, 'hex'))",
            [bin2hex(EnrolmentCodes::hash($code))],
        );

        if ($found === null) {
            throw new EnrolmentCodeInvalid;
        }

        return $this->transaction->run(
            new TenantContext(tenantId: (int) $found->tenant_id, role: 'device'),
            fn (): array => $this->enrol((int) $found->tenant_id, (int) $found->enrolment_code_id, $publicKey),
        );
    }

    private function enrol(int $tenantId, int $codeId, string $publicKey): array
    {
        // Atomic single-use claim: a concurrent claim of the same code waits here and then finds it used (Q-024).
        $claim = DB::selectOne(
            'update enrolment_codes set used_at = now()
             where id = ? and used_at is null and expires_at > now()
             returning legal_entity_id, branch_id, device_id',
            [$codeId],
        );

        if ($claim === null) {
            throw new EnrolmentCodeInvalid;
        }

        $branchId = (int) $claim->branch_id;
        $legalEntityId = (int) $claim->legal_entity_id;

        $device = $claim->device_id === null
            ? $this->newDevice($tenantId, $legalEntityId, $branchId)
            : $this->nextEpoch((int) $claim->device_id, $branchId);

        DB::insert(
            "insert into device_epochs (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, public_key)
             values (?, ?, ?, ?, ?, decode(?, 'hex'))",
            [$tenantId, $legalEntityId, $branchId, $device->id, $device->current_install_epoch, bin2hex($publicKey)],
        );

        // Token format {tenant_id}.{32 random bytes, base64url}; only its SHA-256 is stored (Q-030).
        $token = $tenantId.'.'.Base64Url::encode(random_bytes(32));

        DB::insert(
            "insert into device_tokens (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, token_hash)
             values (?, ?, ?, ?, ?, decode(?, 'hex'))",
            [$tenantId, $legalEntityId, $branchId, $device->id, $device->current_install_epoch, hash('sha256', $token)],
        );

        $branchCode = DB::selectOne('select code from branches where id = ?', [$branchId])->code;

        return [
            'device_id' => (int) $device->id,
            'branch_code' => (string) $branchCode,
            'device_code' => (string) $device->code,
            'install_epoch' => (int) $device->current_install_epoch,
            'device_token' => $token,
            'recovery_public_key' => Base64Url::encode($this->recoveryKeys->publicKeyFor($tenantId)),
            'lease_public_key' => Base64Url::encode($this->leases->publicKey()),
        ];
    }

    /**
     * Unbound code: a new device with epoch 1 and code W{n}, n one above the highest ever issued
     * in the branch, under the branch row lock (Q-051, Q-056). Devices are never deleted, so the
     * devices table holds every code ever issued; the unique index is the backstop.
     */
    private function newDevice(int $tenantId, int $legalEntityId, int $branchId): object
    {
        DB::select('select lock_branch_for_device_code(?::bigint)', [$branchId]);

        $highest = (int) DB::selectOne(
            "select coalesce(max(substring(code from 2)::bigint), 0) as n
             from devices where branch_id = ? and code ~ '^W[1-9][0-9]{0,17}$'",
            [$branchId],
        )->n;

        return DB::selectOne(
            'insert into devices (tenant_id, legal_entity_id, branch_id, code, current_install_epoch)
             values (?, ?, ?, ?, 1)
             returning id, code, current_install_epoch',
            [$tenantId, $legalEntityId, $branchId, 'W'.($highest + 1)],
        );
    }

    /** Bound code: the same device and code, the next epoch; the previous epoch's token is revoked (Q-023). */
    private function nextEpoch(int $deviceId, int $branchId): object
    {
        $device = DB::selectOne(
            'update devices set current_install_epoch = current_install_epoch + 1
             where id = ? and branch_id = ?
             returning id, code, current_install_epoch',
            [$deviceId, $branchId],
        );

        DB::update('update device_tokens set revoked_at = now() where device_id = ? and revoked_at is null', [$deviceId]);

        return $device;
    }
}

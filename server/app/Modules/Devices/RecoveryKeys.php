<?php

namespace App\Modules\Devices;

use App\Modules\Sync\ConfiguredKey;
use Illuminate\Support\Facades\DB;

/**
 * The tenant recovery key (SYN-2; core-tables.md tenant_keys; Q-047). One X25519 key pair per
 * tenant, created when it is first needed (the tenant's first registration) and never changed.
 * The private key is stored only as a libsodium secretbox under RECOVERY_KEK, nonce first; the
 * server itself never opens it. Journal entries and database key backups are sealed boxes to the
 * public key.
 */
final class RecoveryKeys
{
    /**
     * The tenant's recovery public key, 32 raw bytes, created if missing. Must run inside the
     * tenant's transaction; a concurrent creation keeps the first row.
     */
    public function publicKeyFor(int $tenantId): string
    {
        $existing = $this->stored($tenantId);

        if ($existing !== null) {
            return $existing;
        }

        $keypair = sodium_crypto_box_keypair();
        $secret = sodium_crypto_box_secretkey($keypair);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = $nonce.sodium_crypto_secretbox($secret, $nonce, ConfiguredKey::bytes('sync.recovery_kek', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        sodium_memzero($secret);

        DB::insert(
            "insert into tenant_keys (tenant_id, recovery_public_key, recovery_secret_sealed)
             values (?, decode(?, 'hex'), decode(?, 'hex'))
             on conflict (tenant_id) do nothing",
            [$tenantId, bin2hex(sodium_crypto_box_publickey($keypair)), bin2hex($sealed)],
        );

        return $this->stored($tenantId);
    }

    private function stored(int $tenantId): ?string
    {
        $row = DB::selectOne("select encode(recovery_public_key, 'hex') as k from tenant_keys where tenant_id = ?", [$tenantId]);

        return $row === null ? null : hex2bin($row->k);
    }
}

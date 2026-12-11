<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Models\DeviceToken;

/**
 * Device bearer tokens: {tenant_id}.{32 random bytes, base64url}, stored as SHA-256 (Q-030).
 * The prefix only selects which tenant's rows to search; the hash is then looked up
 * under that tenant's row-level security, so a forged prefix finds nothing.
 */
final class DeviceTokens
{
    private const FORMAT = '/^([1-9][0-9]{0,18})\.([A-Za-z0-9_-]{43})$/';

    /** @return int|null the tenant ID named by a well-formed token */
    public function tenantIdOf(?string $token): ?int
    {
        if ($token === null || ! preg_match(self::FORMAT, $token, $m)) {
            return null;
        }

        $tenantId = filter_var($m[1], FILTER_VALIDATE_INT);
        $secret = base64_decode(strtr($m[2], '-_', '+/'), true);

        if ($tenantId === false || $secret === false || strlen($secret) !== 32) {
            return null;
        }

        // Exactly one encoding per secret: reject non-canonical trailing bits.
        if (rtrim(strtr(base64_encode($secret), '+/', '-_'), '=') !== $m[2]) {
            return null;
        }

        return $tenantId;
    }

    /** Must run inside a tenant transaction for the token's tenant. */
    public function findActive(string $token): ?DeviceToken
    {
        return DeviceToken::query()
            ->whereRaw("token_hash = decode(?, 'hex')", [hash('sha256', $token)])
            ->whereNull('revoked_at')
            ->first(['id', 'tenant_id', 'legal_entity_id', 'branch_id', 'device_id', 'install_epoch']);
    }
}

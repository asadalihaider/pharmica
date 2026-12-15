<?php

namespace App\Modules\Tenancy;

use InvalidArgumentException;

/**
 * Who a request or job acts for. Tenant, legal entity and branch always come from
 * the authenticated user, the device token or the job's dispatch context, never
 * from request data (TEN-3).
 */
final class TenantContext
{
    /**
     * Roles set as app.user_role (Q-029). '' is a guest on a tenant's login page; `support` is
     * Netrex staff acting through an owner's grant (PRM-4, Q-187).
     */
    public const ROLES = ['owner', 'manager', 'qp', 'cashier', 'support', 'device', ''];

    public function __construct(
        public readonly int $tenantId,
        public readonly string $role,
        public readonly ?int $legalEntityId = null,
        public readonly ?int $branchId = null,
        public readonly ?int $userId = null,
        public readonly ?int $deviceId = null,
        public readonly ?int $installEpoch = null,
        public readonly ?int $staffUserId = null,
    ) {
        if ($tenantId < 1) {
            throw new InvalidArgumentException('Tenant ID must be positive.');
        }

        if (! in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException("Unknown role [{$role}].");
        }
    }

    /** $staffUserId: the Netrex staff member acting as the store's support user (PRM-4). */
    public function forUser(int $userId, string $role, int $legalEntityId, int $branchId, ?int $staffUserId = null): self
    {
        return new self($this->tenantId, $role, $legalEntityId, $branchId, userId: $userId, staffUserId: $staffUserId);
    }

    public function forDevice(int $deviceId, int $installEpoch, int $legalEntityId, int $branchId): self
    {
        return new self($this->tenantId, 'device', $legalEntityId, $branchId, deviceId: $deviceId, installEpoch: $installEpoch);
    }

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string, int|string|null> $values */
    public static function fromArray(array $values): self
    {
        return new self(...$values);
    }
}

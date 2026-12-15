<?php

namespace App\Modules\Support;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * A Netrex staff member at work in a store (PRM-4, Q-187). Each back-office request of a support
 * session enters again: the grant must still be active and the staff member enabled. The request
 * then runs as the store's support user with the staff member recorded on every audit event, and
 * under a read-only grant its transaction is READ ONLY, so PostgreSQL refuses any change.
 */
final class SupportSessions
{
    public const SESSION_STAFF = 'support.staff_user_id';

    public const SESSION_GRANT = 'support.grant_id';

    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly SupportAccess $access,
    ) {}

    /**
     * Binds the staff member to the open tenant transaction under the grant.
     *
     * @return User the store's support user
     *
     * @throws AuthorizationException the grant is not active, or the staff member is disabled
     */
    public function enter(int $grantId, int $staffUserId): User
    {
        if ($this->transaction->current() === null) {
            throw new MissingTenantContext('Support sessions run inside a tenant transaction.');
        }

        $grant = $this->access->activeGrantById($grantId);
        $support = $this->access->supportUser();
        if ($grant === null || $support === null || ! self::staffEnabled($staffUserId)) {
            throw new AuthorizationException('Support access has ended.');
        }

        $this->transaction->bindUser($support, $staffUserId);
        if (! $grant->allow_changes) {
            $this->transaction->makeReadOnly();
        }

        return $support;
    }

    public static function staffEnabled(int $staffUserId): bool
    {
        return DB::selectOne('select 1 from staff_users where id = ? and disabled_at is null', [$staffUserId]) !== null;
    }
}

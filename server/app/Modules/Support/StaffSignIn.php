<?php

namespace App\Modules\Support;

use App\Modules\Audit\Audit;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Support\Facades\DB;

/**
 * A Netrex staff member signing in on a store's login page (PRM-4, Q-187): the email is a staff
 * account's and not one of the store's users, the password matches, the account is enabled, and
 * the store has an active grant. Every attempt is an audit event naming the staff member.
 */
final class StaffSignIn
{
    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly SupportAccess $access,
        private readonly Audit $audit,
    ) {}

    /** Whether the email belongs to a staff account and to none of this store's users. */
    public function isStaffEmail(string $email): bool
    {
        return DB::selectOne('select 1 from users where email = ?', [$email]) === null
            && DB::selectOne('select 1 from staff_users where email = ?', [$email]) !== null;
    }

    /**
     * @return array{user: User, staff_user_id: int, grant_id: int}|null null when refused (logged)
     */
    public function attempt(string $email, string $password): ?array
    {
        $tenant = $this->transaction->current();
        $staff = DB::selectOne('select id, password_hash, disabled_at from staff_users where email = ?', [$email]);
        if ($tenant === null || $staff === null) {
            return null;
        }

        $context = new TenantContext(tenantId: $tenant->tenantId, role: '', staffUserId: (int) $staff->id);
        $refuse = function (string $reason) use ($context): null {
            $this->audit->refused('sign_in', $reason, context: $context);

            return null;
        };

        if (! password_verify($password, (string) $staff->password_hash)) {
            return $refuse('wrong password');
        }
        if ($staff->disabled_at !== null) {
            return $refuse('staff account disabled');
        }

        $grant = $this->access->activeGrant();
        $support = $this->access->supportUser();
        if ($grant === null || $support === null) {
            return $refuse('no active support access for this store');
        }

        $this->audit->outside('sign_in', 'support_grant', (int) $grant->id, ['allow_changes' => (bool) $grant->allow_changes], context: $context->forUser(
            (int) $support->id, 'support', (int) $support->legal_entity_id, (int) $support->branch_id, (int) $staff->id,
        ));

        return ['user' => $support, 'staff_user_id' => (int) $staff->id, 'grant_id' => (int) $grant->id];
    }
}

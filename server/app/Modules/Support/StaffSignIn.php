<?php

namespace App\Modules\Support;

use App\Modules\Audit\Audit;
use App\Modules\Support\Models\Staff;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * A Netrex staff member signing in on a store's login page (PRM-4, Q-187): the email is a staff
 * account's and not one of the store's users, the password matches, the account is enabled, the
 * store has an active grant, and the authenticator app's code is right (Q-263), as on the Netrex panel. Every attempt is an audit event naming the staff member.
 */
final class StaffSignIn
{
    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly SupportAccess $access,
        private readonly Audit $audit,
        private readonly AppAuthentication $app,
    ) {}

    /** Whether the email belongs to a staff account and to none of this store's users. */
    public function isStaffEmail(string $email): bool
    {
        return DB::selectOne('select 1 from users where email = ?', [$email]) === null
            && DB::selectOne('select 1 from staff_users where email = ?', [$email]) !== null;
    }

    /**
     * Refusals are logged. Asking for the code is not one: `code_needed` is said only once everything else is right.
     *
     * @return array{user: User, staff_user_id: int, grant_id: int}|'refused'|'no_app_code'|'code_needed'|'wrong_code'
     */
    public function attempt(string $email, #[SensitiveParameter] string $password, #[SensitiveParameter] string $code = ''): array|string
    {
        $tenant = $this->transaction->current();
        $staff = DB::selectOne('select id, password_hash, disabled_at from staff_users where email = ?', [$email]);
        if ($tenant === null || $staff === null) {
            return 'refused';
        }

        $context = new TenantContext(tenantId: $tenant->tenantId, role: '', staffUserId: (int) $staff->id);
        $refuse = function (string $reason, string $answer = 'refused') use ($context): string {
            $this->audit->refused('sign_in', $reason, context: $context);

            return $answer;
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

        $secret = Staff::query()->findOrFail((int) $staff->id)->getAppAuthenticationSecret();
        if ($secret === null) {
            return $refuse('no authenticator code set up', 'no_app_code');
        }
        if ($code === '') {
            return 'code_needed';
        }
        // At most 5 codes a minute for one staff member, from wherever they are typed.
        if (! RateLimiter::attempt('staff-store-code:'.$staff->id, 5, fn () => true)) {
            return $refuse('too many authenticator codes', 'wrong_code');
        }
        // A code works once, on the panel and here together.
        if (! $this->app->verifyCode($code, $secret, shouldPreventCodeReuse: true)) {
            return $refuse('wrong authenticator code', 'wrong_code');
        }

        $this->audit->outside('sign_in', 'support_grant', (int) $grant->id, ['allow_changes' => (bool) $grant->allow_changes], context: $context->forUser(
            (int) $support->id, 'support', (int) $support->legal_entity_id, (int) $support->branch_id, (int) $staff->id,
        ));

        return ['user' => $support, 'staff_user_id' => (int) $staff->id, 'grant_id' => (int) $grant->id];
    }
}

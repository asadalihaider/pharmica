<?php

namespace App\Modules\Support;

use App\Modules\Audit\Audit;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\RolePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The access an owner gives Netrex staff (PRM-4, Q-187; core-tables.md section 19f
 * `support_grants`): 1 hour to 7 days, read-only unless changes are allowed, ended early by the
 * owner if they wish. Staff act as the store's one `support` user, made with the first grant: it
 * has an unusable password and no PIN, so it never signs in itself and never reaches a counter.
 */
final class SupportAccess
{
    public const MIN_HOURS = 1;

    public const MAX_HOURS = 168;

    /** The support user's email; `.invalid` never delivers. */
    public const SUPPORT_EMAIL = 'support@netrex.invalid';

    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly RolePermissions $permissions,
        private readonly Audit $audit,
    ) {}

    /**
     * @return int the new grant's id
     *
     * @throws AuthorizationException not the owner
     * @throws InvalidArgumentException hours outside 1 to 168
     */
    public function grant(int $hours, bool $allowChanges, ?string $reason, User $by): int
    {
        $this->authorize($by, 'support.grant', 'give support access');

        if ($hours < self::MIN_HOURS || $hours > self::MAX_HOURS) {
            throw new InvalidArgumentException('Support access lasts from 1 hour to 7 days.');
        }
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);

        $this->ensureSupportUser($by);
        $id = (int) DB::selectOne(
            'insert into support_grants (tenant_id, granted_by_user_id, granted_at, ends_at, allow_changes, reason)
             values (?, ?, now(), now() + make_interval(hours => ?), ?, ?) returning id',
            [(int) $by->tenant_id, (int) $by->id, $hours, $allowChanges, $reason],
        )->id;

        $this->audit->record('support.grant', 'support_grant', $id, after: ['hours' => $hours, 'allow_changes' => $allowChanges, 'reason' => $reason]);

        return $id;
    }

    /**
     * Ends a grant now; staff signed in under it are signed out at their next request.
     *
     * @throws AuthorizationException not the owner
     * @throws InvalidArgumentException no such grant, or it has already ended
     */
    public function end(int $grantId, User $by): void
    {
        $this->authorize($by, 'support.end', 'end support access');

        $ended = DB::update(
            'update support_grants set ended_at = now(), ended_by_user_id = ? where id = ? and ended_at is null and ends_at > now()',
            [(int) $by->id, $grantId],
        );
        if ($ended !== 1) {
            throw new InvalidArgumentException('That support access has already ended.');
        }

        $this->audit->record('support.end', 'support_grant', $grantId);
    }

    /** The active grant that ends last, or null (read in the current tenant transaction). */
    public function activeGrant(): ?object
    {
        return DB::selectOne(
            'select id, allow_changes, ends_at from support_grants
             where ended_at is null and now() < ends_at order by ends_at desc, id desc limit 1',
        );
    }

    /** @return object|null the grant if it is active now */
    public function activeGrantById(int $grantId): ?object
    {
        return DB::selectOne(
            'select id, allow_changes, ends_at from support_grants where id = ? and ended_at is null and now() < ends_at',
            [$grantId],
        );
    }

    public function supportUser(): ?User
    {
        return User::query()->where('role', 'support')->first();
    }

    /**
     * Every grant, newest first, with who gave it and the staff activity under it, for the owner.
     *
     * @return array{grants: list<object>, activity: list<object>}
     */
    public function history(User $by): array
    {
        $this->authorize($by, 'support.view', 'see support access');

        $grants = DB::select(
            'select g.*, coalesce(u.name, u.email) as granted_by,
                    (g.ended_at is null and now() < g.ends_at) as active
             from support_grants g join users u on u.id = g.granted_by_user_id
             order by g.granted_at desc, g.id desc',
        );
        $activity = DB::select(
            'select e.occurred_at, e.action, e.outcome, e.after, e.subject_type, e.subject_id, s.name as staff_name, s.email as staff_email
             from audit_events e left join staff_users s on s.id = e.staff_user_id
             where e.staff_user_id is not null order by e.id desc limit 500',
        );

        return ['grants' => $grants, 'activity' => $activity];
    }

    private function ensureSupportUser(User $by): void
    {
        if ($this->supportUser() !== null) {
            return;
        }

        DB::insert(
            "insert into users (tenant_id, legal_entity_id, branch_id, email, password_hash, role, name)
             values (?, ?, ?, ?, ?, 'support', 'Netrex support')",
            [(int) $by->tenant_id, (int) $by->legal_entity_id, (int) $by->branch_id, self::SUPPORT_EMAIL, Hash::make(Str::random(64))],
        );
    }

    private function authorize(User $by, string $action, string $what): void
    {
        if ($this->transaction->current() === null) {
            throw new MissingTenantContext('Support access changes run inside a tenant transaction.');
        }

        $this->permissions->authorizeOwner($by, $action, $what);
    }
}

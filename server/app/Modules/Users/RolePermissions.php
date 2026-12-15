<?php

namespace App\Modules\Users;

use App\Modules\Audit\Audit;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use WeakMap;

/**
 * Who may do what in a store (PRM-1, PRM-2, PRM-4; Q-186; core-tables.md section 19f
 * `role_permissions`): the owner has everything, and so does the support role; manager, qp and
 * cashier have the owner's choices, or the defaults in Permissions. Read inside the request's
 * tenant transaction, under row-level security. Every service checks here, and a refusal is an
 * audit event (AUD-1, Q-184).
 */
final class RolePermissions
{
    /** @var WeakMap<TenantContext, array<string, array<string, bool>>> choices read in this transaction */
    private WeakMap $read;

    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly Audit $audit,
    ) {
        $this->read = new WeakMap;
    }

    public function allows(?User $user, string $permission): bool
    {
        if ($user === null || $user->isDisabled()) {
            return false;
        }

        return $this->roleAllows((string) $user->role, $permission);
    }

    /** For a role read from a users row of the current tenant (an approver at the counter). */
    public function roleAllows(string $role, string $permission): bool
    {
        if (! in_array($permission, Permissions::all(), true)) {
            return false;
        }
        if ($role === 'owner' || $role === 'support') {
            return true;
        }
        if (! in_array($role, Permissions::EDITABLE_ROLES, true)) {
            return false;
        }

        return $this->choices($role)[$permission] ?? in_array($permission, Permissions::DEFAULTS[$role], true);
    }

    /**
     * Refuses, and logs the refusal, unless the user has the permission in their own store.
     *
     * @throws AuthorizationException
     */
    public function authorize(User $user, string $permission, string $what): void
    {
        $this->inOwnStore($user);

        if (! $this->allows($user, $permission)) {
            $reason = "You do not have permission to {$what}.";
            $this->audit->refused('access.'.$permission, $reason);

            throw new AuthorizationException($reason);
        }
    }

    /**
     * Refuses, and logs the refusal as $action, unless the user is the store's owner.
     *
     * @throws AuthorizationException
     */
    public function authorizeOwner(User $user, string $action, string $what): void
    {
        $this->inOwnStore($user);

        if ($user->role !== 'owner' || $user->isDisabled()) {
            $reason = "Only the owner can {$what}.";
            $this->audit->refused($action, $reason);

            throw new AuthorizationException($reason);
        }
    }

    /** @return array<string, list<string>> each editable role's permissions as they stand */
    public function matrix(User $by): array
    {
        $this->authorizeOwner($by, 'permission', 'see permissions');

        $matrix = [];
        foreach (Permissions::EDITABLE_ROLES as $role) {
            $matrix[$role] = array_values(array_filter(Permissions::all(), fn (string $p) => $this->roleAllows($role, $p)));
        }

        return $matrix;
    }

    /**
     * The owner gives or takes one permission from a role.
     *
     * @throws AuthorizationException not the owner
     * @throws InvalidArgumentException not an editable role or not a permission
     */
    public function set(string $role, string $permission, bool $allowed, User $by): void
    {
        $this->authorizeOwner($by, 'permission', 'change permissions');

        if (! in_array($role, Permissions::EDITABLE_ROLES, true)) {
            throw new InvalidArgumentException("The {$role} role's permissions cannot be changed.");
        }
        if (! in_array($permission, Permissions::all(), true)) {
            throw new InvalidArgumentException("[{$permission}] is not a permission.");
        }

        $was = $this->roleAllows($role, $permission);
        if ($was === $allowed) {
            return;
        }

        DB::insert(
            'insert into role_permissions (tenant_id, role, permission, allowed, updated_at, updated_by_user_id)
             values (?, ?, ?, ?, now(), ?)
             on conflict (tenant_id, role, permission)
             do update set allowed = excluded.allowed, updated_at = excluded.updated_at, updated_by_user_id = excluded.updated_by_user_id',
            [(int) $by->tenant_id, $role, $permission, $allowed, (int) $by->id],
        );
        $this->forget();

        $this->audit->record('permission', 'role', $role, [$permission => $was], [$permission => $allowed]);
    }

    /**
     * Sets a role's whole list at once (the Permissions page).
     *
     * @param  list<string>  $permissions
     */
    public function setRole(string $role, array $permissions, User $by): void
    {
        foreach (Permissions::all() as $permission) {
            $this->set($role, $permission, in_array($permission, $permissions, true), $by);
        }
    }

    /** @return array<string, bool> */
    private function choices(string $role): array
    {
        $context = $this->transaction->current();
        if ($context === null) {
            return [];
        }

        if (! isset($this->read[$context])) {
            $all = [];
            foreach (DB::select('select role, permission, allowed from role_permissions') as $row) {
                $all[$row->role][$row->permission] = (bool) $row->allowed;
            }
            $this->read[$context] = $all;
        }

        return $this->read[$context][$role] ?? [];
    }

    private function forget(): void
    {
        $this->read = new WeakMap;
    }

    private function inOwnStore(User $user): void
    {
        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Permissions are checked inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $user->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

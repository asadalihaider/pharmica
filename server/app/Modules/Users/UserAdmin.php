<?php

namespace App\Modules\Users;

use App\Modules\Audit\Audit;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Exceptions\UserRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Managing the store's users from the back office (TEN-2, TEN-3, SYN-7; core-tables.md users as
 * amended for slice 8; Q-079, Q-111, Q-115, Q-119). Runs inside the back-office request's tenant
 * transaction; tenant, legal entity and branch come from the acting user, and row-level security
 * keeps every read and write to that tenant.
 *
 * - The owner creates users (email, role, password) and changes roles, and disables users: a
 *   disabled user cannot log in, has the PIN cleared, and leaves the devices' cashiers. No user
 *   disables themselves or changes their own role, and the last enabled owner is neither disabled
 *   nor given another role (Q-122). A disabled user changes nothing.
 * - The owner and managers set or clear PINs of cashiers and QPs. Owner and manager PINs come only
 *   from the users:set-pin command (Q-115).
 */
final class UserAdmin
{
    public const ROLES = ['owner', 'manager', 'qp', 'cashier'];

    /** Roles whose PIN the screen sets or clears (Q-111, Q-115). */
    public const PIN_ROLES = ['cashier', 'qp'];

    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly RolePermissions $permissions,
        private readonly Audit $audit,
    ) {}

    /**
     * @return int the new users.id
     *
     * @throws AuthorizationException not the owner
     * @throws UserRefused bad_role, email_taken, short_password, bad_name
     */
    public function create(string $email, string $role, string $password, User $by, ?string $name = null): int
    {
        $this->authorizeOwner($by, 'user.create', 'create users');

        if (! in_array($role, self::ROLES, true)) {
            throw new UserRefused('bad_role');
        }
        if (DB::selectOne('select 1 from users where email = ?', [$email]) !== null) {
            throw new UserRefused('email_taken');
        }
        if (! StorePasswords::longEnough($password)) {
            throw new UserRefused('short_password');
        }
        $name = self::checkedName($name);

        try {
            // A savepoint, so a concurrent create of the same email leaves the request's transaction usable.
            $id = DB::transaction(fn (): int => (int) DB::selectOne(
                'insert into users (tenant_id, legal_entity_id, branch_id, email, password_hash, role, name) values (?, ?, ?, ?, ?, ?, ?) returning id',
                [(int) $by->tenant_id, (int) $by->legal_entity_id, (int) $by->branch_id, $email, Hash::make($password), $role, $name],
            )->id);
        } catch (UniqueConstraintViolationException) {
            throw new UserRefused('email_taken');
        }

        $this->audit->record('user.create', 'user', $id, after: ['role' => $role, 'email' => $email]);

        return $id;
    }

    /**
     * The name the counters show; the user can change it there too (PRM-1, Q-131, Q-262).
     *
     * @throws AuthorizationException not the owner
     * @throws UserRefused unknown_user, bad_name
     */
    public function rename(int $userId, ?string $name, User $by): void
    {
        $this->authorizeOwner($by, 'user.name', 'name users');
        $this->find($userId);
        $name = self::checkedName($name);
        $was = DB::selectOne('select name from users where id = ?', [$userId])->name;

        if ($name === null || $name === $was) {
            return; // a name set earlier is changed, never removed
        }

        DB::update('update users set name = ? where id = ?', [$name, $userId]);
        $this->audit->record('user.name', 'user', $userId, ['name' => $was], ['name' => $name]);
    }

    /**
     * @throws AuthorizationException not the owner
     * @throws UserRefused unknown_user, bad_role, own_account, last_owner
     */
    public function changeRole(int $userId, string $role, User $by): void
    {
        $this->authorizeOwner($by, 'user.role', 'change roles');
        $user = $this->find($userId);

        if (! in_array($role, self::ROLES, true)) {
            throw new UserRefused('bad_role');
        }
        $this->protectAccount($user, $by, losesOwner: $role !== 'owner');

        if ($role === $user->role) {
            return;
        }

        DB::update('update users set role = ? where id = ?', [$role, $userId]);
        $this->audit->record('user.role', 'user', $userId, ['role' => $user->role], ['role' => $role]);
    }

    /**
     * @throws AuthorizationException not an owner or manager, or the user is not a cashier or QP
     * @throws UserRefused unknown_user, disabled_user, bad_pin
     */
    public function setPin(int $userId, string $pin, User $by): void
    {
        $user = $this->authorizePin($userId, $by);

        // A disabled user never has a PIN (Q-111).
        if ($user->disabled_at !== null) {
            throw new UserRefused('disabled_user');
        }
        if (! CashierPins::valid($pin)) {
            throw new UserRefused('bad_pin');
        }

        // Disabled meanwhile by another request: still no PIN.
        if (DB::update('update users set pin_hash = ? where id = ? and disabled_at is null', [password_hash($pin, PASSWORD_ARGON2ID), $userId]) === 0) {
            throw new UserRefused('disabled_user');
        }

        $this->audit->record('user.pin', 'user', $userId, after: ['pin' => 'set']);
    }

    /**
     * @throws AuthorizationException not an owner or manager, or the user is not a cashier or QP
     * @throws UserRefused unknown_user
     */
    public function clearPin(int $userId, User $by): void
    {
        $this->authorizePin($userId, $by);

        DB::update('update users set pin_hash = null where id = ?', [$userId]);
        $this->audit->record('user.pin', 'user', $userId, after: ['pin' => 'cleared']);
    }

    /**
     * Sets disabled_at (kept from the first time) and clears the PIN (Q-111).
     *
     * @throws AuthorizationException not the owner
     * @throws UserRefused unknown_user, own_account, last_owner
     */
    public function disable(int $userId, User $by): void
    {
        $this->authorizeOwner($by, 'user.disable', 'disable users');
        $user = $this->find($userId);
        $this->protectAccount($user, $by, losesOwner: true);

        DB::update('update users set disabled_at = coalesce(disabled_at, now()), pin_hash = null where id = ?', [$userId]);
        if ($user->disabled_at === null) {
            $this->audit->record('user.disable', 'user', $userId, after: ['disabled' => true]);
        }
    }

    /** Whether the user may set or clear the PIN of a user with this role (for the screen). */
    public static function maySetPin(User $by, string $role): bool
    {
        return app(RolePermissions::class)->allows($by, Permissions::SET_PINS) && in_array($role, self::PIN_ROLES, true);
    }

    /** @throws UserRefused bad_name */
    private static function checkedName(?string $name): ?string
    {
        $name = trim((string) $name);
        if (mb_strlen($name) > OwnProfile::MAX_NAME_CHARACTERS) {
            throw new UserRefused('bad_name');
        }

        return $name === '' ? null : $name;
    }

    private function authorizePin(int $userId, User $by): object
    {
        $this->context();
        $this->permissions->authorize($by, Permissions::SET_PINS, 'set PINs');
        $user = $this->find($userId);

        if (! self::maySetPin($by, $user->role)) {
            $this->audit->refused('user.pin', 'PINs are set here for cashiers and QPs only.', 'user', $userId);

            throw new AuthorizationException('PINs are set here for cashiers and QPs only.');
        }

        return $user;
    }

    /** @throws UserRefused unknown_user */
    private function find(int $userId): object
    {
        // Row-level security hides other tenants' users; the support user is not one of the
        // store's users (PRM-4, Q-187).
        return DB::selectOne("select id, role, disabled_at from users where id = ? and role <> 'support'", [$userId]) ?? throw new UserRefused('unknown_user');
    }

    /**
     * No user disables themselves or changes their own role, and the last enabled owner of the
     * tenant is neither disabled nor given another role (Q-122).
     *
     * @param  bool  $losesOwner  whether the change leaves the user no longer an enabled owner
     *
     * @throws UserRefused own_account, last_owner
     */
    private function protectAccount(object $user, User $by, bool $losesOwner): void
    {
        if ((int) $user->id === (int) $by->id) {
            throw new UserRefused('own_account');
        }

        if (! $losesOwner || $user->role !== 'owner' || $user->disabled_at !== null) {
            return;
        }

        // The enabled owners are locked, so two owners cannot remove each other at the same time.
        $others = DB::select(
            "select id from users where role = 'owner' and disabled_at is null and id <> ? order by id for update",
            [(int) $user->id],
        );

        if ($others === []) {
            throw new UserRefused('last_owner');
        }
    }

    private function authorizeOwner(User $by, string $action, string $what): void
    {
        $this->context();
        $this->permissions->authorizeOwner($by, $action, $what);
    }

    private function context(): void
    {
        if ($this->transaction->current() === null) {
            throw new MissingTenantContext('User changes run inside a tenant transaction.');
        }
    }
}

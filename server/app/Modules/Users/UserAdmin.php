<?php

namespace App\Modules\Users;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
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

    private const PIN_SETTERS = ['owner', 'manager'];

    public function __construct(private readonly TenantTransaction $transaction) {}

    /**
     * @return int the new users.id
     *
     * @throws AuthorizationException not the owner
     * @throws UserRefused bad_role, email_taken
     */
    public function create(string $email, string $role, string $password, User $by): int
    {
        $this->authorize($by, ['owner'], 'create users');

        if (! in_array($role, self::ROLES, true)) {
            throw new UserRefused('bad_role');
        }
        if (DB::selectOne('select 1 from users where email = ?', [$email]) !== null) {
            throw new UserRefused('email_taken');
        }

        try {
            // A savepoint, so a concurrent create of the same email leaves the request's transaction usable.
            return DB::transaction(fn (): int => (int) DB::selectOne(
                'insert into users (tenant_id, legal_entity_id, branch_id, email, password_hash, role) values (?, ?, ?, ?, ?, ?) returning id',
                [(int) $by->tenant_id, (int) $by->legal_entity_id, (int) $by->branch_id, $email, Hash::make($password), $role],
            )->id);
        } catch (UniqueConstraintViolationException) {
            throw new UserRefused('email_taken');
        }
    }

    /**
     * @throws AuthorizationException not the owner
     * @throws UserRefused unknown_user, bad_role, own_account, last_owner
     */
    public function changeRole(int $userId, string $role, User $by): void
    {
        $this->authorize($by, ['owner'], 'change roles');
        $user = $this->find($userId);

        if (! in_array($role, self::ROLES, true)) {
            throw new UserRefused('bad_role');
        }
        $this->protectAccount($user, $by, losesOwner: $role !== 'owner');

        DB::update('update users set role = ? where id = ?', [$role, $userId]);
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
    }

    /**
     * @throws AuthorizationException not an owner or manager, or the user is not a cashier or QP
     * @throws UserRefused unknown_user
     */
    public function clearPin(int $userId, User $by): void
    {
        $this->authorizePin($userId, $by);

        DB::update('update users set pin_hash = null where id = ?', [$userId]);
    }

    /**
     * Sets disabled_at (kept from the first time) and clears the PIN (Q-111).
     *
     * @throws AuthorizationException not the owner
     * @throws UserRefused unknown_user, own_account, last_owner
     */
    public function disable(int $userId, User $by): void
    {
        $this->authorize($by, ['owner'], 'disable users');
        $this->protectAccount($this->find($userId), $by, losesOwner: true);

        DB::update('update users set disabled_at = coalesce(disabled_at, now()), pin_hash = null where id = ?', [$userId]);
    }

    /** Whether the user may set or clear the PIN of a user with this role (for the screen). */
    public static function maySetPin(User $by, string $role): bool
    {
        return in_array($by->role, self::PIN_SETTERS, true) && in_array($role, self::PIN_ROLES, true);
    }

    private function authorizePin(int $userId, User $by): object
    {
        $this->authorize($by, self::PIN_SETTERS, 'set PINs');
        $user = $this->find($userId);

        if (! self::maySetPin($by, $user->role)) {
            throw new AuthorizationException('PINs are set here for cashiers and QPs only.');
        }

        return $user;
    }

    /** @throws UserRefused unknown_user */
    private function find(int $userId): object
    {
        // Row-level security hides other tenants' users.
        return DB::selectOne('select id, role, disabled_at from users where id = ?', [$userId]) ?? throw new UserRefused('unknown_user');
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

    /** @param list<string> $roles */
    private function authorize(User $by, array $roles, string $what): void
    {
        if (! in_array($by->role, $roles, true) || $by->isDisabled()) {
            throw new AuthorizationException("Only an enabled {$this->list($roles)} can {$what}.");
        }

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('User changes run inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }

    /** @param list<string> $roles */
    private function list(array $roles): string
    {
        return implode(' or ', $roles);
    }
}

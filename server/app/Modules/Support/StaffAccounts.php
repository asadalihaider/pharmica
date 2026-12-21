<?php

namespace App\Modules\Support;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * Netrex staff accounts (PRM-1, PRM-4, Q-187; core-tables.md section 19f `staff_users`): global,
 * made and disabled only by operator commands run as the owner role. The application role can only
 * read them, to check a staff sign-in under a store's grant.
 */
final class StaffAccounts
{
    public const CONNECTION = 'pgsql_owner';

    public const ROLES = ['support', 'super_admin'];

    public const MIN_PASSWORD = 12;

    /** @throws InvalidArgumentException */
    public function create(string $email, string $name, string $role, string $password): int
    {
        $email = strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("[{$email}] is not an email address.");
        }
        if (trim($name) === '') {
            throw new InvalidArgumentException('A staff account needs a name.');
        }
        if (! in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException("The role [{$role}] is not support or super_admin.");
        }
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new InvalidArgumentException('The password must be at least '.self::MIN_PASSWORD.' characters.');
        }

        try {
            return (int) DB::connection(self::CONNECTION)->selectOne(
                'insert into staff_users (email, name, password_hash, role) values (?, ?, ?, ?) returning id',
                [$email, trim($name), Hash::make($password), $role],
            )->id;
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException("A staff account with the email [{$email}] already exists.");
        }
    }

    /** Whether any staff account exists; the first is made without a super admin (Q-197). */
    public function any(): bool
    {
        return (bool) DB::connection(self::CONNECTION)->selectOne('select exists (select 1 from staff_users) as found')->found;
    }

    /** @throws InvalidArgumentException no such staff account */
    public function disable(string $email): void
    {
        $changed = DB::connection(self::CONNECTION)->update(
            'update staff_users set disabled_at = coalesce(disabled_at, now()) where email = ?',
            [strtolower(trim($email))],
        );
        if ($changed !== 1) {
            throw new InvalidArgumentException("No staff account has the email [{$email}].");
        }
    }
}

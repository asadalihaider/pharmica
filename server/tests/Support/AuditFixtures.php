<?php

namespace Tests\Support;

use App\Modules\Support\SupportAccess;
use App\Modules\Support\SupportSessions;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\RolePermissions;
use Closure;

/**
 * Slice 15 (AUD-1, PRM-1, PRM-4; Q-184 to Q-187; core-tables.md section 19f).
 *
 * Interfaces the tests rely on:
 * - `App\Modules\Audit\Audit`: record() and refused() (action, subject type and id, before, after,
 *   reason); the actor comes from the tenant transaction.
 * - `audit:chain {--today=YYYY-MM-DD}` closes the windows and sends the digests; `audit:verify
 *   {--tenant=slug}` exits 1 and names the first window that differs.
 * - `App\Modules\Users\RolePermissions::set(role, permission, allowed, by)` and `allows(user, permission)`.
 * - `App\Modules\Support\SupportAccess::grant(hours, allowChanges, reason, by)` and `end(grantId, by)`.
 * - `App\Modules\Support\SupportSessions::enter(grantId, staffUserId)` binds a staff member to the
 *   open tenant transaction as the back-office middleware does (READ ONLY under a read-only grant).
 * - `staff:create --email --name --role --password` and `staff:disable --email`.
 * - Pages: /admin/audit-log, /admin/permissions, /admin/support-access.
 */
trait AuditFixtures
{
    /** @return list<object> the tenant's audit events, oldest first */
    protected function auditEvents(array $tenant, ?string $action = null): array
    {
        $sql = 'select * from audit_events where tenant_id = ?';
        $bindings = [$tenant['tenant_id']];
        if ($action !== null) {
            $sql .= ' and action = ?';
            $bindings[] = $action;
        }

        return $this->fixture()->select($sql.' order by id', $bindings);
    }

    /** @return list<string> the tenant's audit actions, oldest first, as "action:outcome" */
    protected function auditActions(array $tenant): array
    {
        return array_map(fn (object $e) => "{$e->action}:{$e->outcome}", $this->auditEvents($tenant));
    }

    protected function decoded(?string $value): ?array
    {
        return $value === null ? null : json_decode($value, true);
    }

    /** @return list<object> the tenant's audit windows, oldest first, hashes in hex */
    protected function auditWindows(array $tenant): array
    {
        return $this->fixture()->select(
            "select window_date::text as window_date, audit_count, inbox_count,
                    encode(previous_sha256, 'hex') as previous, encode(sha256, 'hex') as hash
             from audit_windows where tenant_id = ? order by window_date",
            [$tenant['tenant_id']],
        );
    }

    /** Moves an audit event to a time (the fixture connection may update; the app role may not). */
    protected function backdateEvent(int $eventId, string $at): void
    {
        $this->fixture()->update('update audit_events set occurred_at = ? where id = ?', [$at, $eventId]);
    }

    protected function backdateInbox(array $tenant, string $at): void
    {
        $this->fixture()->update('update inbox set received_at = ? where tenant_id = ?', [$at, $tenant['tenant_id']]);
    }

    protected function staffUser(string $email = 'ali@netrex.example', string $role = 'support', string $password = 'staff-pass-1'): int
    {
        return $this->fixture()->selectOne(
            'insert into staff_users (email, name, password_hash, role, created_at) values (?, ?, ?, ?, now()) returning id',
            [$email, 'Ali (Netrex)', bcrypt($password), $role],
        )->id;
    }

    protected function grantSupport(array $tenant, int $ownerId, int $hours = 4, bool $allowChanges = false, ?string $reason = 'printer setup'): int
    {
        return $this->asUser($tenant, $ownerId, fn (User $owner) => app(SupportAccess::class)->grant($hours, $allowChanges, $reason, $owner));
    }

    /** Runs the callback as the staff member under the grant, as a back-office request would. */
    protected function asStaff(array $tenant, int $grantId, int $staffUserId, Closure $callback): mixed
    {
        return app(TenantTransaction::class)->run(new TenantContext(tenantId: $tenant['tenant_id'], role: ''), function () use ($grantId, $staffUserId, $callback) {
            $support = app(SupportSessions::class)->enter($grantId, $staffUserId);

            return $callback($support);
        });
    }

    protected function setPermission(array $tenant, int $ownerId, string $role, string $permission, bool $allowed): void
    {
        $this->asUser($tenant, $ownerId, fn (User $owner) => app(RolePermissions::class)->set($role, $permission, $allowed, $owner));
    }

    protected function supportUserOf(array $tenant): ?object
    {
        return $this->fixture()->selectOne("select * from users where tenant_id = ? and role = 'support'", [$tenant['tenant_id']]);
    }
}

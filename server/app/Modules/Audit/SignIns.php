<?php

namespace App\Modules\Audit;

use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;

/**
 * Back-office sign-ins and failed sign-ins as audit events `sign_in` (AUD-1, Q-184), written on the
 * audit connection so they are kept whatever happens to the request. A failed sign-in names the user
 * when the email is one of the store's users, and otherwise keeps the email typed; never the
 * password. Staff sign-ins are logged by StaffSignIn (PRM-4).
 */
final class SignIns
{
    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly Audit $audit,
    ) {}

    public function signedIn(Login $event): void
    {
        $tenant = $this->transaction->current();
        if ($tenant === null || ! $event->user instanceof User || $event->user->role === 'support') {
            return;
        }

        $this->audit->outside('sign_in', 'user', (int) $event->user->id, context: $this->contextFor($tenant, $event->user));
    }

    public function failed(Failed $event): void
    {
        $tenant = $this->transaction->current();
        if ($tenant === null) {
            return;
        }

        if ($event->user instanceof User) {
            $this->audit->refused('sign_in', 'wrong password', 'user', (int) $event->user->id, context: $this->contextFor($tenant, $event->user));

            return;
        }

        $email = $event->credentials['email'] ?? null;
        $this->audit->refused('sign_in', 'unknown email', after: ['email' => is_string($email) ? mb_substr($email, 0, 254) : null], context: new TenantContext(tenantId: $tenant->tenantId, role: ''));
    }

    private function contextFor(TenantContext $tenant, User $user): TenantContext
    {
        return (new TenantContext(tenantId: $tenant->tenantId, role: ''))
            ->forUser((int) $user->id, (string) $user->role, (int) $user->legal_entity_id, (int) $user->branch_id);
    }
}

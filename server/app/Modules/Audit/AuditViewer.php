<?php

namespace App\Modules\Audit;

use App\Modules\Support\SupportAccess;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * A store's audit trail, for Netrex (AUD-1, PRM-4, Q-188). Not a tenant screen. An enabled staff
 * member reads it only while the store has an active support grant, and each reading is itself an
 * audit event `audit.view` naming the staff member.
 */
final class AuditViewer
{
    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly SupportAccess $support,
        private readonly Audit $audit,
    ) {}

    /**
     * Read inside the store's tenant transaction.
     *
     * @return list<object> newest first: occurred_at, who, staff, device, action, outcome, reason, subject_type, subject_id, before, after
     *
     * @throws AuthorizationException no such enabled staff member, or no active support grant
     */
    public function trail(string $staffEmail, int $limit = 200, ?string $action = null): array
    {
        $context = $this->transaction->current()
            ?? throw new MissingTenantContext('The audit trail is read inside a tenant transaction.');

        $staff = DB::selectOne('select id from staff_users where email = ? and disabled_at is null', [strtolower(trim($staffEmail))]);
        if ($staff === null) {
            throw new AuthorizationException("No enabled staff account has the email [{$staffEmail}].");
        }
        if ($this->support->activeGrant() === null) {
            throw new AuthorizationException('The store has no active support grant. Ask the owner for access first.');
        }

        $filter = $action === null || $action === '' ? '' : "where e.action like ? escape '\\'";
        $bindings = $filter === '' ? [] : [str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $action).'%'];
        $events = DB::select(
            "select e.id, e.occurred_at, e.action, e.outcome, e.reason, e.subject_type, e.subject_id, e.before::text as before, e.after::text as after,
                    coalesce(u.name, u.email) as who, s.name as staff, d.code as device
             from audit_events e
             left join users u on u.id = e.actor_user_id
             left join staff_users s on s.id = e.staff_user_id
             left join devices d on d.id = e.device_id
             {$filter} order by e.id desc limit ?",
            [...$bindings, $limit],
        );

        $this->audit->outside('audit.view', after: ['limit' => $limit, 'action' => $action], context: new TenantContext(
            tenantId: $context->tenantId, role: 'support', staffUserId: (int) $staff->id,
        ));

        return $events;
    }
}

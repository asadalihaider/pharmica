<?php

namespace App\Modules\Audit;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\RolePermissions;
use Illuminate\Support\Facades\DB;

/**
 * What the owner reads on the Audit log page (AUD-1, Q-184, Q-185): the latest events with who did
 * them, the closed windows and a re-check of the chain. Owner only.
 */
final class AuditViewer
{
    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly RolePermissions $permissions,
        private readonly AuditChain $chain,
    ) {}

    /** @return list<object> newest first: occurred_at, who, staff, action, outcome, subject, reason, before, after */
    public function events(User $by, int $limit = 300, ?string $action = null): array
    {
        $this->authorize($by);

        $where = $action === null || $action === '' ? '' : 'where e.action like ?';
        $bindings = $where === '' ? [] : [str_replace(['%', '_'], ['\%', '\_'], $action).'%'];

        return DB::select(
            "select e.id, e.occurred_at, e.action, e.outcome, e.reason, e.subject_type, e.subject_id, e.before::text as before, e.after::text as after,
                    coalesce(u.name, u.email) as who, s.name as staff, d.code as device
             from audit_events e
             left join users u on u.id = e.actor_user_id
             left join staff_users s on s.id = e.staff_user_id
             left join devices d on d.id = e.device_id
             {$where} order by e.id desc limit ?",
            [...$bindings, $limit],
        );
    }

    /** @return list<object> the closed windows, newest first */
    public function windows(User $by): array
    {
        $this->authorize($by);

        return $this->chain->windows();
    }

    /** @return string|null the first day whose window differs, or null when the chain holds */
    public function check(User $by): ?string
    {
        $this->authorize($by);

        return $this->chain->firstBroken();
    }

    private function authorize(User $by): void
    {
        if ($this->transaction->current() === null) {
            throw new MissingTenantContext('The audit log is read inside a tenant transaction.');
        }

        $this->permissions->authorizeOwner($by, 'audit.view', 'see the audit log');
    }
}

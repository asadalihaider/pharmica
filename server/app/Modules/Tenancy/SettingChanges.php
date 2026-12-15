<?php

namespace App\Modules\Tenancy;

use App\Modules\Audit\Audit;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\RolePermissions;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * What the owner's store settings share (TEN-2, AUD-1, Q-184): only the owner changes them, a
 * refusal is logged, and a change is an audit event `setting.<name>` with the old and new value. A
 * setting saved unchanged is not an event.
 */
final class SettingChanges
{
    public function __construct(
        private readonly RolePermissions $permissions,
        private readonly Audit $audit,
    ) {}

    /** @throws AuthorizationException the user is not the owner */
    public function authorize(User $by, string $setting): void
    {
        $this->permissions->authorizeOwner($by, 'setting.'.$setting, 'change the store settings');
    }

    public function changed(string $setting, string $column, mixed $before, mixed $after, string $subjectType = 'tenant', ?int $subjectId = null, ?User $by = null): void
    {
        if ($before === $after) {
            return;
        }

        $this->audit->record('setting.'.$setting, $subjectType, $subjectId ?? ($by === null ? null : (int) $by->tenant_id), [$column => $before], [$column => $after]);
    }
}

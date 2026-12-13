<?php

namespace App\Modules\Devices;

use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Read-only choices for the back-office devices screen (SYN-7; Q-112, Q-117), for the tenant in
 * context (row-level security limits every tenant table to it). On the screen an owner enrols into
 * any branch of the tenant and a manager only into their own branch; the devices:enrolment-code
 * operator command stays tenant-wide (Q-117).
 */
final class DeviceScreen
{
    /** Branch IDs whose devices the user sees and may enrol into. @return list<int>|null null: every branch */
    public function branchScope(User $user): ?array
    {
        return $user->role === 'owner' ? null : [(int) $user->branch_id];
    }

    public function mayEnrolInto(User $user, int $branchId): bool
    {
        $scope = $this->branchScope($user);

        return ($scope === null || in_array($branchId, $scope, true))
            && DB::selectOne('select 1 from branches where id = ?', [$branchId]) !== null;
    }

    /** @return array<int, string> branch id => code, the branches the user may enrol into */
    public function branches(User $user): array
    {
        $scope = $this->branchScope($user);

        return DB::table('branches')
            ->when($scope !== null, fn ($q) => $q->whereIn('id', $scope))
            ->orderBy('code')
            ->pluck('code', 'id')
            ->mapWithKeys(fn ($code, $id) => [(int) $id => (string) $code])
            ->all();
    }

    /** @return array<int, string> device id => code, the devices of the branch (to re-enrol, Q-023) */
    public function devices(User $user, ?int $branchId): array
    {
        if ($branchId === null || ! $this->mayEnrolInto($user, $branchId)) {
            return [];
        }

        return DB::table('devices')->where('branch_id', $branchId)->orderBy('code')
            ->pluck('code', 'id')
            ->mapWithKeys(fn ($code, $id) => [(int) $id => (string) $code])
            ->all();
    }
}

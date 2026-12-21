<?php

namespace App\Filament;

use App\Modules\Devices\DeviceScreen;
use App\Modules\Sync\LeaseWarnings;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;

/**
 * The banner at the top of every back-office page for the store's owners and managers: each
 * counter whose licence lease ends within 3 days, so someone syncs it before it stops selling
 * (SYN-4, REC-5; Q-191 item 2, Q-206). Store settings is the owner's alone, so the banner shows on
 * every page instead.
 */
final class LeaseNotice
{
    private const ROLES = ['owner', 'manager'];

    public function __construct(private readonly LeaseWarnings $leases, private readonly DeviceScreen $devices) {}

    public function render(): ?View
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! in_array($user->role, self::ROLES, true)) {
            return null;
        }

        // The same branches as the device screen: the owner every branch, a manager their own (Q-117).
        $counters = $this->leases->endingSoon($this->devices->branchScope($user));

        return $counters === [] ? null : view('filament.lease-notice', ['counters' => $counters]);
    }
}

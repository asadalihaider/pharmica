<?php

namespace App\Filament;

use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\StoreBilling;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;

/**
 * The banner at the top of every back-office page for the store's owners and managers while payment
 * is due, with the day the store becomes read-only, and once it is unpaid (PRM-6, Q-221).
 */
final class BillingNotice
{
    private const ROLES = ['owner', 'manager'];

    public function __construct(private readonly StoreBilling $billing) {}

    public function render(): ?View
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! in_array($user->role, self::ROLES, true)) {
            return null;
        }

        $notice = $this->billing->notice((int) $user->tenant_id);

        return $notice === null ? null : view('filament.billing-notice', [
            'unpaid' => $notice['state'] === 'unpaid',
            'readOnlyOn' => CarbonImmutable::parse($notice['read_only_on'])->format('j M Y'),
        ]);
    }
}

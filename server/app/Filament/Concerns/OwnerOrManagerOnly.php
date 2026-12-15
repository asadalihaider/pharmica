<?php

namespace App\Filament\Concerns;

use App\Modules\Stock\ReceivingAccess;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use BackedEnum;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Receiving screens are for users whose role has the resource's permission (STK-6, Q-093; PRM-1,
 * Q-186; by default owners and managers): everyone else is refused the pages themselves, not only
 * the menu. A resource lists the actions it allows in ACTIONS and may name its PERMISSION.
 */
trait OwnerOrManagerOnly
{
    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! ReceivingAccess::allows($user, static::permission())) {
            return Response::deny();
        }

        $action = match (true) {
            $action instanceof BackedEnum => (string) $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };

        return in_array($action, static::ACTIONS, true) ? Response::allow() : Response::deny();
    }

    /** The permission the resource needs; a resource may set PERMISSION (PRM-1, Q-186). */
    protected static function permission(): string
    {
        return defined(static::class.'::PERMISSION') ? constant(static::class.'::PERMISSION') : Permissions::STOCK_AND_PURCHASES;
    }
}

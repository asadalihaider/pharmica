<?php

namespace App\Filament\Concerns;

use App\Modules\Stock\ReceivingAccess;
use App\Modules\Tenancy\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Receiving screens are for owners and managers only (STK-6, Q-093): every other role is refused
 * the pages themselves, not only the menu. A resource lists the actions it allows in ACTIONS.
 */
trait OwnerOrManagerOnly
{
    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! ReceivingAccess::allows($user)) {
            return Response::deny();
        }

        $action = match (true) {
            $action instanceof BackedEnum => (string) $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };

        return in_array($action, static::ACTIONS, true) ? Response::allow() : Response::deny();
    }
}

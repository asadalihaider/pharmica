<?php

namespace App\Filament\Concerns;

use App\Modules\Tenancy\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * A resource whose actions are allowed per role (TEN-2; Q-110 to Q-114): ABILITIES maps each
 * allowed action to the roles that may take it; anything else is refused, the pages themselves and
 * not only the menu. The services behind the screens check the roles again.
 */
trait RoleAbilities
{
    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = Filament::auth()->user();

        $action = match (true) {
            $action instanceof BackedEnum => (string) $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };

        return $user instanceof User && in_array($user->role, static::ABILITIES[$action] ?? [], true)
            ? Response::allow()
            : Response::deny();
    }
}

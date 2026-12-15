<?php

namespace App\Filament\Concerns;

use App\Modules\Tenancy\Models\User;
use App\Modules\Users\RolePermissions;
use BackedEnum;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * A resource whose actions are allowed by permission (TEN-2; Q-110 to Q-114; PRM-1, Q-186):
 * ABILITIES maps each allowed action to the permission it needs, or to self::OWNER_ONLY; anything
 * else is refused, the pages themselves and not only the menu. The services behind the screens
 * check again.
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

        $needs = static::ABILITIES[$action] ?? null;
        if (! $user instanceof User || $needs === null || $user->isDisabled()) {
            return Response::deny();
        }

        $allowed = $needs === 'owner_only'
            ? $user->role === 'owner'
            : app(RolePermissions::class)->allows($user, $needs);

        return $allowed ? Response::allow() : Response::deny();
    }
}

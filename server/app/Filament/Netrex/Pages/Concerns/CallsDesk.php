<?php

namespace App\Filament\Netrex\Pages\Concerns;

use App\Modules\Support\Exceptions\OperatorRefused;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\NetrexDesk;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/** What the Netrex panel's screens share: the staff member, and NetrexDesk with its refusals shown. */
trait CallsDesk
{
    protected static function staffMember(): ?Staff
    {
        $staff = Filament::auth()->user();

        return $staff instanceof Staff ? $staff : null;
    }

    /** Hides what only a super admin does (Q-256); NetrexDesk refuses it whatever the screen shows. */
    protected static function isSuperAdmin(): bool
    {
        return self::staffMember()?->isSuperAdmin() ?? false;
    }

    /**
     * Calls the desk. A refusal or bad input is shown and the open form stays open.
     *
     * @template T
     *
     * @param  Closure(NetrexDesk, Staff): T  $work
     * @return T
     *
     * @throws Halt
     */
    protected function desk(Closure $work, ?string $done = null): mixed
    {
        try {
            $result = $work(app(NetrexDesk::class), self::staffMember());
        } catch (InvalidArgumentException|OperatorRefused|AuthorizationException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        }

        if ($done !== null) {
            // The table read its rows before the change: read them again, so the list shows it.
            if ($this instanceof HasTable) {
                $this->flushCachedTableRecords();
            }
            Notification::make()->success()->title($done)->send();
        }

        return $result;
    }

    protected static function time(?string $at): ?string
    {
        return $at === null ? null : Carbon::parse($at)->setTimezone('Asia/Karachi')->format('j M Y, g:i a');
    }
}

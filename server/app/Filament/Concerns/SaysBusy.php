<?php

namespace App\Filament\Concerns;

use App\Modules\Stock\LockTimeout;
use Filament\Notifications\Notification;
use Throwable;

/**
 * For back-office pages that post stock documents (STK-9, Q-196): when the stock rows stay locked
 * past the lock timeout, nothing is written and the page says "Busy, try again" instead of failing.
 */
trait SaysBusy
{
    /** Livewire's exception hook for this trait. */
    public function exceptionSaysBusy(Throwable $e, callable $stopPropagation): void
    {
        if (! LockTimeout::caused($e)) {
            return;
        }

        Notification::make()->danger()->title('Busy, try again')
            ->body('Another change to the same stock is in progress. Nothing was saved.')
            ->send();
        $stopPropagation();
    }
}

<?php

namespace App\Filament\Pages\Auth;

use App\Modules\Users\StorePasswords;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Timebox;

/** An owner locked out of the store asks for a link by email (PRM-1, Q-262). It never says whether the email exists. */
class ForgotPassword extends RequestPasswordReset
{
    public function request(): void
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $email = (string) $this->form->getState()['email'];
        app(Timebox::class)->call(fn () => app(StorePasswords::class)->sendLink($email), 300_000);

        Notification::make()->success()
            ->title('If that is an owner of this store, a link is on its way.')
            ->body('It works for '.StorePasswords::LINK_MINUTES.' minutes. Anyone else: ask the owner to set a new password for you.')
            ->persistent()
            ->send();

        $this->form->fill();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'For the store\'s owner. Anyone else: ask the owner to set a new password for you.';
    }
}

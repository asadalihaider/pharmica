<?php

namespace App\Filament\Pages\Auth;

use App\Modules\Support\StaffSignIn;
use App\Modules\Support\SupportSessions;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Facades\Filament;

/**
 * The store's login page (TEN-4). A store user signs in as Filament does. A Netrex staff member
 * signs in here too, with their own staff account, only while the owner's support grant is active
 * (PRM-4, Q-187); they then act as the store's support user.
 */
class Login extends FilamentLogin
{
    public function authenticate(): ?LoginResponse
    {
        $data = $this->form->getState();
        $signIn = app(StaffSignIn::class);

        if (! is_string($data['email'] ?? null) || ! $signIn->isStaffEmail($data['email'])) {
            return parent::authenticate();
        }

        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $staff = $signIn->attempt($data['email'], (string) ($data['password'] ?? ''));
        if ($staff === null) {
            $this->throwFailureValidationException();
        }

        Filament::auth()->login($staff['user']);
        session()->regenerate();
        session()->put(SupportSessions::SESSION_STAFF, $staff['staff_user_id']);
        session()->put(SupportSessions::SESSION_GRANT, $staff['grant_id']);

        return app(LoginResponse::class);
    }
}

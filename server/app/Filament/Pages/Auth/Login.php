<?php

namespace App\Filament\Pages\Auth;

use App\Modules\Support\StaffSignIn;
use App\Modules\Support\SupportSessions;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The store's login page (TEN-4). A store user signs in as Filament does. A Netrex staff member
 * signs in here too, with their own staff account and authenticator code, only while the owner's support grant
 * is active (PRM-4, Q-187, Q-263); they then act as the store's support user.
 */
class Login extends FilamentLogin
{
    /** Set once a staff member's password is right: the form then asks for their authenticator code. */
    #[Locked]
    public bool $askCode = false;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            TextInput::make('code')->label('Authenticator code')->helperText('The 6 digits in your authenticator app.')
                ->visible(fn () => $this->askCode)->required()->autocomplete('one-time-code')
                ->extraInputAttributes(['inputmode' => 'numeric'])->maxLength(6)->autofocus(),
            $this->getRememberFormComponent(),
        ]);
    }

    public function authenticate(): ?LoginResponse
    {
        $data = [...($this->data ?? []), ...$this->form->getState()];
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

        $staff = $signIn->attempt($data['email'], (string) ($data['password'] ?? ''), trim((string) ($data['code'] ?? '')));
        if ($staff === 'code_needed') {
            $this->askCode = true;

            return null;
        }
        if (! is_array($staff)) {
            match ($staff) {
                'wrong_code' => throw ValidationException::withMessages(['data.'.($this->askCode ? 'code' : 'email') => 'That code is not right. Wait for the next one and try again.']),
                'no_app_code' => throw ValidationException::withMessages(['data.email' => 'Set up your authenticator app on the Netrex panel first.']),
                default => $this->throwFailureValidationException(),
            };
        }

        Filament::auth()->login($staff['user']);
        session()->regenerate();
        session()->put(SupportSessions::SESSION_STAFF, $staff['staff_user_id']);
        session()->put(SupportSessions::SESSION_GRANT, $staff['grant_id']);

        return app(LoginResponse::class);
    }
}

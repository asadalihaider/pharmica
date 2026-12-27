<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Forms\PasswordInput;
use App\Filament\Resources\Users\UserResource;
use App\Modules\Users\Exceptions\UserRefused;
use App\Modules\Users\StorePasswords;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

/** Opened from the link in the owner's email: sets a new password (PRM-1, Q-262). */
class NewPassword extends ResetPassword
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            PasswordInput::make('password', 'New password')
                ->same('passwordConfirmation')
                ->validationMessages(['same' => 'The two new passwords are not the same.', 'min' => 'Use at least '.StorePasswords::MIN_LENGTH.' characters.']),
            $this->getPasswordConfirmationFormComponent()->label('New password again'),
        ]);
    }

    public function resetPassword(): ?PasswordResetResponse
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $password = (string) $this->form->getState()['password'];

        try {
            app(StorePasswords::class)->useLink((string) $this->token, $password);
        } catch (UserRefused $e) {
            throw ValidationException::withMessages(['password' => UserResource::refusal($e->reason)]);
        }

        Notification::make()->success()->title('Password changed. Sign in with the new one.')->send();

        return app(PasswordResetResponse::class);
    }
}

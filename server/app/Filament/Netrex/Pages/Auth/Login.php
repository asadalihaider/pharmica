<?php

namespace App\Filament\Netrex\Pages\Auth;

use App\Modules\Support\Models\Staff;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/** The Netrex panel's sign-in (PRM-4, Q-254): no "remember me", since every sign-in asks for the app code. */
class Login extends FilamentLogin
{
    /** A wrong code is logged like a wrong password (Q-263); an empty one is not an attempt. */
    public function authenticate(): ?LoginResponse
    {
        $staff = $this->isSubmittingMultiFactorChallenge() ? $this->getUserUndertakingMultiFactorAuthentication() : null;

        try {
            return parent::authenticate();
        } catch (ValidationException $e) {
            if ($staff instanceof Staff && filled($this->data['multiFactor']['app']['code'] ?? null)
                && array_filter(array_keys($e->errors()), fn (string $key) => str_starts_with($key, 'data.multiFactor')) !== []) {
                Log::warning('Netrex panel sign-in failed', ['staff_user_id' => $staff->id, 'email' => $staff->email, 'reason' => 'wrong authenticator code']);
            }

            throw $e;
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }
}

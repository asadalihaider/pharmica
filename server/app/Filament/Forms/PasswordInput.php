<?php

namespace App\Filament\Forms;

use App\Modules\Users\StorePasswords;
use Filament\Forms\Components\TextInput;

/** A field for a store user's new password (TEN-4, Q-261). */
final class PasswordInput
{
    public static function make(string $name = 'password', string $label = 'Password'): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->password()
            ->revealable()
            ->autocomplete('new-password')
            ->required()
            ->minLength(StorePasswords::MIN_LENGTH)
            ->maxLength(200)
            ->validationMessages(['min' => 'Use at least '.StorePasswords::MIN_LENGTH.' characters.'])
            ->helperText('At least '.StorePasswords::MIN_LENGTH.' characters.');
    }
}

<?php

namespace App\Filament\Netrex\Pages\Auth;

use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Schemas\Schema;

/** The Netrex panel's sign-in (PRM-4, Q-254): no "remember me", since every sign-in asks for the app code. */
class Login extends FilamentLogin
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }
}

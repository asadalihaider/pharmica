<?php

namespace App\Modules\Support\Models;

use App\Modules\Support\StaffAccounts;
use Carbon\CarbonImmutable;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Crypt;
use SensitiveParameter;

/**
 * A Netrex staff member signed in to the Netrex panel (PRM-4, Q-254; core-tables.md section 19f
 * `staff_users`). Belongs to no store. Read as the application role, which cannot write the table:
 * every change goes through StaffAccounts.
 *
 * @property int $id
 * @property string $email
 * @property string $name
 * @property string $role support or super_admin
 * @property ?string $app_code_secret encrypted
 * @property ?CarbonImmutable $disabled_at
 */
class Staff extends Authenticatable implements FilamentUser, HasAppAuthentication, HasName
{
    protected $table = 'staff_users';

    public $timestamps = false;

    protected $fillable = [];

    protected $hidden = ['password_hash', 'app_code_secret'];

    protected $authPasswordName = 'password_hash';

    /** No remember-me tokens: staff_users has no column for one. */
    protected $rememberTokenName = '';

    protected function casts(): array
    {
        return ['id' => 'integer', 'disabled_at' => 'immutable_datetime'];
    }

    /** Never written here; Laravel would otherwise try to re-hash the password at sign-in. */
    public function save(array $options = []): bool
    {
        return false;
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'netrex' && ! $this->isDisabled();
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_code_secret === null ? null : Crypt::decryptString($this->app_code_secret);
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        app(StaffAccounts::class)->saveAppCode($this->id, $secret);
        $this->refresh();
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }
}

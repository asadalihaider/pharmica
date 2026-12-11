<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A back-office user of one tenant (Q-029). branch_id is the home branch.
 * The application role can only read users; user management comes with PRM.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $legal_entity_id
 * @property int $branch_id
 * @property string $email
 * @property string $role
 */
class User extends Authenticatable implements FilamentUser, HasName
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [];

    protected $hidden = ['password_hash'];

    protected $authPasswordName = 'password_hash';

    /** No remember-me tokens: users has no column for one. */
    protected $rememberTokenName = '';

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'tenant_id' => 'integer',
            'legal_entity_id' => 'integer',
            'branch_id' => 'integer',
        ];
    }

    /** Only users visible under this tenant's row-level security reach this point (TEN-4). */
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    public function getFilamentName(): string
    {
        return $this->email;
    }
}

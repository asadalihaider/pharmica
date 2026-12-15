<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Support\SupportSessions;
use App\Modules\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A back-office user of one tenant (Q-029). branch_id is the home branch.
 * Owners create users and change roles, owners and managers set cashier and QP PINs
 * (App\Modules\Users\UserAdmin, Q-111). A disabled user cannot log in (Q-111) and an open
 * session of theirs ends at its next request (TenantWebContext, Q-119).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $legal_entity_id
 * @property int $branch_id
 * @property string $email
 * @property string $role
 * @property ?string $pin_hash
 * @property ?string $name display name, set by the user from the POS (PRM-1, Q-131)
 * @property ?CarbonImmutable $disabled_at
 */
class User extends Authenticatable implements FilamentUser, HasName
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [];

    protected $hidden = ['password_hash', 'pin_hash', 'photo'];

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
            'disabled_at' => 'immutable_datetime',
        ];
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Only users visible under this tenant's row-level security reach this point (TEN-4); a
     * disabled user is refused at login (Q-111).
     */
    /** The support user only through a staff member's session under a grant (PRM-4, Q-187). */
    public function canAccessPanel(Panel $panel): bool
    {
        if ($this->role === 'support') {
            return session()->has(SupportSessions::SESSION_GRANT);
        }

        return ! $this->isDisabled();
    }

    public function getFilamentName(): string
    {
        return $this->email;
    }
}

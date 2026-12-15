<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The store's tax profile (D10, STK-3; core-tables.md tenants.tax_profile; Q-094, Q-110), set by
 * the owner on the store screen, inside the back-office request's tenant transaction. It applies
 * to invoices posted afterwards; each supplier invoice keeps the profile it posted under.
 */
final class TaxProfiles
{
    public const PROFILES = ['unregistered', 'registered'];

    public function __construct(private readonly TenantTransaction $transaction) {}

    public function current(User $by): string
    {
        $this->authorize($by);

        return (string) DB::selectOne('select tax_profile from tenants where id = ?', [(int) $by->tenant_id])->tax_profile;
    }

    /**
     * @throws AuthorizationException the user is not the owner
     * @throws InvalidArgumentException not a profile
     */
    public function set(string $profile, User $by): void
    {
        $this->authorize($by);

        if (! in_array($profile, self::PROFILES, true)) {
            throw new InvalidArgumentException("Unknown tax profile [{$profile}].");
        }

        // Row-level security limits the update to the tenant in context.
        $after = $profile;
        $before = (string) DB::selectOne('select tax_profile from tenants where id = ?', [(int) $by->tenant_id])->tax_profile;
        DB::update('update tenants set tax_profile = ? where id = ?', [$after, (int) $by->tenant_id]);
        app(SettingChanges::class)->changed('tax_profile', 'tax_profile', $before, $after, by: $by);
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'tax_profile');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

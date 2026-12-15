<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The store's name (Q-146; tenants.name), set by tenants:create and changed by the owner on the
 * store screen inside the back-office request's tenant transaction. Devices get it as
 * `store_name` in every /sync/state response and show it on the top bar and the lock screen.
 */
final class StoreName
{
    public const MAX_LENGTH = 120;

    public function __construct(private readonly TenantTransaction $transaction) {}

    public function current(User $by): string
    {
        $this->authorize($by);

        return (string) DB::selectOne('select name from tenants where id = ?', [(int) $by->tenant_id])->name;
    }

    /**
     * @throws AuthorizationException the user is not the owner
     * @throws InvalidArgumentException an empty or too long name
     */
    public function set(string $name, User $by): void
    {
        $this->authorize($by);

        $after = self::checked($name);
        $before = (string) DB::selectOne('select name from tenants where id = ?', [(int) $by->tenant_id])->name;
        DB::update('update tenants set name = ? where id = ?', [$after, (int) $by->tenant_id]);
        app(SettingChanges::class)->changed('store_name', 'name', $before, $after, by: $by);
    }

    /** The name trimmed; refused when empty or longer than MAX_LENGTH characters. */
    public static function checked(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('The store name must not be empty.');
        }
        if (mb_strlen($name) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('The store name must be at most '.self::MAX_LENGTH.' characters.');
        }

        return $name;
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'store_name');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

<?php

namespace App\Modules\Users;

use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Audit\Audit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cashier PINs for unlocking the POS offline (SYN-7; core-tables.md users.pin_hash; Q-079). A PIN
 * is 4 to 6 ASCII digits, kept as typed (a leading 0 counts), stored only as an Argon2id PHC string
 * from password_hash. Devices get the hash through /sync/state `cashiers`, re-sent when the user
 * row changes (users.change_xid).
 */
final class CashierPins
{
    public function __construct(private readonly TenantTransaction $transaction) {}

    public static function valid(string $pin): bool
    {
        return preg_match('/\A[0-9]{4,6}\z/', $pin) === 1;
    }

    /**
     * Sets the PIN of the user with this email in the tenant.
     *
     * @throws InvalidArgumentException a PIN that is not 4 to 6 digits, no such user in the tenant, or a disabled user
     */
    public function set(int $tenantId, string $email, string $pin): void
    {
        if (! self::valid($pin)) {
            throw new InvalidArgumentException('A PIN is 4 to 6 digits.');
        }

        $hash = password_hash($pin, PASSWORD_ARGON2ID);

        $this->transaction->run(new TenantContext(tenantId: $tenantId, role: ''), function () use ($email, $hash): void {
            // Row-level security limits the update to this tenant's users. A disabled user never
            // has a PIN (Q-111).
            if (DB::update('update users set pin_hash = ? where email = ? and disabled_at is null', [$hash, $email]) !== 1) {
                throw new InvalidArgumentException(DB::selectOne('select 1 from users where email = ?', [$email]) === null
                    ? 'No user with that email in this tenant.'
                    : 'That user is disabled and cannot have a PIN.');
            }
            $user = DB::selectOne('select id from users where email = ?', [$email]);
            app(Audit::class)->record('user.pin', 'user', (int) $user->id, after: ['set_by' => 'operator']);
        });
    }
}

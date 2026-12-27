<?php

namespace App\Modules\Promotions;

use App\Modules\Audit\Audit;
use App\Modules\Promotions\Exceptions\PromoCodeRefused;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Permissions;
use App\Modules\Users\RolePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Promo codes kept by an owner or manager in the back office (PRM-2; Q-129, Q-150; core-tables.md
 * section 19). Runs inside the back-office request's tenant transaction; tenant, legal entity and
 * branch come from the acting user, and row-level security keeps every read and write to that
 * tenant. A code is upper case letters and digits, 1 to 20 of them, unique in the store; the percent
 * off is a whole 1 to 100; the cap is above 0 paisa; the dates are inclusive business dates, the
 * end not before the start. The code text never changes and a code is never deleted: it is
 * retired by setting it inactive. Every change re-sends the code to the counters (change_xid).
 */
final class PromoCodes
{
    /** The most a cap can be: far above any real bill, so more is a slip of the keyboard. */
    public const MAX_CAP_RUPEES = 100_000;

    public const CODE_PATTERN = '/\A[A-Z0-9]{1,20}\z/';

    public function __construct(private readonly TenantTransaction $transaction) {}

    public static function allows(?User $user): bool
    {
        return app(RolePermissions::class)->allows($user, Permissions::PROMO_CODES);
    }

    /** What a person typed as a code: trimmed and upper-cased, as the counter does (Q-150). */
    public static function normalise(string $typed): string
    {
        return strtoupper(trim($typed));
    }

    /**
     * @return int the new promo_codes.id
     *
     * @throws AuthorizationException not an owner or manager
     * @throws PromoCodeRefused
     */
    public function create(User $by, string $code, int $percentOff, int $capPaisa, string $validFrom, string $validTo, bool $active): int
    {
        $this->authorize($by);
        $code = self::normalise($code);

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new PromoCodeRefused('code', 'A code is 1 to 20 letters and digits, with no spaces.');
        }
        self::check($percentOff, $capPaisa, $validFrom, $validTo);
        if (DB::selectOne('select 1 from promo_codes where code = ?', [$code]) !== null) {
            throw new PromoCodeRefused('code', 'This store already has that code.');
        }

        try {
            // A savepoint, so a concurrent create of the same code leaves the request's transaction usable.
            $id = DB::transaction(fn (): int => (int) DB::selectOne(
                'insert into promo_codes (tenant_id, legal_entity_id, branch_id, code, percent_off, cap_paisa, valid_from, valid_to, active, created_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, now(), now()) returning id',
                [(int) $by->tenant_id, (int) $by->legal_entity_id, (int) $by->branch_id, $code, $percentOff, $capPaisa, $validFrom, $validTo, $active],
            )->id);
        } catch (UniqueConstraintViolationException) {
            throw new PromoCodeRefused('code', 'This store already has that code.');
        }

        app(Audit::class)->record('promo_code.create', 'promo_code', $id, after: [
            'code' => $code, 'percent_off' => $percentOff, 'cap_paisa' => $capPaisa,
            'valid_from' => $validFrom, 'valid_to' => $validTo, 'active' => $active,
        ]);

        return $id;
    }

    /**
     * Changes everything but the code.
     *
     * @throws AuthorizationException not an owner or manager
     * @throws PromoCodeRefused
     */
    public function update(User $by, int $id, int $percentOff, int $capPaisa, string $validFrom, string $validTo, bool $active): void
    {
        $this->authorize($by);
        self::check($percentOff, $capPaisa, $validFrom, $validTo);
        $before = DB::selectOne('select percent_off, cap_paisa, valid_from::text, valid_to::text, active from promo_codes where id = ?', [$id]);

        $changed = DB::update(
            'update promo_codes set percent_off = ?, cap_paisa = ?, valid_from = ?, valid_to = ?, active = ?, updated_at = now() where id = ?',
            [$percentOff, $capPaisa, $validFrom, $validTo, $active, $id],
        );

        if ($changed !== 1) {
            throw new PromoCodeRefused('id', 'No such promo code in this store.');
        }

        app(Audit::class)->record('promo_code.update', 'promo_code', $id, (array) $before, [
            'percent_off' => $percentOff, 'cap_paisa' => $capPaisa, 'valid_from' => $validFrom, 'valid_to' => $validTo, 'active' => $active,
        ]);
    }

    /** @throws PromoCodeRefused */
    private static function check(int $percentOff, int $capPaisa, string $validFrom, string $validTo): void
    {
        if ($percentOff < 1 || $percentOff > 100) {
            throw new PromoCodeRefused('percent_off', 'The percent off is a whole number from 1 to 100.');
        }
        if ($capPaisa < 1) {
            throw new PromoCodeRefused('cap_paisa', 'The cap must be above Rs 0.');
        }
        if ($capPaisa > self::MAX_CAP_RUPEES * 100) {
            throw new PromoCodeRefused('cap_paisa', 'The cap can be at most Rs 100,000.');
        }
        foreach (['valid_from' => $validFrom, 'valid_to' => $validTo] as $field => $date) {
            if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                throw new PromoCodeRefused($field, 'Enter a date.');
            }
        }
        if ($validTo < $validFrom) {
            throw new PromoCodeRefused('valid_to', 'The last day cannot be before the first day.');
        }
    }

    /** @throws AuthorizationException */
    private function authorize(User $by): void
    {
        if ($this->transaction->current() === null) {
            throw new MissingTenantContext('Promo code changes run inside a tenant transaction.');
        }

        app(RolePermissions::class)->authorize($by, Permissions::PROMO_CODES, 'change promo codes');
    }
}

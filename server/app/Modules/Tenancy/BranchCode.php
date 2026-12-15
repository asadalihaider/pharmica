<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The store's branch code, the first part of every receipt number (SYN-3, Q-164; core-tables.md
 * branches.code): 1 to 6 capital letters or digits, renamed by the owner on the store screen
 * inside the back-office request's tenant transaction. Counters take it in every /sync/state
 * response and use it for receipts made after that; earlier receipts keep their numbers. A store
 * with more than one branch is refused (multi-branch is deferred).
 */
final class BranchCode
{
    public const PATTERN = '/^[A-Z0-9]{1,6}$/';

    public function __construct(private readonly TenantTransaction $transaction) {}

    /** The code, or null when the store has more than one branch (then it is not edited here). */
    public function current(User $by): ?string
    {
        $this->authorize($by);
        $branches = $this->branches($by);

        return count($branches) === 1 ? (string) $branches[0]->code : null;
    }

    /**
     * Saves the code in capitals.
     *
     * @throws AuthorizationException the user is not the owner
     * @throws InvalidArgumentException not 1 to 6 letters or digits, or the store has several branches
     */
    public function set(string $code, User $by): void
    {
        $branch = $this->branch($by);
        $code = strtoupper(trim($code));

        if (preg_match(self::PATTERN, $code) !== 1) {
            throw new InvalidArgumentException("The branch code [{$code}] is not 1 to 6 letters or digits.");
        }

        DB::update('update branches set code = ? where tenant_id = ? and id = ?', [$code, (int) $by->tenant_id, (int) $branch->id]);
        app(SettingChanges::class)->changed('branch_code', 'code', (string) $branch->code, $code, 'branch', (int) $branch->id);
    }

    private function branch(User $by): object
    {
        $this->authorize($by);
        $branches = $this->branches($by);
        if (count($branches) !== 1) {
            throw new InvalidArgumentException('The branch code is set on the store screen only for a store with one branch.');
        }

        return $branches[0];
    }

    /** @return list<object> */
    private function branches(User $by): array
    {
        return DB::select('select id, code from branches where tenant_id = ? order by id', [(int) $by->tenant_id]);
    }

    private function authorize(User $by): void
    {
        app(SettingChanges::class)->authorize($by, 'branch_code');

        $current = $this->transaction->current();
        if ($current === null) {
            throw new MissingTenantContext('Store settings change inside a tenant transaction.');
        }
        if ($current->tenantId !== (int) $by->tenant_id) {
            throw new TenantMismatch;
        }
    }
}

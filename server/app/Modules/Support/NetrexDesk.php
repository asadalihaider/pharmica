<?php

namespace App\Modules\Support;

use App\Modules\Audit\AuditViewer;
use App\Modules\Catalog\Classification;
use App\Modules\Catalog\Data\ClassificationResult;
use App\Modules\Catalog\Exceptions\WorksheetRefused;
use App\Modules\Catalog\Linking;
use App\Modules\Stock\CatalogImport;
use App\Modules\Stock\Data\CatalogImportResult;
use App\Modules\Support\Exceptions\OperatorRefused;
use App\Modules\Support\Models\Staff;
use App\Modules\Tenancy\StoreBilling;
use App\Modules\Tenancy\StoreOperations;
use App\Modules\Tenancy\StoreProvisioning;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantHosts;
use App\Modules\Tenancy\TenantTransaction;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * What Netrex staff do in the Netrex panel (PRM-4, AUD-1; Q-253, Q-255, Q-256; core-tables.md
 * section 19f "The Netrex panel"). The panel's screens call only this class.
 *
 * Each method checks the staff member's row again (enabled, and a super admin where the contract
 * says so) through OperatorStaff, then calls the service the matching operator command uses, so
 * both leave the same audit event. Every method throws OperatorRefused when the check fails, and
 * InvalidArgumentException for bad input. It gives no store data beyond the store's account
 * details; the audit trail is read only under the store's active support grant.
 */
final class NetrexDesk
{
    public function __construct(
        private readonly OperatorStaff $operator,
        private readonly StoreOperations $storeOperations,
        private readonly StaffAccounts $accounts,
        private readonly Linking $linking,
        private readonly Classification $classification,
        private readonly CatalogImport $catalog,
        private readonly AuditViewer $viewer,
        private readonly TenantHosts $hosts,
        private readonly TenantTransaction $transaction,
        private readonly SupportAccess $support,
        private readonly StoreBilling $billing,
        private readonly NetrexDashboard $dashboard,
    ) {}

    /**
     * The super admin's figures across stores (Q-257): see NetrexDashboard.
     *
     * @return array{stores: array<string, int>, payments: list<array<string, mixed>>, counters: array<string, int>, catalog: array<string, int>, attention: list<string>}
     */
    public function dashboard(Staff $by): array
    {
        return $this->as($by, 'dashboard', fn (): array => $this->dashboard->figures($this->storeRows()), superAdmin: true, log: false);
    }

    // Stores.

    /**
     * Every store's account details, by slug.
     *
     * @return list<array{slug: string, name: string, paid_through_date: ?string, billing: 'paid'|'due'|'unpaid', activity_summary: string, support_until: ?string, support_changes: bool}>
     */
    public function stores(Staff $by): array
    {
        return $this->as($by, 'stores', fn (): array => $this->storeRows(), log: false);
    }

    /** @return list<array<string, mixed>> stores() */
    private function storeRows(): array
    {
        return array_map(
            fn (object $t): array => $this->transaction->run(new TenantContext(tenantId: (int) $t->id, role: ''), function () use ($t): array {
                $grant = $this->support->activeGrant();

                return [
                    'slug' => $t->slug,
                    'name' => $t->name,
                    'paid_through_date' => $t->paid_through_date,
                    'billing' => $this->billing->notice((int) $t->id)['state'] ?? 'paid',
                    'activity_summary' => $t->activity_summary,
                    'support_until' => $grant?->ends_at,
                    'support_changes' => (bool) $grant?->allow_changes,
                ];
            }),
            // The owner role sees every tenants row, and only that table's (policy slug_lookup).
            DB::connection(StoreProvisioning::CONNECTION)->select('select id, slug, name, paid_through_date, activity_summary from tenants order by slug'),
        );
    }

    public function createStore(Staff $by, string $slug, string $branchCode, string $ownerEmail, string $password, ?string $name): int
    {
        return $this->as($by, 'tenant_create', fn (): int => $this->storeOperations->create($slug, $branchCode, $ownerEmail, $password, $name), superAdmin: true);
    }

    public function setPaidThrough(Staff $by, string $slug, string $date): void
    {
        $this->as($by, 'paid_through', fn () => $this->storeOperations->setPaidThrough($slug, $date), $this->storeId($slug), superAdmin: true);
    }

    public function setActivitySummary(Staff $by, string $slug, string $frequency): void
    {
        $this->as($by, 'activity_summary', fn () => $this->storeOperations->setActivitySummary($slug, $frequency), $this->storeId($slug), superAdmin: true);
    }

    /**
     * The store's audit trail (Q-188), newest first; the reading is an `audit.view` event.
     *
     * @return list<object>
     *
     * @throws AuthorizationException the store has no active support grant
     */
    public function trail(Staff $by, string $slug, ?string $action = null, int $limit = 200): array
    {
        $storeId = $this->storeId($slug);

        return $this->as($by, 'audit_trail', fn (): array => $this->transaction->run(
            new TenantContext(tenantId: $storeId, role: ''),
            fn (): array => $this->viewer->trail($by->email, $limit, $action),
        ), $storeId);
    }

    // Staff accounts.

    /** @return list<object> StaffAccounts::list() */
    public function staff(Staff $by): array
    {
        return $this->as($by, 'staff_list', fn (): array => $this->accounts->list(), superAdmin: true, log: false);
    }

    public function createStaff(Staff $by, string $email, string $name, string $role, string $password): int
    {
        return $this->as($by, 'staff_create', fn (): int => $this->accounts->create($email, $name, $role, $password), superAdmin: true, about: ['email' => $email, 'role' => $role]);
    }

    public function disableStaff(Staff $by, string $email): void
    {
        $this->as($by, 'staff_disable', function () use ($by, $email): void {
            if (strtolower(trim($email)) === $by->email) {
                throw new InvalidArgumentException('You cannot disable your own account.');
            }
            $this->accounts->disable($email);
        }, superAdmin: true, about: ['email' => $email]);
    }

    public function resetCode(Staff $by, string $email): void
    {
        $this->as($by, 'staff_reset_code', fn () => $this->accounts->resetAppCode($email), superAdmin: true, about: ['email' => $email]);
    }

    // The global catalog.

    /** @return list<object> Linking::queue() */
    public function queue(Staff $by): array
    {
        return $this->as($by, 'catalog_queue', fn (): array => $this->linking->queue(), log: false);
    }

    /** @return array<int, string> */
    public function searchConcepts(Staff $by, string $text): array
    {
        return $this->as($by, 'concepts_search', fn (): array => $this->linking->searchConcepts($text), log: false);
    }

    /** @return array<int, string> */
    public function searchProducts(Staff $by, string $text): array
    {
        return $this->as($by, 'products_search', fn (): array => $this->linking->searchProducts($text), log: false);
    }

    /** @return list<object> Linking::unlinked() */
    public function unlinked(Staff $by, string $slug): array
    {
        $storeId = $this->storeId($slug);

        return $this->as($by, 'catalog_unlinked', fn (): array => $this->linking->unlinked($storeId), $storeId);
    }

    public function createConcept(Staff $by, string $ingredients, string $strength, string $form): int
    {
        return $this->as($by, 'concepts_create', fn (): int => $this->linking->createConcept($ingredients, $strength, $form));
    }

    public function link(Staff $by, int $productId, int $conceptId): void
    {
        $this->as($by, 'catalog_link', fn () => $this->linking->link($productId, $conceptId, $by->id));
    }

    public function linkProvisional(Staff $by, int $rowId, int $productId): void
    {
        $this->as($by, 'catalog_link_provisional', fn () => $this->linking->linkProvisional($rowId, $productId, $by->id));
    }

    public function importCatalog(Staff $by, string $csv): CatalogImportResult
    {
        return $this->as($by, 'catalog_import', fn (): CatalogImportResult => $this->catalog->import($csv), superAdmin: true);
    }

    /** @return array<string, string> code => code */
    public function ruleVersions(Staff $by): array
    {
        return $this->as($by, 'rule_versions', function (): array {
            $codes = array_column(DB::select('select code from rule_versions order by id'), 'code');

            return array_combine($codes, $codes);
        }, superAdmin: true, log: false);
    }

    /** @return array{csv: string, concepts: int} */
    public function worksheet(Staff $by, string $ruleVersion, bool $all): array
    {
        return $this->as($by, 'concepts_worksheet', fn (): array => $this->classification->worksheet($ruleVersion, $all), superAdmin: true);
    }

    /** @throws WorksheetRefused a bad row: nothing is imported */
    public function classify(Staff $by, string $csv, string $verifiedBy, string $verifiedOn): ClassificationResult
    {
        return $this->as($by, 'concepts_classify', fn (): ClassificationResult => $this->classification->import($csv, $verifiedBy, $verifiedOn, $by->id), superAdmin: true);
    }

    /**
     * Runs one action as the staff member, recording them on every audit event it writes. An action
     * on no store has no trail, so it is noted in the application log, as commands are.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  int|null  $storeId  the store acted on: a refusal is logged in its trail
     * @param  array<string, string>  $about  who or what it was done to, for the application log
     * @return T
     *
     * @throws OperatorRefused
     */
    private function as(Staff $by, string $action, Closure $work, ?int $storeId = null, bool $superAdmin = false, bool $log = true, array $about = []): mixed
    {
        $this->operator->beginPanel($by->id, $action, $storeId, $superAdmin);

        try {
            $result = $work();
        } finally {
            $this->operator->end();
        }

        if ($log && $storeId === null) {
            Log::info("Netrex panel {$action}", ['staff_user_id' => $by->id] + $about);
        }

        return $result;
    }

    private function storeId(string $slug): int
    {
        return $this->hosts->tenantIdForSlug($slug) ?? throw new InvalidArgumentException("No store has the slug [{$slug}].");
    }
}

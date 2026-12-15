<?php

namespace Tests\Support;

use App\Modules\Reconciliation\Reconciliation;
use App\Modules\Reports\BusinessDays;
use App\Modules\Reports\Reports;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Support\Str;

/**
 * Slice 14 helpers (ACC-1, ACC-2, ACC-5; Q-181 to Q-183). Uses CostingFixtures (asUser) and
 * SalesFixtures (device documents).
 */
trait ReportFixtures
{
    /** Runs the nightly day closing for the tenant as of $today (Asia/Karachi). */
    protected function closeDays(array $tenant, string $today): array
    {
        return app(TenantTransaction::class)->run(
            new TenantContext(tenantId: $tenant['tenant_id'], role: ''),
            fn () => app(BusinessDays::class)->closeDue($today),
        );
    }

    /** The tenant's business_days rows, oldest first. */
    protected function closedDays(array $tenant): array
    {
        return array_map(fn ($r) => [
            'business_date' => (string) $r->business_date,
            'closed_by' => $r->closed_by,
            // jsonb keeps its own key order: compare fields, not order.
            'open_shifts' => array_map(fn (array $o) => ['device_id' => $o['device_id'], 'shift_id' => $o['shift_id']], json_decode($r->open_shifts, true)),
        ], $this->fixture()->select('select * from business_days where tenant_id = ? order by business_date', [$tenant['tenant_id']]));
    }

    /** Runs reconciliation for the tenant (nightly) and returns its differences as [check, subject]. */
    protected function reconcile(array $tenant): array
    {
        app(TenantTransaction::class)->run(
            new TenantContext(tenantId: $tenant['tenant_id'], role: ''),
            fn () => app(Reconciliation::class)->run('nightly'),
        );

        return $this->differences($tenant);
    }

    /** The differences of the tenant's latest run, as [check, subject, expected, found]. */
    protected function differences(array $tenant): array
    {
        return array_map(fn ($d) => [$d->check_name, $d->subject, $d->expected, $d->found], $this->fixture()->select(
            'select d.* from reconciliation_differences d
             where d.run_id = (select max(id) from reconciliation_runs where tenant_id = ?) order by d.id',
            [$tenant['tenant_id']],
        ));
    }

    /** @return list<string> the checks with at least one difference in the tenant's latest run */
    protected function checksWithDifferences(array $tenant): array
    {
        return array_values(array_unique(array_column($this->differences($tenant), 0)));
    }

    /** Calls the Reports service as the user. */
    protected function report(array $tenant, int $userId, string $method, mixed ...$arguments): mixed
    {
        return $this->asUser($tenant, $userId, fn (User $user) => app(Reports::class)->{$method}(...$arguments, user: $user));
    }

    /** An envelope that places a document in a shift on a business date. */
    protected function inShift(string $shiftId, string $businessDate, string $occurredAt = '14:00:00'): array
    {
        return ['shift_id' => $shiftId, 'business_date' => $businessDate, 'occurred_at' => "{$businessDate}T{$occurredAt}+05:00"];
    }

    protected function newShift(): string
    {
        return (string) Str::uuid7();
    }

    /** Sends a device document and asserts it was accepted. */
    protected function push(array $device, array $document): array
    {
        $this->sendSale($device, $document)->assertOk();

        return $document;
    }
}

<?php

namespace App\Modules\Tenancy;

use App\Modules\Audit\Audit;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * What Netrex changes on a store, each with its audit event in the store's trail (PRM-4, AUD-1;
 * Q-188, Q-193, Q-255). Used by the operator commands and the Netrex panel, so both write the same
 * event. The caller has begun OperatorStaff, which names the staff member on the event. Runs as
 * the owner role: the application role cannot make these changes.
 */
final class StoreOperations
{
    public const FREQUENCIES = ['off', 'daily', 'weekly'];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly StoreProvisioning $stores,
        private readonly TenantHosts $hosts,
        private readonly Audit $audit,
    ) {}

    /** @throws InvalidArgumentException */
    public function create(string $slug, string $branchCode, string $ownerEmail, string $password, ?string $name = null): int
    {
        $tenantId = $this->stores->createTenant($slug, $branchCode, $ownerEmail, $password, $name);
        $this->audit->outside('netrex.tenant_create', 'tenant', $tenantId, after: ['slug' => $slug, 'branch_code' => $branchCode, 'owner_email' => $ownerEmail], context: self::trailOf($tenantId));

        return $tenantId;
    }

    /** @throws InvalidArgumentException */
    public function setPaidThrough(string $slug, string $date): void
    {
        $this->stores->setPaidThrough($slug, $date);
        $tenantId = $this->tenantId($slug);
        $this->audit->outside('netrex.paid_through', 'tenant', $tenantId, after: ['paid_through_date' => $date], context: self::trailOf($tenantId));
    }

    /** @throws InvalidArgumentException */
    public function setActivitySummary(string $slug, string $frequency): void
    {
        if (! in_array($frequency, self::FREQUENCIES, true)) {
            throw new InvalidArgumentException("[{$frequency}] is not off, daily or weekly.");
        }
        $tenantId = $this->tenantId($slug);

        $db = $this->db->connection(StoreProvisioning::CONNECTION);
        $before = $db->transaction(function () use ($db, $tenantId, $frequency): string {
            $db->select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]); // tenants has forced RLS
            $before = (string) $db->selectOne('select activity_summary from tenants where id = ?', [$tenantId])->activity_summary;
            $db->update('update tenants set activity_summary = ? where id = ?', [$frequency, $tenantId]);

            return $before;
        });
        $this->audit->outside('netrex.activity_summary', after: ['activity_summary' => $frequency, 'was' => $before], context: self::trailOf($tenantId));
    }

    /** @throws InvalidArgumentException no such store */
    private function tenantId(string $slug): int
    {
        return $this->hosts->tenantIdForSlug($slug) ?? throw new InvalidArgumentException("No store has the slug [{$slug}].");
    }

    private static function trailOf(int $tenantId): TenantContext
    {
        return new TenantContext(tenantId: $tenantId, role: '');
    }
}

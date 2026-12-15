<?php

namespace App\Modules\Audit\Console;

use App\Modules\Audit\AuditViewer;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantHosts;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Lists a store's audit trail for a Netrex staff member (AUD-1, PRM-4, Q-188), only while the store
 * has an active support grant. The reading is itself logged.
 */
final class AuditTrail extends Command
{
    protected $signature = 'audit:trail
        {--tenant= : The store\'s slug}
        {--staff= : The Netrex staff member\'s email}
        {--action= : Only actions starting with this}
        {--limit=200 : How many events, newest first}';

    protected $description = "List a store's audit trail under its support grant";

    public function handle(TenantHosts $hosts, TenantTransaction $transaction, AuditViewer $viewer): int
    {
        $tenantId = $hosts->tenantIdForSlug((string) $this->option('tenant'));
        if ($tenantId === null) {
            $this->error('No store has the slug ['.$this->option('tenant').'].');

            return self::FAILURE;
        }

        try {
            $events = $transaction->run(
                new TenantContext(tenantId: $tenantId, role: ''),
                fn () => $viewer->trail((string) $this->option('staff'), max(1, min(5000, (int) $this->option('limit'))), $this->option('action')),
            );
        } catch (AuthorizationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['When (Karachi)', 'Who', 'Netrex', 'Action', 'Outcome', 'Reason', 'On', 'Before', 'After'], array_map(fn (object $e) => [
            Carbon::parse($e->occurred_at)->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'),
            $e->who ?? ($e->device === null ? '' : "counter {$e->device}"),
            $e->staff ?? '',
            $e->action,
            $e->outcome,
            $e->reason ?? '',
            $e->subject_type === null ? '' : "{$e->subject_type} {$e->subject_id}",
            $e->before ?? '',
            $e->after ?? '',
        ], $events));

        return self::SUCCESS;
    }
}

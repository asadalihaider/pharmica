<?php

namespace App\Modules\Audit;

use App\Modules\Support\OperatorStaff;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The audit log (AUD-1, Q-184; core-tables.md section 19f `audit_events`).
 *
 * record() writes a `done` event in the command's own transaction, so it commits or rolls back
 * with the command. refused() and outside() write on a second connection in a transaction of their
 * own, so the event is kept even when the command rolls back or runs read-only (a refusal, a
 * support page view). The actor, tenant, branch and staff member come from the tenant context,
 * never from request data (TEN-3). Never pass a password or PIN in before, after or reason.
 */
final class Audit
{
    /** The second connection: the same application role, its own transaction. */
    public const CONNECTION = 'pgsql_audit';

    public function __construct(private readonly TenantTransaction $transaction) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        string $action,
        ?string $subjectType = null,
        int|string|null $subjectId = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        ?int $actorUserId = null,
    ): void {
        $context = $this->context();
        $this->insert(DB::connection(), $context, $action, 'done', $reason, $subjectType, $subjectId, $before, $after, $actorUserId);
    }

    /**
     * A refusal, kept even when the command's transaction rolls back. $context defaults to the
     * open tenant transaction's; pass one for an event outside it (a failed sign-in).
     *
     * @param  array<string, mixed>|null  $after
     */
    public function refused(
        string $action,
        string $reason,
        ?string $subjectType = null,
        int|string|null $subjectId = null,
        ?array $after = null,
        ?int $actorUserId = null,
        ?TenantContext $context = null,
    ): void {
        $this->onSide($context ?? $this->context(), $action, 'refused', $reason, $subjectType, $subjectId, null, $after, $actorUserId);
    }

    /**
     * A `done` event written on the second connection: for what must be logged whatever happens
     * to the request's transaction (a support page view under a read-only grant, a sign-in).
     *
     * @param  array<string, mixed>|null  $after
     */
    public function outside(
        string $action,
        ?string $subjectType = null,
        int|string|null $subjectId = null,
        ?array $after = null,
        ?int $actorUserId = null,
        ?TenantContext $context = null,
    ): void {
        $this->onSide($context ?? $this->context(), $action, 'done', null, $subjectType, $subjectId, null, $after, $actorUserId);
    }

    private function context(): TenantContext
    {
        return $this->transaction->current()
            ?? throw new MissingTenantContext('Audit events are written inside a tenant transaction.');
    }

    private function onSide(TenantContext $context, string $action, string $outcome, ?string $reason, ?string $subjectType, int|string|null $subjectId, ?array $before, ?array $after, ?int $actorUserId): void
    {
        $db = DB::connection(self::CONNECTION);
        $db->transaction(function () use ($db, $context, $action, $outcome, $reason, $subjectType, $subjectId, $before, $after, $actorUserId) {
            $db->select(
                "select set_config('app.tenant_id', ?, true), set_config('app.user_role', ?, true)",
                [(string) $context->tenantId, $context->role],
            );
            $this->insert($db, $context, $action, $outcome, $reason, $subjectType, $subjectId, $before, $after, $actorUserId);
        });
    }

    private function insert(Connection $db, TenantContext $context, string $action, string $outcome, ?string $reason, ?string $subjectType, int|string|null $subjectId, ?array $before, ?array $after, ?int $actorUserId): void
    {
        // An event with no user or device carries the tenant's first branch (TEN-3).
        $branch = $context->branchId === null
            ? $db->selectOne('select legal_entity_id, id from branches where tenant_id = ? order by id limit 1', [$context->tenantId])
            : (object) ['legal_entity_id' => $context->legalEntityId, 'id' => $context->branchId];

        // An operator command records its staff member and server login (Q-193, Q-197).
        $operator = app(OperatorStaff::class);

        $db->insert(
            'insert into audit_events (tenant_id, legal_entity_id, branch_id, actor_user_id, staff_user_id, device_id,
                action, outcome, reason, subject_type, subject_id, before, after, server_login)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?)',
            [
                $context->tenantId, $branch->legal_entity_id, $branch->id,
                $actorUserId ?? $context->userId, $context->staffUserId ?? $operator->staffUserId(), $context->deviceId,
                $action, $outcome, $reason, $subjectType, $subjectId === null ? null : (string) $subjectId,
                $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
                $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
                $operator->currentServerLogin(),
            ],
        );
    }
}

<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Throwable;

/**
 * Runs a request or job in one database transaction that starts with
 * SET LOCAL app.tenant_id and app.user_role (TEN-2). The settings end with the
 * transaction, so nothing carries over to the next request or job on the same
 * connection. Row-level security policies read them; without them, nothing is visible.
 */
final class TenantTransaction
{
    private ?TenantContext $current = null;

    public function __construct(private readonly DatabaseManager $db) {}

    public function current(): ?TenantContext
    {
        return $this->current;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @param  (Closure(T): bool)|null  $commitWhen  return false to roll back instead of committing
     * @return T
     */
    public function run(TenantContext $context, Closure $callback, ?Closure $commitWhen = null): mixed
    {
        $connection = $this->connection();

        if ($connection->transactionLevel() > 0) {
            // A sync job dispatched inside a request joins that request's transaction,
            // but only for the same tenant. Anything else would mix two tenants.
            if ($this->current !== null && $this->current->tenantId === $context->tenantId) {
                return $callback();
            }

            throw new LogicException('A tenant transaction cannot start inside another transaction.');
        }

        $previous = $this->current;
        $this->current = $context;

        try {
            $connection->beginTransaction();

            try {
                $this->apply($connection, $context);
                $result = $callback();
            } catch (Throwable $e) {
                $connection->rollBack();

                throw $e;
            }

            if ($commitWhen !== null && ! $commitWhen($result)) {
                $connection->rollBack();
            } else {
                $connection->commit();
            }

            return $result;
        } finally {
            $this->current = $previous;
        }
    }

    /**
     * Binds the authenticated back-office user to the open transaction and sets their role.
     * A user from another tenant is refused (the application wall; RLS already hides them).
     */
    public function bindUser(Authenticatable $user, ?int $staffUserId = null): void
    {
        if ($this->current === null) {
            return; // not inside a tenant transaction (for example, a test acting as a user)
        }

        if ((int) $user->tenant_id !== $this->current->tenantId) {
            throw new TenantMismatch;
        }

        $this->replace($this->current->forUser(
            (int) $user->getAuthIdentifier(),
            (string) $user->role,
            (int) $user->legal_entity_id,
            (int) $user->branch_id,
            $staffUserId,
        ));
    }

    /**
     * Makes the rest of the open transaction read-only, so PostgreSQL refuses any change (a
     * read-only support grant, PRM-4, Q-187). It cannot be undone inside the transaction.
     */
    public function makeReadOnly(): void
    {
        if ($this->current === null) {
            throw new MissingTenantContext('Only a tenant transaction can be made read-only.');
        }

        $this->connection()->statement('SET TRANSACTION READ ONLY');
    }

    public function bindDevice(int $deviceId, int $installEpoch, int $legalEntityId, int $branchId): void
    {
        if ($this->current === null) {
            throw new MissingTenantContext('A device can only be bound inside a tenant transaction.');
        }

        $this->replace($this->current->forDevice($deviceId, $installEpoch, $legalEntityId, $branchId));
    }

    private function replace(TenantContext $context): void
    {
        $this->current = $context;
        $this->apply($this->connection(), $context);
    }

    private function apply(Connection $connection, TenantContext $context): void
    {
        // set_config(..., true) is SET LOCAL: it lasts until the transaction ends.
        $connection->select(
            "select set_config('app.tenant_id', ?, true), set_config('app.user_role', ?, true)",
            [(string) $context->tenantId, $context->role],
        );
    }

    private function connection(): Connection
    {
        return $this->db->connection();
    }
}

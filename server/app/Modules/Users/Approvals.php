<?php

namespace App\Modules\Users;

use App\Modules\Audit\Audit;
use App\Modules\Tenancy\StoreBilling;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Users\Exceptions\ApprovalRefused;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Approvals given at the counter, online, by a user whose role has the permission, with their
 * own PIN (PRM-2, RET-2, RET-3; Q-162; sync-api.yaml POST /approvals; core-tables.md section 19b
 * `approvals`). The approver may be the user who started it; posting then flags SELF_APPROVAL.
 * Wrong PINs share the profile endpoint's limits per user and per device (SYN-7).
 */
final class Approvals
{
    public const ACTIONS = ['return_without_bill', 'void_bill', 'stock_override'];

    public function __construct(
        private readonly ProfileLimits $limits,
        private readonly RolePermissions $permissions,
        private readonly Audit $audit,
        private readonly StoreBilling $billing,
    ) {}

    /**
     * The request body (sync-api.yaml ApprovalRequest), or null when it is not exactly that.
     *
     * @return array{action: string, approver_user_id: int, pin: string, started_by_user_id: int}|null
     */
    public static function parse(string $body): ?array
    {
        try {
            $data = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($data) || array_is_list($data)) {
            return null;
        }

        $keys = array_keys($data);
        sort($keys);
        if ($keys !== ['action', 'approver_user_id', 'pin', 'started_by_user_id']) {
            return null;
        }

        if (! in_array($data['action'], self::ACTIONS, true)
            || ! is_int($data['approver_user_id']) || $data['approver_user_id'] < 1
            || ! is_int($data['started_by_user_id']) || $data['started_by_user_id'] < 1
            || ! is_string($data['pin']) || preg_match('/\A[0-9]{4,6}\z/', $data['pin']) !== 1) {
            return null;
        }

        return $data;
    }

    /**
     * Checks the approver's PIN and permission and records the approval.
     *
     * @param  array{action: string, approver_user_id: int, pin: string, started_by_user_id: int}  $request
     * @return string the approval ID
     *
     * @throws ApprovalRefused
     */
    public function grant(TenantContext $device, array $request): string
    {
        $approverId = $request['approver_user_id'];

        $audited = ['action' => $request['action'], 'started_by_user_id' => $request['started_by_user_id']];

        // An approval is for a new return or void: refused while the store is unpaid (PRM-6, Q-219).
        if ($this->billing->unpaid($device->tenantId)) {
            throw new ApprovalRefused(403, 'store_unpaid', 'This store is unpaid: new entries are blocked.');
        }

        if (! $this->limits->allows($device->tenantId, $approverId, (int) $device->deviceId)) {
            $this->audit->refused('approval', 'too_many_attempts', after: $audited);

            throw new ApprovalRefused(429, 'too_many_attempts', 'Too many wrong PINs. Wait a few minutes and try again.');
        }

        // Row-level security limits this to the device's tenant; the user must be of its branch.
        $user = DB::selectOne(
            'select role, pin_hash from users where id = ? and branch_id = ? and pin_hash is not null and disabled_at is null',
            [$approverId, $device->branchId],
        );

        if ($user === null || ! password_verify($request['pin'], (string) $user->pin_hash)) {
            $this->limits->wrongPin($device->tenantId, $approverId, (int) $device->deviceId);
            $this->audit->refused('approval', 'wrong_pin', after: $audited, actorUserId: $user === null ? null : (int) $approverId);

            throw new ApprovalRefused(403, 'wrong_pin', 'The PIN does not match.');
        }

        $this->limits->rightPin($device->tenantId, $approverId);

        if (! $this->permissions->roleAllows((string) $user->role, Permissions::FOR_ACTION[$request['action']])) {
            $this->audit->refused('approval', 'not_permitted', after: $audited, actorUserId: (int) $approverId);

            throw new ApprovalRefused(403, 'not_permitted', 'This user may not approve this.');
        }

        $id = (string) Str::uuid7();
        DB::insert(
            'insert into approvals (tenant_id, legal_entity_id, branch_id, id, action, device_id, approver_user_id, started_by_user_id, created_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, now())',
            [$device->tenantId, $device->legalEntityId, $device->branchId, $id, $request['action'], $device->deviceId, $approverId, $request['started_by_user_id']],
        );
        $this->audit->record('approval', 'approval', $id, after: $audited, actorUserId: (int) $approverId);

        return $id;
    }

    /**
     * At posting, a sale's stock override (STK-5, Q-198): whether $approvalId is a stock_override
     * approval from this device, unused or already used by this document. The first time, it is
     * marked used by the document, so one approval covers any lines of one sale and no other
     * document. Raises no flag itself: the caller flags the lines.
     *
     * @param  object  $row  the inbox row (device_id)
     */
    public function useStockOverride(Connection $db, object $row, string $approvalId, int $documentId): bool
    {
        if (! Str::isUuid($approvalId)) {
            return false;
        }

        $approval = $db->selectOne(
            'select id, action, device_id, used_by_document_id from approvals where id = ? for update',
            [$approvalId],
        );

        if ($approval === null || $approval->action !== 'stock_override' || (int) $approval->device_id !== (int) $row->device_id) {
            return false;
        }

        if ($approval->used_by_document_id === null) {
            $db->update('update approvals set used_by_document_id = ? where id = ?', [$documentId, $approval->id]);

            return true;
        }

        return (int) $approval->used_by_document_id === $documentId;
    }

    /**
     * At posting: the approval must exist for this action and this device and be unused; it is
     * then marked used by the document. Otherwise APPROVAL_MISSING. An approver who is the
     * document's cashier is SELF_APPROVAL (PRM-2, Q-162).
     *
     * @param  object  $row  the inbox row (device_id)
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    public function use(Connection $db, object $row, ?string $approvalId, string $action, int $cashierUserId, int $documentId, array &$flags): void
    {
        $approval = $approvalId === null ? null : $db->selectOne(
            'select id, action, device_id, approver_user_id, used_by_document_id from approvals where id = ? for update',
            [$approvalId],
        );

        if ($approval === null || $approval->action !== $action || (int) $approval->device_id !== (int) $row->device_id || $approval->used_by_document_id !== null) {
            $flags[] = [null, 'APPROVAL_MISSING', ['approval_id' => $approvalId]];

            return;
        }

        $db->update('update approvals set used_by_document_id = ? where id = ?', [$documentId, $approval->id]);

        if ((int) $approval->approver_user_id === $cashierUserId) {
            $flags[] = [null, 'SELF_APPROVAL', ['approver_user_id' => (int) $approval->approver_user_id]];
        }
    }
}

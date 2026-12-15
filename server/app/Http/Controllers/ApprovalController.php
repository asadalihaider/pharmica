<?php

namespace App\Http\Controllers;

use App\Modules\Sync\ServerMeta;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Approvals;
use App\Modules\Users\Exceptions\ApprovalRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/v1/approvals (sync-api.yaml requestApproval; PRM-2, RET-2, RET-3, SYN-7; Q-162). Device token. */
final class ApprovalController extends Controller
{
    public function __invoke(Request $request, Approvals $approvals, TenantTransaction $transaction): JsonResponse
    {
        $approval = Approvals::parse($request->getContent());

        if ($approval === null) {
            return self::error(400, 'bad_request', 'The body must be exactly action (return_without_bill or void_bill), approver_user_id, pin (4 to 6 digits) and started_by_user_id.');
        }

        try {
            $id = $approvals->grant($transaction->current(), $approval);
        } catch (ApprovalRefused $e) {
            return self::error($e->status, $e->error, $e->getMessage());
        }

        return new JsonResponse(ServerMeta::toArray() + ['approval_id' => $id, 'approver_user_id' => $approval['approver_user_id']], 201);
    }

    private static function error(int $status, string $error, string $message): JsonResponse
    {
        return new JsonResponse(ServerMeta::toArray() + ['error' => $error, 'message' => $message], $status);
    }
}

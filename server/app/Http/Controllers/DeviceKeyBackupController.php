<?php

namespace App\Http\Controllers;

use App\Modules\Devices\KeyBackups;
use App\Modules\Sync\ServerMeta;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/v1/devices/key-backup (sync-api.yaml backupDeviceKey; SYN-2, Q-048). Device token. */
final class DeviceKeyBackupController extends Controller
{
    public function __invoke(Request $request, KeyBackups $backups, TenantTransaction $transaction): JsonResponse
    {
        $sealedKey = KeyBackups::parse($request->getContent());

        if ($sealedKey === null) {
            return new JsonResponse(ServerMeta::toArray() + [
                'error' => 'bad_request',
                'message' => 'The body must be exactly a sealed_key: an 80-byte sealed box in base64url.',
            ], 400);
        }

        $backups->store($transaction->current(), $sealedKey);

        return new JsonResponse(ServerMeta::toArray());
    }
}

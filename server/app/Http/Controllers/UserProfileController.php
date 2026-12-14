<?php

namespace App\Http\Controllers;

use App\Modules\Sync\ServerMeta;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Exceptions\ProfileRefused;
use App\Modules\Users\OwnProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/v1/users/profile (sync-api.yaml updateOwnProfile; PRM-1, SYN-7, TEN-3). Device token. */
final class UserProfileController extends Controller
{
    public function __invoke(Request $request, OwnProfile $profiles, TenantTransaction $transaction): JsonResponse
    {
        $profile = OwnProfile::parse($request->getContent());

        if ($profile === null) {
            return self::error(400, 'bad_request', 'The body must be exactly user_id, pin (4 to 6 digits), name and photo (base64url or null).');
        }

        try {
            $cashier = $profiles->update($transaction->current(), $profile);
        } catch (ProfileRefused $e) {
            return self::error($e->status, $e->error, $e->getMessage());
        }

        return new JsonResponse(ServerMeta::toArray() + ['cashier' => $cashier]);
    }

    private static function error(int $status, string $error, string $message): JsonResponse
    {
        return new JsonResponse(ServerMeta::toArray() + ['error' => $error, 'message' => $message], $status);
    }
}

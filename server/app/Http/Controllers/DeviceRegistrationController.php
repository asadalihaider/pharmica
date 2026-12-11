<?php

namespace App\Http\Controllers;

use App\Modules\Devices\Exceptions\EnrolmentCodeInvalid;
use App\Modules\Devices\RegisterRequestSchema;
use App\Modules\Devices\Registration;
use App\Modules\Devices\RegistrationLimits;
use App\Modules\Sync\ServerMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/v1/devices/register (sync-api.yaml registerDevice; SYN-3, SYN-7). No device token. */
final class DeviceRegistrationController extends Controller
{
    public function __invoke(Request $request, Registration $registration, RegistrationLimits $limits): JsonResponse
    {
        if (! $limits->allowIp((string) $request->ip())) {
            return self::error(429, 'too_many_attempts', 'Too many registration attempts from this address.');
        }

        $parsed = RegisterRequestSchema::parse($request->getContent());

        if ($parsed === null) {
            return self::error(400, 'bad_request', 'The body must be an enrolment_code of 8 characters and a 32-byte Ed25519 public_key in base64url.');
        }

        [$code, $publicKey] = $parsed;

        if (! $limits->allowCode($code)) {
            return self::error(429, 'too_many_attempts', 'Too many registration attempts for this code.');
        }

        try {
            $registered = $registration->register($code, $publicKey);
        } catch (EnrolmentCodeInvalid) {
            return self::error(422, 'enrolment_code_invalid', 'The enrolment code is unknown, already used or expired.');
        }

        return new JsonResponse(ServerMeta::toArray() + $registered);
    }

    private static function error(int $status, string $error, string $message): JsonResponse
    {
        return new JsonResponse(ServerMeta::toArray() + ['error' => $error, 'message' => $message], $status);
    }
}

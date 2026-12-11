<?php

namespace App\Modules\Devices;

use App\Modules\Sync\Base64Url;
use Opis\JsonSchema\Validator;

/** The body of POST /devices/register (sync-api.yaml RegisterRequest); anything else is a 400. */
final class RegisterRequestSchema
{
    private const SCHEMA = <<<'JSON'
        {
            "type": "object",
            "additionalProperties": false,
            "required": ["enrolment_code", "public_key"],
            "properties": {
                "enrolment_code": { "type": "string", "minLength": 8, "maxLength": 8 },
                "public_key": { "type": "string", "pattern": "^[A-Za-z0-9_-]+$" }
            }
        }
        JSON;

    /** @return array{0: string, 1: string}|null the code and the 32-byte public key, or null when malformed */
    public static function parse(string $body): ?array
    {
        try {
            $data = json_decode($body, false, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }

        if (! (new Validator)->validate($data, self::SCHEMA)->isValid()) {
            return null;
        }

        $key = Base64Url::decode($data->public_key);

        if ($key === null || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }

        return [$data->enrolment_code, $key];
    }
}

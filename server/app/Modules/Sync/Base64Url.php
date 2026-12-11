<?php

namespace App\Modules\Sync;

/** base64url without padding, as used for document bytes, signatures and keys (envelope.md section 1). */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return string|null null when the text is not valid base64url */
    public static function decode(string $text): ?string
    {
        if (! preg_match('/^[A-Za-z0-9_-]*$/', $text) || strlen($text) % 4 === 1) {
            return null;
        }

        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}

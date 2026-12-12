<?php

namespace App\Modules\Sync;

use RuntimeException;

/** A fixed-length secret from config, base64 encoded and optionally prefixed "base64:" like APP_KEY. */
final class ConfiguredKey
{
    public static function bytes(string $configKey, int $length): string
    {
        $raw = (string) config($configKey);

        if (str_starts_with($raw, 'base64:')) {
            $raw = substr($raw, strlen('base64:'));
        }

        $key = base64_decode(strtr($raw, '-_', '+/'), true);

        if ($raw === '' || $key === false || strlen($key) !== $length) {
            throw new RuntimeException("{$configKey} must be {$length} bytes, base64 encoded.");
        }

        return $key;
    }
}

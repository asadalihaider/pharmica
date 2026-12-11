<?php

namespace App\Modules\Devices;

use Illuminate\Cache\RateLimiter;

/**
 * Registration rate limits (SYN-7, Q-024, Q-053): 10 attempts per IP address per minute and
 * 5 attempts per code per 15 minutes, on Laravel's rate limiter (the cache.limiter store).
 * Each check counts the attempt; a refused attempt returns 429.
 */
final class RegistrationLimits
{
    private const PER_IP = 10;

    private const IP_WINDOW_SECONDS = 60;

    private const PER_CODE = 5;

    private const CODE_WINDOW_SECONDS = 15 * 60;

    public function __construct(private readonly RateLimiter $limiter) {}

    /** Counts an attempt from the address; false when the address is over its limit. */
    public function allowIp(string $ip): bool
    {
        return $this->attempt('devices-register:ip:'.$ip, self::PER_IP, self::IP_WINDOW_SECONDS);
    }

    /** Counts an attempt for the code, keyed by its peppered hash; false when the code is over its limit. */
    public function allowCode(string $code): bool
    {
        return $this->attempt('devices-register:code:'.bin2hex(EnrolmentCodes::hash($code)), self::PER_CODE, self::CODE_WINDOW_SECONDS);
    }

    private function attempt(string $key, int $max, int $window): bool
    {
        if ($this->limiter->tooManyAttempts($key, $max)) {
            return false;
        }

        $this->limiter->hit($key, $window);

        return true;
    }
}

<?php

namespace App\Modules\Users;

use Illuminate\Cache\RateLimiter;

/**
 * Wrong PINs at POST /users/profile (PRM-1, SYN-7, Q-131): a PIN is short, so wrong PINs are
 * counted per user (5 in 15 minutes, on every device) and per device (20 in 15 minutes, for any
 * users), on Laravel's rate limiter (the cache.limiter store), so a refused request's rolled-back
 * transaction does not undo the count. While either is over its limit every attempt is refused
 * with 429, the right PIN too. The right PIN clears the user's count.
 */
final class ProfileLimits
{
    private const PER_USER = 5;

    private const PER_DEVICE = 20;

    private const WINDOW_SECONDS = 15 * 60;

    public function __construct(private readonly RateLimiter $limiter) {}

    public function allows(int $tenantId, int $userId, int $deviceId): bool
    {
        return ! $this->limiter->tooManyAttempts(self::userKey($tenantId, $userId), self::PER_USER)
            && ! $this->limiter->tooManyAttempts(self::deviceKey($tenantId, $deviceId), self::PER_DEVICE);
    }

    public function wrongPin(int $tenantId, int $userId, int $deviceId): void
    {
        $this->limiter->hit(self::userKey($tenantId, $userId), self::WINDOW_SECONDS);
        $this->limiter->hit(self::deviceKey($tenantId, $deviceId), self::WINDOW_SECONDS);
    }

    public function rightPin(int $tenantId, int $userId): void
    {
        $this->limiter->clear(self::userKey($tenantId, $userId));
    }

    private static function userKey(int $tenantId, int $userId): string
    {
        return "users-profile:user:{$tenantId}:{$userId}";
    }

    private static function deviceKey(int $tenantId, int $deviceId): string
    {
        return "users-profile:device:{$tenantId}:{$deviceId}";
    }
}

<?php

namespace App\Modules\Sync;

use Illuminate\Support\Carbon;

/** server_epoch and server_time, carried on every sync response (sync-api.yaml ServerMeta; Q-039). */
final class ServerMeta
{
    public static function epoch(): int
    {
        return (int) config('sync.server_epoch');
    }

    /**
     * When the epoch started, after a restore; null before any (SAF-4, Q-247). A setting that is
     * not an RFC 3339 time is reported and ignored: it must never stop a sale from posting.
     */
    public static function epochStartedAt(): ?string
    {
        $value = config('sync.server_epoch_started_at');
        if ($value === null) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, (string) $value);
        if ($at === false) {
            report(new \UnexpectedValueException('SERVER_EPOCH_STARTED_AT is not an RFC 3339 time with an offset.'));

            return null;
        }

        return self::time($at);
    }

    /** @return array{server_epoch: int, server_time: string} */
    public static function toArray(): array
    {
        return ['server_epoch' => self::epoch(), 'server_time' => self::time(Carbon::now())];
    }

    /** RFC 3339 in UTC with microseconds. */
    public static function time(\DateTimeInterface $at): string
    {
        return Carbon::instance($at)->utc()->format('Y-m-d\TH:i:s.u\Z');
    }
}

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

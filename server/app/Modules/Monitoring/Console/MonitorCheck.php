<?php

namespace App\Modules\Monitoring\Console;

use App\Modules\Monitoring\Mail\MonitorAlert;
use App\Modules\Monitoring\Monitor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Runs the REC-5 checks every 5 minutes (Q-206). One email to MONITOR_ALERT_EMAIL per run with
 * news: a failure when it starts, again every 6 hours while it lasts, and once when it clears.
 * What has been sent is kept in the cache; each failure is also logged at error level.
 */
final class MonitorCheck extends Command
{
    private const STATE = 'monitoring:alerts';

    protected $signature = 'monitor:check';

    protected $description = 'Run the monitoring checks and email Netrex operations about failures that start, last or clear';

    public function handle(Monitor $monitor): int
    {
        // The monitor's own store (file by default), so alerts survive a Redis outage.
        $cache = Cache::store(config('monitoring.cache_store'));
        $now = CarbonImmutable::now();
        $repeatBefore = $now->subHours((int) config('monitoring.repeat_hours'));
        $failures = $monitor->failures();
        /** @var array<string, array{message: string, sent_at: int}> $state */
        $state = $cache->get(self::STATE, []);
        $started = [];
        $ongoing = [];
        $cleared = [];

        foreach ($failures as $key => $message) {
            Log::error("Monitoring: {$message}", ['check' => $key]);

            if (! isset($state[$key])) {
                $started[$key] = $message;
            } elseif ($state[$key]['sent_at'] <= $repeatBefore->getTimestamp()) {
                $ongoing[$key] = $message;
            }
        }

        foreach ($state as $key => $entry) {
            if (! isset($failures[$key])) {
                $cleared[$key] = $entry['message'];
                unset($state[$key]);
            }
        }

        foreach ($started + $ongoing as $key => $message) {
            $state[$key] = ['message' => $message, 'sent_at' => $now->getTimestamp()];
        }

        if ($started !== [] || $ongoing !== [] || $cleared !== []) {
            $to = config('monitoring.alert_email');

            if ($to === null || $to === '') {
                // Nothing is marked sent, so the alerts go out as soon as an address is set.
                Log::critical('Monitoring: MONITOR_ALERT_EMAIL is not set; alerts are only logged');
                $this->warn(count($failures).' failing; MONITOR_ALERT_EMAIL is not set, so no email was sent.');

                return self::SUCCESS;
            }

            Mail::to($to)->send(new MonitorAlert($started, $ongoing, $cleared, (string) config('app.name')));
        }

        $cache->forever(self::STATE, $state);
        $this->info(count($failures).' failing, '.count($started).' new, '.count($cleared).' cleared.');

        return self::SUCCESS;
    }
}

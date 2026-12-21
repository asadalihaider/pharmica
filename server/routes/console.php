<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Stage 2 safety net: re-queue unposted inbox rows; also posts past sequence gaps once they time out (TXN-1).
Schedule::command('inbox:sweep')->everyMinute()->withoutOverlapping();

// Nightly, Asia/Karachi: close each store's audit hash-chain window for every past day and send the
// owners' digest when due (AUD-1, Q-185).
Schedule::command('audit:chain')->dailyAt('02:15')->timezone('Asia/Karachi')->withoutOverlapping();

// Nightly, Asia/Karachi: close due business days, then reconcile stock (quantities, value and lots),
// khata, distributors and shift closings; reports differences, never corrects (ACC-2, ACC-5, STK-1;
// Q-037, Q-181, Q-183). It includes the stock balance recompute that stock:recompute still runs on demand.
Schedule::command('reconcile:nightly')->dailyAt('02:30')->timezone('Asia/Karachi')->withoutOverlapping();

// Quick-receives with no matching invoice 48 hours after receipt are flagged once each (STK-6, Q-095).
Schedule::command('stock:flag-unmatched-quick-receives')->hourly()->withoutOverlapping();

// Every 5 minutes: the REC-5 checks; Netrex operations get an email when a failure starts, every
// 6 hours while it lasts, and when it clears (Q-191, Q-206, Q-207, Q-210).
Schedule::command('monitor:check')->everyFiveMinutes()->withoutOverlapping();

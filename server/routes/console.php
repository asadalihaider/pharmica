<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Stage 2 safety net: re-queue unposted inbox rows; also posts past sequence gaps once they time out (TXN-1).
Schedule::command('inbox:sweep')->everyMinute()->withoutOverlapping();

// Nightly recompute of stock balances from movements; reports differences, never corrects (STK-1, Q-037).
Schedule::command('stock:recompute')->dailyAt('02:30');

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nightly database backup. Runs only where the scheduler cron is active
// (`php artisan schedule:run` every minute); a no-op on non-pgsql connections.
Schedule::command('backup:database')->dailyAt('02:00')->withoutOverlapping();

// Open the next accounting year a month before it starts (posting also opens it
// on demand, so this is a convenience, not a requirement).
Schedule::command('fiscal:open-next-year')->dailyAt('01:30')->withoutOverlapping();

// Post the recurring journals (rent, salaries, ...) that have fallen due, so a
// template runs by itself even if nobody opens the Recurring screen. After the
// fiscal-year job, so a new year's first run finds its year open.
Schedule::command('recurring:run')->dailyAt('01:45')->withoutOverlapping();

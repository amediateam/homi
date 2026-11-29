<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Mini App tokens expire after a day (WP-40, config/access.php); their rows go a day after that.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Radar delivery (WP-46): the users with outbox items due by the database clock get their delivery job. The overlap
// mutex expires after 10 minutes, so a run killed outright (OOM, SIGKILL) stops the minute commands for that long, not
// for the framework's default day.
Schedule::command('radar:release')->everyMinute()->withoutOverlapping(10)->onOneServer();

// Radar matching (WP-46): one poll per due filter set, spread over the minute; nothing while matching is off, on the
// stub driver or the legacy fixtures, or while the legacy breaker is open.
Schedule::command('radar:poll')->everyMinute()->withoutOverlapping(10)->onOneServer();

// Radar retention (WP-46): outbox rows 30 days after they were sent, failed or matched, the messages of deliveries as
// old, and the filter sets without an active radar. 04:10 in Tashkent, when the fewest people search; its overlap mutex
// expires after an hour.
Schedule::command('radar:prune')->dailyAt('04:10')->timezone('Asia/Tashkent')->withoutOverlapping(60)->onOneServer();

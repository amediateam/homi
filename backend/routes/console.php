<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Mini App tokens expire after a day (WP-40, config/access.php); their rows go a day after that.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Radar delivery (WP-46): the users with outbox items due by the database clock get their delivery job.
Schedule::command('radar:release')->everyMinute()->withoutOverlapping()->onOneServer();

// Radar matching (WP-46): one poll per due filter set; nothing while matching is off, on the stub driver or while the
// legacy breaker is open.
Schedule::command('radar:poll')->everyMinute()->withoutOverlapping()->onOneServer();

// Radar retention (WP-46): outbox rows 30 days after they were sent or failed, and the filter sets without an active
// radar. 04:10 in Tashkent, when the fewest people search.
Schedule::command('radar:prune')->dailyAt('04:10')->timezone('Asia/Tashkent')->withoutOverlapping()->onOneServer();

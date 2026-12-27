<?php

use App\Enums\Telegram\TelegramBotKey;
use App\Jobs\Matching\MatchChannelListing;
use App\Models\AdClick;
use App\Models\BotNotice;
use App\Models\OwnerListing;
use App\Models\RadarOutboxItem;
use App\Models\TelegramUpdate;
use App\Services\Delivery\DatabaseClock;
use App\Services\Intake\IntakeSignals;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\TelegramBotIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schedule;

// The scheduler's heartbeat (WP-70): the time of the last run, every minute, for the monitoring of
// GET /api/internal/metrics. First in the file, so no slow command of the same minute delays it.
Schedule::call(static function (BotMetrics $metrics): void {
    $metrics->gauge('scheduler_heartbeat_timestamp', now()->getTimestamp());
})->name('scheduler:heartbeat')->everyMinute();

// Horizon's metrics (WP-70): the throughput and the wait time of each queue, from which its dashboard and the alert
// "queue wait" are read. Horizon records nothing over time without this command.
Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();

// The due rows of the radar outbox (WP-70), as `radar:status` counts them: every minute and whether matching is on or
// not, since rows that wait while nothing is released are what the alert "delivery lag" looks for.
Schedule::call(static function (BotMetrics $metrics, DatabaseClock $clock): void {
    $metrics->gauge('radar_outbox_due', RadarOutboxItem::query()->pending(CarbonImmutable::now()->utc())->where('release_at', '<=', $clock->now())->count());
})->name('metrics:radar-outbox')->everyMinute()->withoutOverlapping(10)->onOneServer();

// The owner listings on hold, as `owner:holds` lists them: nothing releases a hold by time (DEC-83), so the daily look of
// docs/launch/watch-log.md reads how many wait.
Schedule::call(static function (BotMetrics $metrics): void {
    $metrics->gauge('owner_holds_open', OwnerListing::query()->whereOnHold()->count());
})->name('metrics:owner-holds')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();

// Mini App tokens expire after a day (WP-40, config/access.php); their rows go a day after that.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

Schedule::command('landing:refresh')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();

// The gauges of the listing intake (WP-108), read by the alerts HomiIntake* and HomiChannelPhotosStuck.
Schedule::call(static fn (IntakeSignals $signals) => $signals->write())->name('metrics:intake')->everyMinute()->withoutOverlapping(10)->onOneServer();

Schedule::command('intake:process')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
Schedule::call([MatchChannelListing::class, 'queueWithdrawnMains'])->name('matching:withdrawn-mains')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
Schedule::command('intake:reprice')->dailyAt('05:05')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();
Schedule::command('medians:compute')->dailyAt('05:30')->timezone('Asia/Tashkent')->withoutOverlapping(60)->onOneServer();
Schedule::command('intake:expire')->dailyAt('04:15')->timezone('Asia/Tashkent')->withoutOverlapping(60)->onOneServer();
Schedule::command('intake:purge')->dailyAt('04:25')->timezone('Asia/Tashkent')->withoutOverlapping(60)->onOneServer();

// HOMI's own dollar rate (WP-96): the Central Bank's rate, read at 09:05, 10:05 and 11:05 in Tashkent, so that a
// deploy or a short outage of the bank does not cost the day. A failed read keeps the stored rate and logs a warning; a
// changed rate runs owner:reprice.
Schedule::command('reference:refresh-rate')->cron('5 9-11 * * *')->timezone('Asia/Tashkent')->withoutOverlapping(10)->onOneServer();

// Radar delivery (WP-46): the users with outbox items due by the database clock get their delivery job. The overlap
// mutex expires after 10 minutes, so a run killed outright (OOM, SIGKILL) stops the minute commands for that long, not
// for the framework's default day.
Schedule::command('radar:release')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('delivery:recheck-delivered')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('delivery:sweep-native-takedowns')->hourly()->onOneServer();
Schedule::command('delivery:reconcile')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();

// Radar matching (WP-46): one poll per due filter set, spread over the minute; nothing while matching is off, on the
// stub driver or the legacy fixtures, or while the legacy breaker is open.
Schedule::command('radar:poll')->everyMinute()->withoutOverlapping(10)->onOneServer();

// Radar retention (WP-46): outbox rows 30 days after they were sent, failed or matched, the messages of deliveries as
// old, and the filter sets without an active radar. 04:10 in Tashkent, when the fewest people search; its overlap mutex
// expires after an hour.
Schedule::command('radar:prune')->dailyAt('04:10')->timezone('Asia/Tashkent')->withoutOverlapping(60)->onOneServer();

// Monthly partitions (WP-47): the current UTC month and three ahead are created at 03:50 in Tashkent (22:50 UTC), and
// the months whose retention is over (145 days after the month ended for the action log, so that no row is older than
// 180) are dropped at 04:20, both in the quiet hours around `radar:prune` (04:10) and before the operational purge
// (04:30), so the brief locks on the parent never meet the day's traffic. Each overlap mutex expires after 30 minutes.
Schedule::command('partitions:ensure')->dailyAt('03:50')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();
Schedule::command('partitions:drop-expired')->dailyAt('04:20')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();

// Operational retention (WP-47): the rules of config/retention.php that privacy:purge-operational applies itself
// (report details after 180 days, gone listing refs after 90), at 04:30 in Tashkent, after radar:prune (04:10) and the
// partition drop (04:20). Its overlap mutex expires after an hour.
Schedule::command('privacy:purge-operational')->dailyAt('04:30')->timezone('Asia/Tashkent')->withoutOverlapping(60)->onOneServer();
Schedule::command('telegram:support-prune')->dailyAt('04:35')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();

// The framework's own pruning tools that the retention registry names (WP-47, config/retention.php), daily in the quiet
// hour after the operational purge (04:30 Tashkent), on one server: Telescope's entries after 48 hours (KV-BE-049),
// failed jobs and job batches after 7 days, and the expired password reset tokens of the frozen web UI. `model:prune`
// (telegram_updates) runs at 03:30, below.
Schedule::command('telescope:prune --hours=48')->dailyAt('04:40')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();
Schedule::command('queue:prune-failed --hours=168')->dailyAt('04:45')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();
Schedule::command('queue:prune-batches --hours=168')->dailyAt('04:50')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();
Schedule::command('auth:clear-resets')->dailyAt('04:55')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();

// PostHog person deletions (WP-47): an hourly pass of privacy:retry-posthog asks again for the failed and skipped
// erasures and queues the job of a deletion whose job was never queued; the job is unique per subject and pass, so a
// deletion still in its back-off gets no second job. Its overlap mutex expires after 30 minutes.
Schedule::command('privacy:retry-posthog')->hourly()->withoutOverlapping(30)->onOneServer();

// Owner holds (WP-84 part B, DEC-83): an automatic hold that waited owner.holds.remind_after_hours without an
// operator's decision is reminded once, hourly, on one server. Its overlap mutex expires after 30 minutes.
Schedule::command('owner:remind-holds')->hourly()->withoutOverlapping(30)->onOneServer();

// Owner retention (WP-84 part B): listings 90 days after they left the feed, drafts unchanged for 180 days and
// deny-list entries three years after their last hit, at 04:45 in Tashkent after the operational purge and the request
// texts (04:30).
Schedule::command('owner:purge')->dailyAt('04:45')->timezone('Asia/Tashkent')->withoutOverlapping(60)->onOneServer();

// Owner photo copies (WP-70, the review of the owner cabinet): public copies no listing names, left by a process that
// died before it deleted them or by a storage that refused, are deleted daily at 05:10 in Tashkent on one server.
Schedule::command('owner:sweep-photos')->dailyAt('05:10')->timezone('Asia/Tashkent')->withoutOverlapping(60)->onOneServer();

// Owner prices (WP-84 part B): owner:reprice recomputes price_usd of the UZS-priced owner listings from the reference
// rate of that hour, daily at 05:00 Asia/Tashkent, on one server; reference:refresh-rate runs it again when the rate
// changes (WP-96). Its overlap mutex expires after 30 minutes.
Schedule::command('owner:reprice')->dailyAt('05:00')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();

// Contact requests (WP-85): a pending request whose owner did not answer within owner.requests.expire_hours expires,
// checked every five minutes on one server; its overlap mutex expires after 10 minutes.
Schedule::command('requests:expire')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();

// Request texts (WP-85): the seeker's name, message and move-in of a request closed 90 days ago are erased, daily at
// 04:30 Asia/Tashkent on one server, before the owner purge (04:45), so the owners' notices of a request are redacted
// as `pruned` before the purge can delete it (WP-89, P17). Its overlap mutex expires after 30 minutes.
Schedule::command('requests:prune-texts')->dailyAt('04:30')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();

// Owner notice redactions (WP-89, P20): tombstones pending for more than an hour are retried, those older than 30 days
// are given up, daily at 05:20 Asia/Tashkent on one server.
Schedule::command('notices:sweep-erasing')->dailyAt('05:20')->timezone('Asia/Tashkent')->onOneServer();

// Prune the Telegram update ledger and bot notices at 03:30 Tashkent on one server. Each model applies its own
// retention rule. The overlap mutex expires after 30 minutes.
Schedule::command('model:prune', ['--model' => [TelegramUpdate::class, BotNotice::class]])->dailyAt('03:30')->timezone('Asia/Tashkent')->withoutOverlapping(30)->onOneServer();

// Ad clicks (WP-63, DEC-122): deleted seven days after the click, as the privacy texts promise, whatever the switch of
// Meta ads says. Hourly, not with the daily purges, so a row never lives into its eighth day. The overlap mutex expires
// after 30 minutes.
Schedule::command('model:prune', ['--model' => [AdClick::class]])->hourly()->withoutOverlapping(30)->onOneServer();

// Abandoned ledger rows (WP-50): every five minutes, the rows still `received` or `processing` 15 minutes after they
// arrived — no job of theirs can still run — become `failed` and lose their text (telegram:close-abandoned). Its overlap
// mutex expires after 10 minutes.
Schedule::command('telegram:close-abandoned')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();

// The bot's health (WP-50, KV-TG-059): every five minutes on staging and production, on one server, telegram:health
// checks the token, the webhook and the ledger with read-only calls (getMe, getWebhookInfo), sets its gauges in
// ops:metrics:* and logs telegram.health.failed at error when a check fails. Its overlap mutex expires after 10 minutes.
Schedule::command('telegram:health')->everyFiveMinutes()->environments(['staging', 'production'])->withoutOverlapping(10)->onOneServer();
Schedule::command('telegram:health', ['--bot' => TelegramBotKey::Support->value])->everyFiveMinutes()->environments(['staging', 'production'])
    ->when(fn (): bool => TelegramBotIdentity::for(TelegramBotKey::Support)->isConfigured())->withoutOverlapping(10)->onOneServer();

Schedule::command('photos:fetch')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('photos:sweep')->dailyAt('05:30')->timezone('Asia/Tashkent')->withoutOverlapping()->onOneServer();

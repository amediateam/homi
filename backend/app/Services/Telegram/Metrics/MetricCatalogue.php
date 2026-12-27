<?php

namespace App\Services\Telegram\Metrics;

use App\Enums\Telegram\TelegramBotKey;
use InvalidArgumentException;

/**
 * Every metric the application writes through `BotMetrics`, with its type and help line (WP-70). `BotMetrics` keeps one
 * hash per metric and cannot list them, so `GET /api/internal/metrics` publishes exactly the names listed here: a new
 * `increment()`, `gauge()` or `observe()` call needs its line, or its metric is never published. A histogram's line
 * holds the upper bounds of its buckets too, in seconds and ascending.
 */
final class MetricCatalogue
{
    /** Around the budget of the acknowledgement: 200 ms at p95, never above 1 s. */
    private const array ACK_BOUNDS = [0.01, 0.025, 0.05, 0.1, 0.2, 0.3, 0.5, 1, 2.5, 5];

    /** From an instant card at once to one that waited for `delivery.max_age_hours` (36 hours). */
    private const array PUSH_BOUNDS = [5, 15, 30, 60, 120, 300, 600, 1800, 3600, 10_800, 43_200, 129_600];

    /**
     * The metrics written under `MetricLabels::forBot()`: one series for the main bot, one for the support bot.
     *
     * @var array<string, array{0: 'counter'|'gauge'|'histogram', 1: string, 2?: list<int|float>}>
     */
    private const array PER_BOT = [
        'telegram_breaker_open_total' => ['counter', 'Times the send breaker opened.'],
        'telegram_health_last_run_timestamp' => ['gauge', 'Unix time of the last telegram:health run that Telegram answered.'],
        'telegram_send_deferred_total' => ['counter', 'Sends put off, by cause.'],
        'telegram_send_total' => ['counter', 'Bot API calls, by method and result.'],
        'telegram_updates_processed_total' => ['counter', 'Updates finished, by type and result.'],
        'telegram_updates_stuck' => ['gauge', 'Ledger rows left unprocessed beyond the window of their job.'],
        'telegram_webhook_allowed_updates_ok' => ['gauge', '1 when the update types of the webhook are the configured ones.'],
        'telegram_webhook_last_error_age_seconds' => ['gauge', 'Seconds since the last webhook error Telegram reports, -1 without one.'],
        'telegram_webhook_pending_updates' => ['gauge', 'Updates waiting at Telegram for the webhook.'],
        'telegram_webhook_url_ok' => ['gauge', '1 when the webhook address is the configured one.'],
        'webhook_ack_seconds' => ['histogram', 'Seconds from the start of a webhook request to the end of its answer.', self::ACK_BOUNDS],
        'webhook_requests_total' => ['counter', 'Answers of the webhook route, by status.'],
    ];

    /**
     * The metrics with one series for the application.
     *
     * @var array<string, array{0: 'counter'|'gauge'|'histogram', 1: string, 2?: list<int|float>}>
     */
    private const array SHARED = [
        'api_responses_total' => ['counter', 'Answers of the /api/v1 routes, by status class.'],
        'bot_events_write_failed_total' => ['counter', 'Bot analytics events that could not be written.'],
        'bot_notice_total' => ['counter', 'Bot notices, by kind and result.'],
        'broadcast_recipients_total' => ['counter', 'Broadcast recipients, by status.'],
        'cabinet_contact_seconds' => ['gauge', 'Seconds from the phone request of the owner cabinet to the last contact shared for it.'],
        'cabinet_contact_total' => ['counter', 'Contacts shared for the owner cabinet, by result.'],
        'channel_listings_active' => ['gauge', 'Channel listings in the feed.'],
        'channel_photos_total' => ['counter', 'Channel photos copied or failed, and attempts put off for a retry, by result.'],
        'channel_photos_waiting' => ['gauge', 'Photos of active channel listings without a copy after 30 minutes.'],
        'contact_quota_exceeded_total' => ['counter', 'Accounts that passed the hard limit of contacts, once per account and day.'],
        'contact_request_total' => ['counter', 'Answers to a contact request on a listing, by result.'],
        'delivery_failed_total' => ['counter', 'Radar items that were not delivered, by reason.'],
        'delivery_lag_seconds' => ['gauge', 'Seconds from the publication of a listing to its last delivery.'],
        'delivery_match_to_push_seconds' => ['histogram', 'Seconds from the match of a radar item to the accepted send, by type; quiet hours and digest hours included.', self::PUSH_BOUNDS],
        'delivery_paused_seconds' => ['gauge', 'Seconds since delivery:pause stopped the paced sends, 0 while they run, -1 when the start is not recorded.'],
        'delivery_release_lag_seconds' => ['gauge', 'Seconds from the due time of an item to its last delivery.'],
        'delivery_unlogged_claims' => ['gauge', 'Radar delivery claims without a recorded message.'],
        'erasure_transaction_retries_total' => ['counter', 'Erasure transactions tried again after a conflict.'],
        'fraud_reports_total' => ['counter', 'Fraud reports of listings by users.'],
        'intake_events_failed' => ['gauge', 'Intake events that failed and wait for intake:process --failed.'],
        'intake_events_total' => ['counter', 'Intake events processed, by result: published, failed or why nothing was published.'],
        'intake_events_waiting' => ['gauge', 'Intake events not processed five minutes after their receipt.'],
        'intake_items_total' => ['counter', 'Items of the intake pushes, by status; repeated requests are not counted.'],
        'intake_last_push_age_seconds' => ['gauge', 'Seconds since the last push of a source, -1 once it is switched off.'],
        'legacy_breaker_open' => ['gauge', '1 from the opening of the legacy breaker until a probe closes it.'],
        'legacy_breaker_open_seconds' => ['gauge', 'Seconds since the legacy breaker opened, 0 while it is closed.'],
        'legacy_key_refused_total' => ['counter', 'Legacy answers that refused the service key.'],
        'llm_calls_total' => ['counter', 'Language model calls, by result; not_configured, feature_off and cap_reached were never sent.'],
        'llm_spend_cap_micro_usd' => ['gauge', 'Daily cap of the language model spend, in millionths of a US dollar.'],
        'llm_spend_micro_usd' => ['gauge', 'Language model spend of the current UTC day, in millionths of a US dollar.'],
        'moderation_cover_failed_total' => ['counter', 'Moderation covers that could not be read or built.'],
        'moderation_hold_total' => ['counter', 'Owner listings held by a moderator in the bot.'],
        'native_takedown_edit_failed' => ['gauge', 'Cards of taken-down owner listings whose edit failed.'],
        'native_takedown_unedited' => ['gauge', 'Cards of owner listings taken down over an hour ago and not edited yet.'],
        'notice_moderator_unreachable_total' => ['counter', 'Moderation notices without a reachable moderator.'],
        'notice_redaction_gave_up_total' => ['counter', 'Notice redactions given up.'],
        'notice_unknown_total' => ['counter', 'Bot notices whose outcome is unknown.'],
        'owner_holds_open' => ['gauge', 'Owner listings on hold that wait for an operator.'],
        'owner_publish_total' => ['counter', 'Answers to the publish of an owner listing, by result.'],
        'owner_retention_failed_total' => ['counter', 'Owner listings the retention could not delete.'],
        'owner_retention_retries_total' => ['counter', 'Owner retention transactions tried again after a conflict.'],
        'privacy_bot_erase_failed_total' => ['counter', 'Erasures asked for in the bot that failed.'],
        'privacy_bot_notify_failed_total' => ['counter', 'Erasure answers the bot could not send.'],
        'radar_outbox_due' => ['gauge', 'Radar outbox rows due by the database clock and not sent.'],
        'scheduler_heartbeat_timestamp' => ['gauge', 'Unix time of the last scheduler run.'],
        'source_calls_total' => ['counter', 'Calls to the listing source, by feature and result.'],
        'telegram_updates_unknown_bot_total' => ['counter', 'Stored updates that belong to no configured bot.'],
    ];

    /**
     * Every metric by its stored name; `bounds` is empty but for a histogram.
     *
     * @return array<string, array{type: 'counter'|'gauge'|'histogram', help: string, bounds: list<int|float>}>
     */
    public static function all(): array
    {
        $metrics = [];

        foreach (self::PER_BOT as $name => $line) {
            foreach (TelegramBotKey::cases() as $bot) {
                $metrics[MetricLabels::forBot($bot, $name)] = ['type' => $line[0], 'help' => $bot->isSupport() ? 'Support bot: '.$line[1] : $line[1], 'bounds' => $line[2] ?? []];
            }
        }

        foreach (self::SHARED as $name => $line) {
            $metrics[$name] = ['type' => $line[0], 'help' => $line[1], 'bounds' => $line[2] ?? []];
        }

        ksort($metrics);

        return $metrics;
    }

    /**
     * The upper bound of the bucket a duration falls into, `null` above the last one.
     *
     * @throws InvalidArgumentException when the metric is no histogram of the catalogue
     */
    public static function boundOf(string $name, float $seconds): int|float|null
    {
        $bounds = self::all()[$name]['bounds'] ?? [];

        if ($bounds === []) {
            throw new InvalidArgumentException("The metric {$name} is not a histogram of the catalogue.");
        }

        return array_find($bounds, static fn (int|float $bound): bool => $seconds <= $bound);
    }
}

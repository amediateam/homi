<?php

namespace App\Services\Telegram\Metrics;

use App\Enums\Telegram\TelegramBotKey;

/**
 * Every metric the application writes through `BotMetrics`, with its type and help line (WP-70). `BotMetrics` keeps one
 * hash per metric and cannot list them, so `GET /api/internal/metrics` publishes exactly the names listed here: a new
 * `increment()` or `gauge()` call needs its line, or its metric is never published.
 */
final class MetricCatalogue
{
    /** The metrics written under `MetricLabels::forBot()`: one series for the main bot, one for the support bot. */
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
        'webhook_requests_total' => ['counter', 'Answers of the webhook route, by status.'],
    ];

    /** The metrics with one series for the application. */
    private const array SHARED = [
        'bot_events_write_failed_total' => ['counter', 'Bot analytics events that could not be written.'],
        'bot_notice_total' => ['counter', 'Bot notices, by kind and result.'],
        'broadcast_recipients_total' => ['counter', 'Broadcast recipients, by status.'],
        'cabinet_contact_seconds' => ['gauge', 'Seconds from the phone request of the owner cabinet to the last contact shared for it.'],
        'cabinet_contact_total' => ['counter', 'Contacts shared for the owner cabinet, by result.'],
        'delivery_failed_total' => ['counter', 'Radar items that were not delivered, by reason.'],
        'delivery_lag_seconds' => ['gauge', 'Seconds from the publication of a listing to its last delivery.'],
        'delivery_release_lag_seconds' => ['gauge', 'Seconds from the due time of an item to its last delivery.'],
        'delivery_unlogged_claims' => ['gauge', 'Radar delivery claims without a recorded message.'],
        'erasure_transaction_retries_total' => ['counter', 'Erasure transactions tried again after a conflict.'],
        'moderation_cover_failed_total' => ['counter', 'Moderation covers that could not be read or built.'],
        'moderation_hold_total' => ['counter', 'Owner listings held by a moderator in the bot.'],
        'native_takedown_edit_failed' => ['gauge', 'Cards of taken-down owner listings whose edit failed.'],
        'native_takedown_unedited' => ['gauge', 'Cards of owner listings taken down over an hour ago and not edited yet.'],
        'notice_moderator_unreachable_total' => ['counter', 'Moderation notices without a reachable moderator.'],
        'notice_redaction_gave_up_total' => ['counter', 'Notice redactions given up.'],
        'notice_unknown_total' => ['counter', 'Bot notices whose outcome is unknown.'],
        'owner_retention_failed_total' => ['counter', 'Owner listings the retention could not delete.'],
        'owner_retention_retries_total' => ['counter', 'Owner retention transactions tried again after a conflict.'],
        'privacy_bot_erase_failed_total' => ['counter', 'Erasures asked for in the bot that failed.'],
        'privacy_bot_notify_failed_total' => ['counter', 'Erasure answers the bot could not send.'],
        'scheduler_heartbeat_timestamp' => ['gauge', 'Unix time of the last scheduler run.'],
        'telegram_updates_unknown_bot_total' => ['counter', 'Stored updates that belong to no configured bot.'],
    ];

    /**
     * Every metric by its stored name.
     *
     * @return array<string, array{type: 'counter'|'gauge', help: string}>
     */
    public static function all(): array
    {
        $metrics = [];

        foreach (self::PER_BOT as $name => [$type, $help]) {
            foreach (TelegramBotKey::cases() as $bot) {
                $metrics[MetricLabels::forBot($bot, $name)] = ['type' => $type, 'help' => $bot->isSupport() ? 'Support bot: '.$help : $help];
            }
        }

        foreach (self::SHARED as $name => [$type, $help]) {
            $metrics[$name] = ['type' => $type, 'help' => $help];
        }

        ksort($metrics);

        return $metrics;
    }
}

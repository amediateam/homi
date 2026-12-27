<?php

namespace App\Services\Telegram\Metrics;

use App\Enums\NoticeKind;
use App\Enums\Telegram\TelegramBotKey;
use InvalidArgumentException;

/**
 * The storage names of the bot's metrics (WP-50, KV-INF-011): the hash key `ops:metrics:<metric>` and its field, the
 * sorted `label=value` pairs joined by commas (`_` without labels).
 *
 * The guard of "never a user id or chat id as a label" (`.ai/agents/telegram-bot-engineer.md`, `25` §2 rule 7): a
 * label name must be one of `NAMES`, and a value at most 64 characters of `A-Z a-z 0-9 _ . -` without a run of four
 * or more digits — an HTTP status (`429`) or `5xx` passes, a Telegram id, a chat id or a phone does not. Anything else
 * throws, so a label that would put personal data into the metrics fails its test instead of reaching Redis.
 *
 * A histogram (WP-70) keeps one field per bucket, `<field>|le=<bound>` with the observations of that bucket alone (the
 * endpoint adds them up), and `<field>|sum`, whole milliseconds. A label value never holds a `|`.
 */
final class MetricLabels
{
    /** The label names any bot metric may use. */
    public const array NAMES = ['method', 'result', 'status', 'type', 'cause', 'reason', 'kind', 'feature', 'source'];

    private const array CAUSES = ['breaker', 'broadcast', 'busy', 'chat', 'deferred', 'global', 'not_configured', 'paused', 'quiet_hours', 'retry_after', 'source_busy', 'telegram_refused'];

    private const array REASONS = ['bad_request', 'chat_unreachable', 'empty', 'expired', 'internal', 'listing_gone', 'other', 'source_unavailable', 'unknown_outcome', 'user_gone'];

    /** A metric name: lower-case words joined by `_`. */
    private const string METRIC_FORMAT = '/^[a-z][a-z0-9_]{0,63}$/D';

    private const string VALUE_FORMAT = '/^[A-Za-z0-9_.-]{1,64}$/D';

    public static function forBot(TelegramBotKey $bot, string $mainSeries): string
    {
        return $bot->isSupport() ? 'support_'.(str_starts_with($mainSeries, 'telegram_') ? substr($mainSeries, 9) : $mainSeries) : $mainSeries;
    }

    public static function deliveryFailureReason(string $reason): string
    {
        return in_array($reason, self::REASONS, true) ? $reason : 'other';
    }

    /** The Redis key of a metric's hash, without the connection's prefix. */
    public static function key(string $name): string
    {
        if (preg_match(self::METRIC_FORMAT, $name) !== 1) {
            throw new InvalidArgumentException('A bot metric name is lower-case words joined by underscores.');
        }

        return "ops:metrics:{$name}";
    }

    /** The field of a histogram's bucket; `null` is the last one, above every bound. */
    public static function bucket(string $field, int|float|null $bound): string
    {
        return $field.'|le='.($bound ?? '+Inf');
    }

    /** The field of a histogram's sum. */
    public static function sum(string $field): string
    {
        return $field.'|sum';
    }

    /** A duration as a histogram adds it up: whole milliseconds, never below zero (two clocks may disagree). */
    public static function milliseconds(float $seconds): int
    {
        return max(0, (int) round($seconds * 1000));
    }

    /**
     * The hash field of a label set.
     *
     * @param  array<string, string>  $labels
     */
    public static function field(array $labels): string
    {
        if ($labels === []) {
            return '_';
        }

        if (isset($labels['kind']) && (NoticeKind::tryFrom($labels['kind']) === null
            || (isset($labels['result']) && ! in_array($labels['result'], ['claimed', 'sent', 'failed', 'unknown', 'stale'], true)))) {
            throw new InvalidArgumentException('A notice metric requires a known kind and result.');
        }

        $pairs = [];

        foreach ($labels as $label => $value) {
            if (! in_array($label, self::NAMES, true)) {
                throw new InvalidArgumentException("The label {$label} is not a bot metric label.");
            }

            if (preg_match(self::VALUE_FORMAT, $value) !== 1 || preg_match('/\d{4,}/', $value) === 1) {
                throw new InvalidArgumentException("The value of the label {$label} is not a bounded name: an id or a free text is never a metric label.");
            }

            if (($label === 'cause' && ! in_array($value, self::CAUSES, true))
                || ($label === 'reason' && ! in_array($value, self::REASONS, true))) {
                throw new InvalidArgumentException("The value of the label {$label} is outside its allow-list.");
            }

            $pairs[$label] = "{$label}={$value}";
        }

        ksort($pairs);

        return implode(',', $pairs);
    }
}

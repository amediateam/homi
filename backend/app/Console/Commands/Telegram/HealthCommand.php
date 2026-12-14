<?php

namespace App\Console\Commands\Telegram;

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\Exceptions\TransportError;
use App\Telegram\Client\Exceptions\Unauthorized;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Client\TelegramException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The bot's health (WP-50, KV-TG-059), every five minutes on staging and production (`routes/console.php`) and on
 * demand anywhere. Read-only: it calls `getMe` and `getWebhookInfo` and nothing else, and reads the ledger.
 *
 * | Check | Passes when |
 * | ----- | ----------- |
 * | `token` | `getMe` answers (`token_invalid` on `Unauthorized`, `unreachable` when Telegram cannot be reached) |
 * | `username` | `getMe.username` equals `telegram.bot.username` |
 * | `url` | the webhook URL equals `telegram.webhook.url` |
 * | `allowed_updates` | the webhook's update types equal `telegram.webhook.allowed_updates` |
 * | `last_error` | `last_error_date` is not newer than the one the previous run saw (cache `telegram:health:last_error:{bot_id}`) |
 * | `pending` | `pending_update_count` < 100 |
 * | `stuck` | no ledger row is `processing` since more than the job's window (10 minutes), and none is still `received` that long after it arrived; `telegram:close-abandoned` closes such rows at 15 |
 *
 * Exit 0 when every check passes, else 1 and one `error` record `telegram.health.failed` naming the failed checks.
 * Each run sets the gauges `telegram_updates_stuck`, and when Telegram answered `telegram_webhook_pending_updates`,
 * `telegram_webhook_last_error_age_seconds` (-1 without an error), `telegram_webhook_url_ok`,
 * `telegram_webhook_allowed_updates_ok` and `telegram_health_last_run_timestamp`; a run that cannot reach the Bot API
 * leaves the last-run time as it was, so a monitor sees it age.
 *
 * Output names checks and reasons only: never the token, the secret, a URL or a Telegram error text.
 */
class HealthCommand extends Command
{
    /** The checks, in the order they are reported. */
    public const array CHECKS = ['token', 'username', 'url', 'allowed_updates', 'last_error', 'pending', 'stuck'];

    /** The backlog at which `pending` fails. */
    public const int PENDING_LIMIT = 100;

    protected $signature = 'telegram:health {--bot=main : The bot to check (main or support)} {--json : Print the result as JSON}';

    protected $description = 'Check the bot token, the webhook and the update ledger (read-only: getMe and getWebhookInfo)';

    /** @var array<string, array{ok: bool, detail: string}> */
    private array $checks = [];

    public function handle(BotMetrics $metrics, Repository $cache): int
    {
        $key = $this->option('bot');

        if (! is_string($key) || ! TelegramBotIdentity::validKey($key)) {
            $this->error('The bot must be main or support.');

            return self::FAILURE;
        }

        $identity = TelegramBotIdentity::for($key);

        if ($identity->isSupport() && ! $identity->isConfigured()) {
            $this->line($this->option('json') ? '{"ok":true,"skipped":true}' : 'Support bot is inactive.');

            return self::SUCCESS;
        }

        $this->checks = array_fill_keys(self::CHECKS, ['ok' => false, 'detail' => 'not_checked']);
        $reached = true;
        $pending = null;
        $errorAge = null;
        $bot = $identity->isSupport() ? TelegramBot::fromConfig($key) : $this->laravel->make(TelegramBot::class);

        $stuck = self::stuckCount($identity->id());
        $metrics->gauge(MetricLabels::forBot($identity->key, 'telegram_updates_stuck'), $stuck);
        $this->checks['stuck'] = $stuck === 0 ? self::passed() : self::failed("{$stuck}_rows");

        try {
            $me = $bot->getMe();
            $this->checks['token'] = self::passed();
            $username = $identity->username();
            $usernameOk = ($identity->isSupport() && $username === null) || self::sameUsername($me['username'] ?? null, $username);
            $this->checks['username'] = $usernameOk ? self::passed() : self::failed('mismatch');

            $info = $bot->getWebhookInfo();
            [$pending, $errorAge] = $this->checkWebhook($info, $metrics, $identity, $cache);
        } catch (Unauthorized) {
            $this->checks['token'] = self::failed('token_invalid');
        } catch (TransportError|ServerError) {
            $reached = false;
            $this->failUnanswered('unreachable');
        } catch (TelegramException $e) {
            $reached = $e->errorCode !== null;
            $this->failUnanswered($e->errorCode === null ? 'not_configured' : 'error_'.$e->metricResult());
        }

        if ($reached) {
            $metrics->gauge(MetricLabels::forBot($identity->key, 'telegram_health_last_run_timestamp'), now()->getTimestamp());
        }

        $failed = array_keys(array_filter($this->checks, fn (array $check): bool => ! $check['ok']));

        if ($failed !== []) {
            Log::error($identity->isSupport() ? 'telegram.support.health.failed' : 'telegram.health.failed', ['failed' => $failed]);
        }

        $this->report($failed, $pending, $errorAge, $stuck);

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The webhook checks and their gauges.
     *
     * @param  array<array-key, mixed>  $info
     * @return array{0: int, 1: int} the pending count and the age of the last error (-1 without one)
     */
    private function checkWebhook(array $info, BotMetrics $metrics, TelegramBotIdentity $identity, Repository $cache): array
    {
        $configuredUrl = Config::get($identity->webhookKey('url'));
        $url = is_string($info['url'] ?? null) ? trim($info['url']) : '';
        $urlOk = is_string($configuredUrl) && trim($configuredUrl) !== '' && $url === trim($configuredUrl);
        $this->checks['url'] = $urlOk ? self::passed() : self::failed($url === '' ? 'not_set' : 'mismatch');
        $metrics->gauge(MetricLabels::forBot($identity->key, 'telegram_webhook_url_ok'), $urlOk ? 1 : 0);

        $allowed = self::sortedStrings($info['allowed_updates'] ?? null);
        $allowedOk = $allowed !== null && $allowed === self::sortedStrings($identity->isSupport() ? $identity->allowedUpdates() : Config::get('telegram.webhook.allowed_updates'));
        $this->checks['allowed_updates'] = $allowedOk ? self::passed() : self::failed($allowed === null ? 'default' : 'mismatch');
        $metrics->gauge(MetricLabels::forBot($identity->key, 'telegram_webhook_allowed_updates_ok'), $allowedOk ? 1 : 0);

        $pending = is_int($info['pending_update_count'] ?? null) ? $info['pending_update_count'] : 0;
        $this->checks['pending'] = $pending < self::PENDING_LIMIT ? self::passed() : self::failed('backlog');
        $metrics->gauge(MetricLabels::forBot($identity->key, 'telegram_webhook_pending_updates'), $pending);

        $key = 'telegram:health:last_error:'.$identity->id();
        $errorDate = is_int($info['last_error_date'] ?? null) ? $info['last_error_date'] : null;
        $seen = $cache->get($key);
        $seen = is_int($seen) ? $seen : 0;
        $this->checks['last_error'] = $errorDate === null || $errorDate <= $seen ? self::passed() : self::failed('new_error');

        if ($errorDate !== null && $errorDate > $seen) {
            $cache->forever($key, $errorDate);
        }

        $errorAge = $errorDate === null ? -1 : max(0, now()->getTimestamp() - $errorDate);
        $metrics->gauge(MetricLabels::forBot($identity->key, 'telegram_webhook_last_error_age_seconds'), $errorAge);

        return [$pending, $errorAge];
    }

    /** Marks every Telegram check that has not passed with the reason the Bot API gave none. */
    private function failUnanswered(string $detail): void
    {
        foreach (['token', 'username', 'url', 'allowed_updates', 'last_error', 'pending'] as $name) {
            if (! $this->checks[$name]['ok']) {
                $this->checks[$name] = self::failed($detail);
            }
        }
    }

    /**
     * The ledger rows no job will finish in time: `processing` since the claim more than the job's window ago, or
     * `received` that long after they arrived.
     */
    private static function stuckCount(int $botId): int
    {
        $before = now()->subMinutes(ProcessTelegramUpdateJob::WINDOW_MINUTES);

        return TelegramUpdate::query()
            ->where('bot_id', $botId)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('status', TelegramUpdateStatus::Processing->value)->where('updated_at', '<', $before))
                ->orWhere(fn (Builder $query) => $query->where('status', TelegramUpdateStatus::Received->value)->where('created_at', '<', $before)))
            ->count();
    }

    /** @param  list<string>  $failed */
    private function report(array $failed, ?int $pending, ?int $errorAge, int $stuck): void
    {
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $failed === [],
                'checks' => $this->checks,
                'failed' => $failed,
                'pending_update_count' => $pending,
                'last_error_age_seconds' => $errorAge,
                'stuck_updates' => $stuck,
                'checked_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return;
        }

        $this->table(['Check', 'Result', 'Detail'], array_map(
            fn (string $name): array => [$name, $this->checks[$name]['ok'] ? 'ok' : 'FAIL', $this->checks[$name]['detail']],
            self::CHECKS,
        ));
    }

    private static function sameUsername(mixed $actual, ?string $configured): bool
    {
        return is_string($actual) && $configured !== null && strcasecmp(ltrim($actual, '@'), $configured) === 0;
    }

    /** @return list<string>|null */
    private static function sortedStrings(mixed $values): ?array
    {
        if (! is_array($values)) {
            return null;
        }

        $strings = array_values(array_filter($values, is_string(...)));
        sort($strings);

        return $strings;
    }

    /** @return array{ok: bool, detail: string} */
    private static function passed(): array
    {
        return ['ok' => true, 'detail' => ''];
    }

    /** @return array{ok: bool, detail: string} */
    private static function failed(string $detail): array
    {
        return ['ok' => false, 'detail' => $detail];
    }
}

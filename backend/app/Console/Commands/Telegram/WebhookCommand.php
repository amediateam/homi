<?php

namespace App\Console\Commands\Telegram;

use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\TestCase;

/**
 * The webhook of a developer's own dev bot (WP-50, KV-TG-005, DEC-45): `set`, `info` or `delete`.
 *
 * - It runs only where both the application's environment and `app.env` are exactly `local`, or exactly `testing`
 *   under PHPUnit (`underPhpUnit()`): an allow-list, so `Production`, `prod`, `staging2`, `--env=local` on a server
 *   whose `APP_ENV` says otherwise, and `APP_ENV=testing` typed in a server's shell are all refused.
 * - Every action is refused while `telegram.webhook.url` is set and its host is a server host
 *   (`telegram.webhook.protected_hosts`) or not a plain ASCII host (`hostOf()`): a machine configured with a server's
 *   webhook URL holds a server's bot.
 * - A refusal exits 1 before the bot is resolved, so no request can leave: the webhooks of the server bots are set by
 *   the production track from the server.
 * - `set` also refuses a blank URL, a blank secret, a secret the webhook would refuse (not 32 to 256 characters of
 *   `A-Z a-z 0-9 _ -`, `VerifyTelegramSecretToken`), a URL that is not `https` and a URL with a user or a password;
 *   a `.loc` host gets a warning (Telegram cannot reach it) and the call is still sent. It sends `setWebhook` with
 *   `url`, `secret_token`, `allowed_updates` and `max_connections` from the configuration and
 *   `drop_pending_updates` = `--drop-pending`.
 * - `info` prints `getWebhookInfo`, the last error time in Asia/Tashkent; `delete` calls `deleteWebhook`.
 *
 * No action prints the token or the secret: the Bot API's messages reach the output through `TelegramException`,
 * which scrubs them, and the command names env keys, never their values. A Bot API error ends with exit 1.
 */
class WebhookCommand extends Command
{
    public const string REFUSAL = 'Webhooks of staging and production are set by the production track from the server (the first developer approves).';

    /** A host the command compares: lowercase ASCII letters, digits, dots and hyphens (no IDN, no encoding). */
    private const string HOST_FORMAT = '/^[a-z0-9.-]+$/D';

    /** The secret format the webhook accepts (`VerifyTelegramSecretToken`). */
    private const string SECRET_FORMAT = '/^[A-Za-z0-9_-]{32,256}$/D';

    protected $signature = 'telegram:webhook
        {action : set, info or delete}
        {--drop-pending : With set or delete, drop the updates Telegram still holds}';

    protected $description = 'Set, show or delete the webhook of a developer\'s own dev bot (refused on staging and production)';

    public function handle(): int
    {
        if (! $this->allowedEnvironment()) {
            $this->error(self::REFUSAL);

            return self::FAILURE;
        }

        $url = Config::get('telegram.webhook.url');
        $url = is_string($url) ? trim($url) : '';

        if ($url !== '') {
            $host = self::hostOf($url);

            if ($host === null) {
                $this->error('The webhook URL (TELEGRAM_WEBHOOK_URL) has no plain https host: use lowercase ASCII letters, digits, dots and hyphens.');

                return self::FAILURE;
            }

            if (in_array($host, self::protectedHosts(), true)) {
                $this->error("The webhook URL (TELEGRAM_WEBHOOK_URL) points at a server host ({$host}): a dev machine never touches the webhook of a server.");

                return self::FAILURE;
            }
        }

        $action = $this->argument('action');

        if (! in_array($action, ['set', 'info', 'delete'], true)) {
            $this->error('The action is set, info or delete.');

            return self::FAILURE;
        }

        try {
            return match ($action) {
                'set' => $this->setWebhook(),
                'info' => $this->showWebhook(),
                'delete' => $this->deleteWebhook(),
            };
        } catch (TelegramException $e) {
            $this->error('The Bot API call failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function setWebhook(): int
    {
        $secret = Config::get('telegram.webhook.secret');
        $secret = is_string($secret) ? trim($secret) : '';

        if ($secret === '') {
            $this->error('The webhook secret is not configured (TELEGRAM_WEBHOOK_SECRET).');

            return self::FAILURE;
        }

        if (preg_match(self::SECRET_FORMAT, $secret) !== 1) {
            $this->error('The webhook secret (TELEGRAM_WEBHOOK_SECRET) is not 32 to 256 characters of A-Z a-z 0-9 _ -: the webhook would refuse every update.');

            return self::FAILURE;
        }

        $url = Config::get('telegram.webhook.url');
        $url = is_string($url) ? trim($url) : '';
        $parts = parse_url($url);
        $host = self::hostOf($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || $host === null) {
            $this->error('The webhook URL (TELEGRAM_WEBHOOK_URL) is not an https address.');

            return self::FAILURE;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            $this->error('The webhook URL (TELEGRAM_WEBHOOK_URL) has a user or a password: use a plain https host.');

            return self::FAILURE;
        }

        if (str_ends_with($host, '.loc')) {
            $this->warn('Telegram cannot reach a .loc host: the call is sent, and `telegram:webhook info` will show its delivery error.');
        }

        $allowed = Config::array('telegram.webhook.allowed_updates');

        $this->bot()->setWebhook([
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => $allowed,
            'max_connections' => Config::integer('telegram.webhook.max_connections', 40),
            'drop_pending_updates' => (bool) $this->option('drop-pending'),
        ]);

        $this->line('The webhook is set to '.TelegramException::scrub($url).' (updates: '.implode(', ', array_map(strval(...), $allowed)).').');

        return self::SUCCESS;
    }

    private function showWebhook(): int
    {
        $info = $this->bot()->getWebhookInfo();
        $errorAt = is_int($info['last_error_date'] ?? null)
            ? CarbonImmutable::createFromTimestamp($info['last_error_date'], 'Asia/Tashkent')->format('Y-m-d H:i:s T')
            : '—';
        $allowed = is_array($info['allowed_updates'] ?? null) ? implode(', ', array_map(strval(...), $info['allowed_updates'])) : '(Telegram\'s default)';

        $this->table(['Field', 'Value'], [
            ['url', TelegramException::scrub(is_string($info['url'] ?? null) ? $info['url'] : '')],
            ['pending_update_count', (string) (is_int($info['pending_update_count'] ?? null) ? $info['pending_update_count'] : 0)],
            ['last_error_date', $errorAt],
            ['last_error_message', TelegramException::scrub(is_string($info['last_error_message'] ?? null) ? $info['last_error_message'] : '—')],
            ['max_connections', (string) (is_int($info['max_connections'] ?? null) ? $info['max_connections'] : '—')],
            ['allowed_updates', $allowed],
        ]);

        return self::SUCCESS;
    }

    private function deleteWebhook(): int
    {
        $this->bot()->deleteWebhook(['drop_pending_updates' => (bool) $this->option('drop-pending')]);
        $this->line('The webhook is deleted.');

        return self::SUCCESS;
    }

    /** Resolved only after the environment check, so a refused run never builds a client. */
    private function bot(): TelegramBot
    {
        return $this->laravel->make(TelegramBot::class);
    }

    /**
     * Whether this run may touch a webhook: the application's environment and `app.env` both exactly `local`, or both
     * exactly `testing` under PHPUnit. Without a config cache `APP_ENV` comes from the shell, so `testing` alone proves
     * nothing on a server.
     */
    private function allowedEnvironment(): bool
    {
        $allowed = static::underPhpUnit() ? ['local', 'testing'] : ['local'];

        return in_array($this->laravel->environment(), $allowed, true) && in_array(Config::get('app.env'), $allowed, true);
    }

    /**
     * Whether the process is a PHPUnit run; the seam the tests override to see a run outside PHPUnit. The constants
     * come from PHPUnit's own binary and the parallel workers; Pest's binary defines neither, so an already loaded
     * `TestCase` counts too (`class_exists(…, false)` never autoloads: an artisan run has not loaded it).
     */
    protected static function underPhpUnit(): bool
    {
        return defined('PHPUNIT_COMPOSER_INSTALL')
            || defined('__PHPUNIT_PHAR__')
            || class_exists(TestCase::class, false);
    }

    /**
     * The host of a URL, lowercased and without a trailing dot, or `null` when there is none or it is not made only of
     * `a-z 0-9 . -` (a full-width dot, a space, a `%`, a non-ASCII letter): such a host is never compared, it is
     * refused.
     */
    private static function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $host = is_string($host) ? rtrim(strtolower($host), '.') : '';

        return preg_match(self::HOST_FORMAT, $host) === 1 ? $host : null;
    }

    /** @return list<string> */
    private static function protectedHosts(): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $host): string => rtrim(strtolower(trim((string) $host)), '.'),
            array_filter(Config::array('telegram.webhook.protected_hosts'), is_string(...)),
        )));
    }
}

<?php

namespace App\Console\Commands\Telegram;

use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/**
 * The webhook of a developer's own dev bot (WP-50, KV-TG-005, DEC-45): `set`, `info` or `delete`.
 *
 * - It runs only where both the application's environment and `app.env` are exactly `local` or `testing` (an
 *   allow-list: `Production`, `prod`, `staging2` or `--env=local` on a server whose `APP_ENV` says otherwise are all
 *   refused). Anything else is refused (exit 1) before the bot is resolved, so no request can leave: the webhooks of
 *   the server bots are set by the production track from the server.
 * - `set` refuses a blank secret, a URL with userinfo or a `%` in its host, a secret the webhook would refuse (not 32 to 256 characters of `A-Z a-z 0-9 _ -`,
 *   `VerifyTelegramSecretToken`), a URL that is not `https`, and a URL on a host of `telegram.webhook.protected_hosts`;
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

    /** The environments the command runs in: both the application's environment and `app.env` must be one of them. */
    public const array ENVIRONMENTS = ['local', 'testing'];

    /** The secret format the webhook accepts (`VerifyTelegramSecretToken`). */
    private const string SECRET_FORMAT = '/^[A-Za-z0-9_-]{32,256}$/D';

    protected $signature = 'telegram:webhook
        {action : set, info or delete}
        {--drop-pending : With set or delete, drop the updates Telegram still holds}';

    protected $description = 'Set, show or delete the webhook of a developer\'s own dev bot (refused on staging and production)';

    public function handle(): int
    {
        if (! in_array($this->laravel->environment(), self::ENVIRONMENTS, true) || ! in_array(Config::get('app.env'), self::ENVIRONMENTS, true)) {
            $this->error(self::REFUSAL);

            return self::FAILURE;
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
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? rtrim(strtolower($parts['host']), '.') : '';

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || $host === '') {
            $this->error('The webhook URL (TELEGRAM_WEBHOOK_URL) is not an https address.');

            return self::FAILURE;
        }

        if (isset($parts['user']) || isset($parts['pass']) || str_contains($host, '%')) {
            $this->error('The webhook URL (TELEGRAM_WEBHOOK_URL) has a user, a password or an encoded host: use a plain https host.');

            return self::FAILURE;
        }

        if (in_array($host, self::protectedHosts(), true)) {
            $this->error("The webhook URL (TELEGRAM_WEBHOOK_URL) points at a server host ({$host}): a dev machine never sets the webhook of a server.");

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

    /** @return list<string> */
    private static function protectedHosts(): array
    {
        return array_values(array_map(
            fn (mixed $host): string => rtrim(strtolower(trim((string) $host)), '.'),
            array_filter(Config::array('telegram.webhook.protected_hosts'), is_string(...)),
        ));
    }
}

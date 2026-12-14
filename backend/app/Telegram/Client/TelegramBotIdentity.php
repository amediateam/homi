<?php

namespace App\Telegram\Client;

use App\Enums\Telegram\TelegramBotKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use LogicException;

/**
 * Selects a Telegram bot's configuration without retaining its credentials (WP-50, extended by WP-59 for the main and
 * support bots).
 *
 * The token, webhook secrets and URLs are read from configuration on demand so nothing holding an identity can leak a
 * credential when serialised. `validateSupport()` fails boot closed on malformed or overlapping support settings.
 */
final class TelegramBotIdentity
{
    private const string TOKEN_FORMAT = '/^([1-9]\d{0,18}):[A-Za-z0-9_-]+$/D';

    /** The fixed webhook path for the support bot on the hook host. */
    public const string SUPPORT_PATH = '/telegram/support/webhook';

    /** The Bot API `secret_token` format enforced by HOMI: 32 to 256 characters of `A-Z a-z 0-9 _ -`. */
    public const string SECRET_FORMAT = '/^[A-Za-z0-9_-]{32,256}$/D';

    /**
     * Configuration keys that hold support bot credentials and must be scrubbed from exceptions, job errors and
     * Telescope diagnostics.
     *
     * @var list<string>
     */
    public const array SUPPORT_CREDENTIAL_KEYS = [
        'telegram.support.token',
        'telegram.support.webhook_secret',
        'telegram.support.webhook_secret_previous',
    ];

    public function __construct(public readonly TelegramBotKey $key = TelegramBotKey::Main) {}

    /** Builds an identity for the selected bot (defaults to `main`). */
    public static function for(TelegramBotKey $bot = TelegramBotKey::Main): self
    {
        return new self($bot);
    }

    /** Resolves the bot identity from the route's fixed `bot` default (`main` when absent). */
    public static function forRequest(Request $request): self
    {
        return self::for(TelegramBotKey::tryFromMixed($request->route('bot')) ?? TelegramBotKey::Main);
    }

    /** Resolves which configured bot owns the given numeric bot id, or null when neither does. */
    public static function keyForId(int $botId): ?TelegramBotKey
    {
        if ($botId <= 0) {
            return null;
        }

        return match ($botId) {
            self::for()->id() => TelegramBotKey::Main,
            self::for(TelegramBotKey::Support)->id() => TelegramBotKey::Support,
            default => null,
        };
    }

    /** Whether this identity selects the support bot. */
    public function isSupport(): bool
    {
        return $this->key->isSupport();
    }

    /** Configuration key of the selected bot's token. */
    public function tokenKey(): string
    {
        return $this->isSupport() ? 'telegram.support.token' : 'telegram.bot.token';
    }

    /** Environment variable name of the selected bot's token (for error messages, never values). */
    public function tokenEnv(): string
    {
        return $this->isSupport() ? 'TELEGRAM_SUPPORT_BOT_TOKEN' : 'TELEGRAM_BOT_TOKEN';
    }

    /** The numeric bot id derived from the configured token prefix, or `0` when blank or malformed. */
    public function id(): int
    {
        $token = Config::get($this->tokenKey());

        if (! is_string($token) || preg_match(self::TOKEN_FORMAT, $token, $match) !== 1) {
            return 0;
        }

        $id = filter_var($match[1], FILTER_VALIDATE_INT);

        return is_int($id) ? $id : 0;
    }

    /** The public username without `@`, or null when it is not configured. */
    public function username(): ?string
    {
        $username = Config::get($this->isSupport() ? 'telegram.support.username' : 'telegram.bot.username');

        if (! is_string($username)) {
            return null;
        }

        $username = ltrim(trim($username), '@');

        return $username === '' ? null : $username;
    }

    /** Configuration key for a webhook setting (`url`, `secret`, `secret_previous`, `secret_rotated_at`, …). */
    public function webhookKey(string $setting): string
    {
        if ($this->isSupport() && in_array($setting, ['url', 'secret', 'secret_previous', 'secret_rotated_at'], true)) {
            return 'telegram.support.'.($setting === 'secret_rotated_at' ? $setting : 'webhook_'.$setting);
        }

        return 'telegram.webhook.'.$setting;
    }

    /**
     * The update types this bot accepts and subscribes to.
     *
     * @return list<string>
     */
    public function allowedUpdates(): array
    {
        if ($this->isSupport()) {
            return ['message', 'my_chat_member'];
        }

        $types = Config::get('telegram.webhook.allowed_updates');

        return is_array($types) ? array_values(array_filter($types, is_string(...))) : [];
    }

    /** Whether the required configuration values for this bot are non-blank (token; plus URL and secret for support). */
    public function isConfigured(): bool
    {
        $keys = [$this->tokenKey()];

        if ($this->isSupport()) {
            $keys[] = $this->webhookKey('url');
            $keys[] = $this->webhookKey('secret');
        }

        foreach ($keys as $key) {
            $value = Config::get($key);

            if (! is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Validates support bot configuration at application boot.
     *
     * Whenever a support token is non-blank, it must carry a valid numeric bot id distinct from the main bot's.
     * Once all three required support settings (token, URL, secret) are non-blank, validates the webhook URL,
     * secret format, secret isolation across both bots' current and previous secrets, and the operator cap (at most 10).
     *
     * @throws LogicException
     */
    public static function validateSupport(): void
    {
        $support = self::for(TelegramBotKey::Support);
        $main = self::for();
        $token = Config::get($support->tokenKey());

        if (is_string($token) && trim($token) !== '') {
            if ($support->id() === 0) {
                throw new LogicException('TELEGRAM_SUPPORT_BOT_TOKEN must contain a valid numeric bot id and token.');
            }

            if ($support->id() === $main->id()) {
                throw new LogicException('The main and support bots must have different bot ids.');
            }
        }

        if (! $support->isConfigured()) {
            return;
        }

        $rawUrl = trim(Config::string($support->webhookKey('url')));
        $url = preg_match('/[^\x21-\x7e]/', $rawUrl) !== 0 || str_contains($rawUrl, '\\') ? false : parse_url($rawUrl);
        $host = Config::get('telegram.webhook.host');
        $mainUrl = Config::get('telegram.webhook.url');
        $mainPort = is_string($mainUrl) ? parse_url(trim($mainUrl), PHP_URL_PORT) : null;

        if (! is_array($url) || ! is_string($host) || $host === '' || $host === 'hook.invalid' || strtolower($url['host'] ?? '') !== $host
            || strtolower($url['scheme'] ?? '') !== 'https' || ($url['path'] ?? '') !== self::SUPPORT_PATH
            || ($url['port'] ?? null) !== $mainPort
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new LogicException('TELEGRAM_SUPPORT_WEBHOOK_URL must be an HTTPS URL on the hook host at '.self::SUPPORT_PATH.'.');
        }

        if (preg_match(self::SECRET_FORMAT, Config::string($support->webhookKey('secret'))) !== 1) {
            throw new LogicException('TELEGRAM_SUPPORT_WEBHOOK_SECRET must be 32 to 256 characters of A-Z a-z 0-9 _ -.');
        }

        if (self::sharesSecret($main->webhookSecrets(), $support->webhookSecrets())) {
            throw new LogicException('The main and support bots must have different webhook secrets, including previous secrets.');
        }

        $operators = Config::get('telegram.support.operator_ids', []);

        if (! is_array($operators) || count($operators) > 10) {
            throw new LogicException('TELEGRAM_SUPPORT_OPERATOR_IDS can contain at most 10 ids.');
        }
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private static function sharesSecret(#[\SensitiveParameter] array $left, #[\SensitiveParameter] array $right): bool
    {
        foreach ($left as $a) {
            foreach ($right as $b) {
                if (hash_equals($a, $b)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function webhookSecrets(): array
    {
        return array_values(array_filter([
            Config::get($this->webhookKey('secret')),
            Config::get($this->webhookKey('secret_previous')),
        ], fn (mixed $secret): bool => is_string($secret) && preg_match(self::SECRET_FORMAT, $secret) === 1));
    }
}

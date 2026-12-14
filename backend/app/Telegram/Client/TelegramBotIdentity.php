<?php

namespace App\Telegram\Client;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use LogicException;

/** Selects a bot's configuration without retaining its credentials. */
final class TelegramBotIdentity
{
    private const string TOKEN_FORMAT = '/^([1-9]\d{0,18}):[A-Za-z0-9_-]+$/D';

    public const string SUPPORT_PATH = '/telegram/support/webhook';

    public const string SECRET_FORMAT = '/^[A-Za-z0-9_-]{32,256}$/D';

    public const array SUPPORT_CREDENTIAL_KEYS = [
        'telegram.support.token',
        'telegram.support.webhook_secret',
        'telegram.support.webhook_secret_previous',
    ];

    public function __construct(public readonly string $key = 'main')
    {
        if (! self::validKey($key)) {
            throw new InvalidArgumentException('The Telegram bot must be main or support.');
        }
    }

    public static function validKey(mixed $bot): bool
    {
        return $bot === 'main' || $bot === 'support';
    }

    public static function for(string $bot = 'main'): self
    {
        return new self($bot);
    }

    public static function forRequest(Request $request): self
    {
        return self::for($request->route('bot') === 'support' ? 'support' : 'main');
    }

    public static function keyForId(int $botId): ?string
    {
        if ($botId <= 0) {
            return null;
        }

        return match ($botId) {
            self::for()->id() => 'main',
            self::for('support')->id() => 'support',
            default => null,
        };
    }

    public function isSupport(): bool
    {
        return $this->key === 'support';
    }

    public function tokenKey(): string
    {
        return $this->isSupport() ? 'telegram.support.token' : 'telegram.bot.token';
    }

    public function tokenEnv(): string
    {
        return $this->isSupport() ? 'TELEGRAM_SUPPORT_BOT_TOKEN' : 'TELEGRAM_BOT_TOKEN';
    }

    public function id(): int
    {
        $token = Config::get($this->tokenKey());

        if (! is_string($token) || preg_match(self::TOKEN_FORMAT, $token, $match) !== 1) {
            return 0;
        }

        $id = filter_var($match[1], FILTER_VALIDATE_INT);

        return is_int($id) ? $id : 0;
    }

    /** The public username without @, or null when it is not configured. */
    public function username(): ?string
    {
        $username = Config::get($this->isSupport() ? 'telegram.support.username' : 'telegram.bot.username');

        if (! is_string($username)) {
            return null;
        }

        $username = ltrim(trim($username), '@');

        return $username === '' ? null : $username;
    }

    public function webhookKey(string $setting): string
    {
        if ($this->isSupport() && in_array($setting, ['url', 'secret', 'secret_previous', 'secret_rotated_at'], true)) {
            return 'telegram.support.'.($setting === 'secret_rotated_at' ? $setting : 'webhook_'.$setting);
        }

        return 'telegram.webhook.'.$setting;
    }

    /** @return list<string> */
    public function allowedUpdates(): array
    {
        if ($this->isSupport()) {
            return ['message', 'my_chat_member'];
        }

        $types = Config::get('telegram.webhook.allowed_updates');

        return is_array($types) ? array_values(array_filter($types, is_string(...))) : [];
    }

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

    public static function validateSupport(): void
    {
        $support = self::for('support');

        if (! $support->isConfigured()) {
            return;
        }

        $main = self::for();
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

        if ($support->id() === 0) {
            throw new LogicException('TELEGRAM_SUPPORT_BOT_TOKEN must contain a valid numeric bot id and token.');
        }

        if ($support->id() === $main->id()) {
            throw new LogicException('The main and support bots must have different bot ids.');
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

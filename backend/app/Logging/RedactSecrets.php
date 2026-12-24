<?php

namespace App\Logging;

use App\Services\Listings\PhoneMasker;
use Illuminate\Support\Facades\Config;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Keeps secrets and personal data out of the log (WP-70, SEC-REQ-013, SEC-REQ-047). `AddRedaction` puts it on every
 * channel twice: as a processor over the message, the context and the extra data, and inside `RedactingFormatter` over
 * the finished text, the only place where the message and the trace of an exception can be read.
 *
 * | What                                                             | How it is found                            |
 * | ---------------------------------------------------------------- | ------------------------------------------ |
 * | the configured secrets (`SECRET_SETTINGS`, the keys of `ai.php`) | by value, also URL-encoded, read once      |
 * | bot tokens, bearer values, Sanctum tokens, `initData`            | by shape                                   |
 * | `initData`, contacts, message texts, credentials in an array     | by key (`SENSITIVE_KEYS`), whatever is in it |
 * | phones                                                           | the patterns of `PhoneMasker`              |
 *
 * It is the last line, not the rule: code still never logs such a value. A text it cannot read is dropped, and a
 * failure of its own never reaches the caller.
 */
final class RedactSecrets implements ProcessorInterface
{
    public const string REDACTED = '[redacted]';

    private const string PHONE = '[phone]';

    private const string UNREADABLE = '[redacted: unreadable text]';

    /** A shorter configured value is no secret worth the words it would blank (a local password `homi`). */
    private const int MIN_SECRET_LENGTH = 12;

    private const int MAX_DEPTH = 8;

    /** @var list<string> the settings whose values never reach a log */
    private const array SECRET_SETTINGS = [
        'analytics.posthog.personal_api_key',
        'analytics.posthog.project_key',
        'app.key',
        'contacts.author_key_secret',
        'contacts.call_link_signing_key',
        'contacts.call_link_signing_key_previous',
        'database.connections.pgsql.password',
        'database.redis.default.password',
        'erasure.subject_key',
        'filesystems.disks.s3.secret',
        'filesystems.disks.s3_private.secret',
        'filesystems.disks.s3_public.secret',
        'filesystems.disks.s3_tmp.secret',
        'legacy.service_key',
        'mail.mailers.smtp.password',
        'meta_ads.access_token',
        'metrics.token',
        'owner.shown_point.secret',
        'reverb.apps.apps.0.secret',
        'services.slack.notifications.bot_user_oauth_token',
        'telegram.bot.token',
        'telegram.phone_hmac_pepper',
        'telegram.support.token',
        'telegram.support.webhook_secret',
        'telegram.support.webhook_secret_previous',
        'telegram.updates.encryption_key',
        'telegram.webhook.secret',
        'telegram.webhook.secret_previous',
    ];

    /** @var list<string> the keys whose values are dropped whole, in lower case without `_` and `-` */
    private const array SENSITIVE_KEYS = [
        'accesstoken', 'apikey', 'authorization', 'caption', 'contact', 'cookie', 'fbclid', 'initdata', 'password',
        'phone', 'phonenumber', 'secret', 'setcookie', 'text', 'tgwebappdata', 'voice', 'xtelegrambotapisecrettoken',
    ];

    /** @var array<string, string> pattern => replacement, in this order */
    private const array SHAPES = [
        '~\b(?:bot)?\d{6,}(?::|%(?:25)*3A)[A-Za-z0-9_-]{20,}~i' => 'bot'.self::REDACTED,
        '~\b(initData|init_data|tgWebAppData)(["\']?\s*(?:=>|[=:])\s*["\']?)[^\s"\'&]+~i' => '$1$2'.self::REDACTED,
        '~(?<![^\s"\'<>])[^\s"\'<>]*?auth_date(?:=|%(?:25)*3D)[^\s"\'<>]*+~i' => self::REDACTED,
        '~\b(Bearer|Basic)\s+[A-Za-z0-9._\~+/|=-]{8,}~i' => '$1 '.self::REDACTED,
        '~\b\d+\|[A-Za-z0-9_]{40,}~' => self::REDACTED,
        '~\b(fbclid(?:=|%(?:25)*3D))[A-Za-z0-9_-]+~i' => '$1'.self::REDACTED,
        '~"(contact|text|caption|voice|phone|phone_number)"(\s*:\s*)(?:"(?:[^"\\\\]++|\\\\.)*+"|\{[^{}]*+\})~i' => '"$1"$2"'.self::REDACTED.'"',
    ];

    /** @var array<string, string>|null configured secret => replacement */
    private ?array $secrets = null;

    public function __invoke(LogRecord $record): LogRecord
    {
        try {
            return $record->with(
                message: $this->text($record->message),
                context: $this->values($record->context),
                extra: $this->values($record->extra),
            );
        } catch (Throwable $failure) {
            return $record->with(message: self::UNREADABLE, context: ['redaction_failure' => $failure::class], extra: []);
        }
    }

    /** The text without the secrets, tokens, `initData` and phones it held. */
    public function text(#[\SensitiveParameter] string $text): string
    {
        if ($text === '') {
            return '';
        }

        $text = strtr(mb_scrub($text, 'UTF-8'), $this->secrets ??= self::configuredSecrets());
        $text = preg_replace(array_keys(self::SHAPES), array_values(self::SHAPES), $text);

        return ($text === null ? null : PhoneMasker::replaceNumbers($text, fn (): string => self::PHONE)) ?? self::UNREADABLE;
    }

    /**
     * An array with every sensitive key emptied and every text cleaned. An object stays as it is: the formatter writes
     * it, and its text is cleaned there.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function values(#[\SensitiveParameter] array $values, int $depth = 0): array
    {
        $clean = [];

        foreach ($values as $key => $value) {
            $clean[$key] = match (true) {
                $value === null, is_bool($value) => $value,
                is_string($key) && self::isSensitive($key) => self::REDACTED,
                is_string($value) => $this->text($value),
                is_array($value) => $depth < self::MAX_DEPTH ? $this->values($value, $depth + 1) : self::REDACTED,
                default => $value,
            };
        }

        return $clean;
    }

    private static function isSensitive(string $key): bool
    {
        return in_array(str_replace(['_', '-'], '', strtolower($key)), self::SENSITIVE_KEYS, true);
    }

    /** @return array<string, string> */
    private static function configuredSecrets(): array
    {
        $values = array_map(static fn (string $setting): mixed => Config::get($setting), self::SECRET_SETTINGS);

        array_push($values, ...array_values(Config::array('app.previous_keys', [])));

        foreach (Config::array('ai.providers', []) as $provider) {
            $values[] = is_array($provider) ? ($provider['key'] ?? null) : null;
        }

        $secrets = [];

        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }

            $value = (string) preg_replace('/^base64:/', '', trim($value));

            if (strlen($value) >= self::MIN_SECRET_LENGTH) {
                $secrets[$value] = self::REDACTED;
                $secrets[rawurlencode($value)] = self::REDACTED;
            }
        }

        return $secrets;
    }
}

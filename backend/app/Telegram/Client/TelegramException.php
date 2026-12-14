<?php

namespace App\Telegram\Client;

use App\Enums\Telegram\TelegramBotKey;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\MessageCantBeEdited;
use App\Telegram\Client\Exceptions\MessageNotFound;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\Exceptions\QueryTooOld;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\TransportError;
use App\Telegram\Client\Exceptions\Unauthorized;
use Illuminate\Container\Container;
use RuntimeException;

/**
 * A Bot API call that did not succeed (WP-43, moved and grown into a hierarchy by WP-50): Telegram's `error_code` and
 * `description`, or a call that was never answered (not configured, a timeout, a connection error, an answer that is
 * not the Bot API's). Callers branch on the subclasses of `Exceptions\` (`fromAnswer()` picks one; table in
 * `docs/infrastructure/telegram-webhook.md`); this class itself stands for a call that was not sent and for an answer
 * no subclass names (another `403`, a `409`, a `2xx` that is not a Bot API answer).
 *
 * The bot token is in the request path, so every text here is scrubbed (`scrub()`): any token-shaped text, the
 * configured token and webhook secrets, and every run of seven or more digits (a chat id, a phone) are replaced, and no
 * exception of the HTTP client is ever chained: their messages quote the address. Messages are built from the method
 * name and Telegram's `description` only.
 *
 * Not an `ApiException`: a caller decides what a failed call means for its method (`ShareService` answers `502
 * share_failed`).
 */
class TelegramException extends RuntimeException
{
    /**
     * A token as Telegram issues it (`<bot id>:<secret>`), with or without the `bot` prefix of the request path, its
     * colon plain or URL-encoded once or more (`%3A`, `%253A`, …, either case).
     */
    private const string TOKEN_PATTERN = '/(?:bot)?\d{3,}(?::|%(?:25)*3A)[A-Za-z0-9_-]{8,}/i';

    /** The longest wait a `retry_after` may ask for, in seconds. */
    public const int MAX_RETRY_AFTER = 3600;

    /** The configured values no text may quote. */
    private const array SECRET_KEYS = ['telegram.bot.token', 'telegram.webhook.secret', 'telegram.webhook.secret_previous', ...TelegramBotIdentity::SUPPORT_CREDENTIAL_KEYS];

    /** The longest description kept. */
    private const int MAX_DESCRIPTION = 300;

    /** The `403` descriptions of a chat that cannot be written to any more, lower-cased. */
    private const array UNREACHABLE = ['bot was blocked by the user', 'user is deactivated', 'bot was kicked'];

    /** The `400` descriptions with their own class, lower-cased. */
    private const array BAD_REQUESTS = [
        'message is not modified' => MessageNotModified::class,
        'message to edit not found' => MessageNotFound::class,
        "message can't be edited" => MessageCantBeEdited::class,
        'query is too old' => QueryTooOld::class,
    ];

    public readonly string $description;

    final public function __construct(
        public readonly string $method,
        #[\SensitiveParameter] string $description,
        public readonly ?int $errorCode = null,
        private readonly ?int $retryAfter = null,
        public readonly bool $configurationMissing = false,
    ) {
        $this->description = mb_substr(self::scrub($description), 0, self::MAX_DESCRIPTION);

        parent::__construct(self::scrub("The Bot API method {$method} failed".($errorCode === null ? '' : " ({$errorCode})").": {$this->description}"));
    }

    /**
     * The `parameters.retry_after` of the answer, between 1 and `MAX_RETRY_AFTER` seconds, or `null` when Telegram named
     * none. The only reader of the raw value; `TooManyRequests::retryAfter()` gives its default instead of `null`.
     */
    public function retryAfter(): ?int
    {
        return $this->retryAfter === null ? null : max(1, min(self::MAX_RETRY_AFTER, $this->retryAfter));
    }

    /**
     * The exception of a Telegram answer (WP-50): by `error_code` (else the HTTP status), and for a `400` or a `403` by
     * the description.
     *
     * | Answer | Class |
     * | ------ | ----- |
     * | `429` | `TooManyRequests` |
     * | `403` blocked, deactivated, kicked | `ChatUnreachable` (any other `403`: this class) |
     * | `400` not modified / to edit not found / can't be edited / query is too old | their own class |
     * | `400` chat not found (support) | `ChatUnreachable` |
     * | any other `400` | `BadRequest` |
     * | `401`, `404` | `Unauthorized` |
     * | `5xx` | `ServerError` |
     * | anything else | this class |
     */
    public static function fromAnswer(string $method, #[\SensitiveParameter] string $description, ?int $code, ?int $retryAfter, TelegramBotKey $bot = TelegramBotKey::Main): self
    {
        $lower = strtolower($description);

        if ($code === 400 && $bot === TelegramBotKey::Support && str_contains($lower, 'chat not found')) {
            return new ChatUnreachable($method, 'destination is unreachable', $code);
        }

        $kept = $bot === TelegramBotKey::Support ? 'Telegram refused the request' : self::firstTwoParts(self::scrub($description));

        $class = match (true) {
            $code === 429 => TooManyRequests::class,
            $code === 403 => self::contains($lower, self::UNREACHABLE) ? ChatUnreachable::class : self::class,
            $code === 400 => self::badRequestOf($lower),
            $code === 401, $code === 404 => Unauthorized::class,
            $code !== null && $code >= 500 && $code <= 599 => ServerError::class,
            default => self::class,
        };

        return new $class($method, $kept, $code, $retryAfter);
    }

    /**
     * A Telegram description up to its second colon or its first `"` or `«`, whichever comes first (`Bad Request:
     * can't parse entities: …` keeps `Bad Request: can't parse entities`, `Bad Request: Wrong text "Ivan: …"` keeps
     * `Bad Request: Wrong text`): what follows names the offending part of the request — a quoted fragment of the
     * text, an offset, a number — which is the user's data, not the reason. An apostrophe does not cut (`can't`).
     */
    private static function firstTwoParts(#[\SensitiveParameter] string $description): string
    {
        $first = strpos($description, ':');
        $cuts = array_filter([
            $first === false ? false : strpos($description, ':', $first + 1),
            strpos($description, '"'),
            strpos($description, '«'),
        ], is_int(...));

        return trim($cuts === [] ? $description : substr($description, 0, min($cuts)));
    }

    /** The call was not sent: no usable bot token or Bot API address is configured. */
    public static function notConfigured(string $method, string $what): self
    {
        return new self($method, "not sent: {$what}", configurationMissing: true);
    }

    /**
     * The call was sent and not answered: a timeout or a connection error, named by its class and by the address with
     * the token replaced (`<origin>/bot***<rest>`), never by the HTTP client's message.
     */
    public static function transport(string $method, string $failure, string $redactedUrl = ''): TransportError
    {
        return new TransportError($method, 'not answered: '.class_basename($failure).($redactedUrl === '' ? '' : " ({$redactedUrl})"));
    }

    /**
     * The `result` label of `telegram_send_total` for this failure: `429`, `403`, `401` (also a `404`), `5xx`, `400`
     * (any other `4xx`), or `transport` (not answered, or an answer that is not the Bot API's).
     */
    public function metricResult(): string
    {
        $code = $this->errorCode;

        return match (true) {
            $this instanceof TransportError, $code === null => 'transport',
            $code === 429 => '429',
            $code === 403 => '403',
            $code === 401, $code === 404 => '401',
            $code >= 500 && $code <= 599 => '5xx',
            $code >= 400 && $code <= 499 => '400',
            default => 'transport',
        };
    }

    /**
     * The text with every token-shaped value (also URL-encoded, once or more) replaced by `bot***`, the configured token
     * and webhook secrets, as they are, URL-encoded and double-encoded, by `***`, and every run of seven or more digits (a chat id, a user id, a
     * phone) by `***`.
     */
    public static function scrub(#[\SensitiveParameter] string $text): string
    {
        $text = (string) preg_replace(self::TOKEN_PATTERN, 'bot***', $text);
        $container = Container::getInstance();

        if ($container->bound('config')) {
            foreach (self::SECRET_KEYS as $key) {
                $secret = $container->make('config')->get($key);

                if (is_string($secret) && strlen(trim($secret)) >= 8) {
                    $text = str_ireplace([trim($secret), rawurlencode(trim($secret)), rawurlencode(rawurlencode(trim($secret)))], '***', $text);
                }
            }
        }

        return (string) preg_replace('/\d{7,}/', '***', $text);
    }

    /** @param  list<string>  $needles */
    private static function contains(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @return class-string<self> */
    private static function badRequestOf(string $lower): string
    {
        foreach (self::BAD_REQUESTS as $needle => $class) {
            if (str_contains($lower, $needle)) {
                return $class;
            }
        }

        return BadRequest::class;
    }
}

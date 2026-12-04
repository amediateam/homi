<?php

namespace App\Telegram\Client;

use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\Exceptions\Unauthorized;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The one way HOMI's servers call the Telegram Bot API (WP-43's minimal client, moved here and grown by WP-50):
 * `POST {telegram.http.base_url}/bot<token>/<method>` with a JSON body (multipart when files are given), and
 * `GET {base_url}/file/bot<token>/<path>` for a download, with the timeouts of `telegram.http` and no redirect.
 *
 * - **Retries.** `telegram.http.retries` more attempts (2), only after a connection error or a `5xx`, 200 ms × the
 *   attempt apart; never after a `429` (no sleep either: an interactive reply decides with
 *   `TooManyRequests::fitsInteractiveWait()`, a bulk sender releases its job, WP-57) and never after any other answer.
 *   `withoutRetries()` gives a client that sends once (the share of WP-43).
 * - **Errors.** Every failure is a `TelegramException` of the class `TelegramException::fromAnswer()` picks, or a
 *   `TransportError` when nothing usable came back.
 * - **Metrics.** Each call that was sent counts `telegram_send_total{method,result}` once, with its final result:
 *   `ok`, `429`, `403`, `400`, `401`, `5xx` or `transport`. The method is a Bot API method name, never an id.
 *
 * The token is a secret in the request path (SEC-REQ-013). It is read from the configuration at each call, never held
 * by the client (a serialised client holds only its retry setting). A blank or malformed `telegram.bot.token`, and an
 * address that is not a bare origin (`baseUrlProblem()`), fail closed before anything is sent; outside `local` and
 * `testing` the token goes only to an `https` address, and no text that leaves this class quotes it —
 * `TelegramException` scrubs every message, and whatever the HTTP client throws while sending (its exceptions quote
 * the address) is never chained or logged: it becomes a `TransportError` with the address rewritten to `/bot***` + `/`.
 * Telescope keeps no entry of a request to `host()` and Pulse groups its address without the token
 * (`TelescopeServiceProvider`, `config/pulse.php`).
 */
final readonly class TelegramClient
{
    /** The Bot API's own address when `telegram.http.base_url` is blank. */
    public const string DEFAULT_BASE_URL = 'https://api.telegram.org';

    /** The pause before a retry, times the attempt that failed. */
    public const int RETRY_DELAY_MS = 200;

    /** The most retries the configuration may ask for. */
    private const int MAX_RETRIES = 5;

    /** A token as Telegram issues it: the bot id, a colon and the secret. */
    private const string TOKEN_FORMAT = '/^\d+:[A-Za-z0-9_-]+$/D';

    /** A `file_path` of `getFile`: relative segments of `A-Z a-z 0-9 _ . -`, none of them `.` or `..`. */
    private const string FILE_PATH_FORMAT = '#^(?!\.{1,2}(?:/|$))[A-Za-z0-9_.-]+(?:/(?!\.{1,2}(?:/|$))[A-Za-z0-9_.-]+)*$#D';

    /**
     * A byte of the Bot API address outside printable ASCII (`\x21`…`\x7e`): a space, a control character, and every
     * byte of a non-ASCII character (a non-breaking space, a Cyrillic letter, a full-width dot) or of invalid UTF-8.
     * Byte-wise, without `/u`, so a value that is not UTF-8 matches instead of failing the match.
     */
    private const string NOT_PRINTABLE_ASCII = '/[^\x21-\x7e]/';

    /** The whitespace trimmed from both ends of the configured address: ASCII only (PHP's `trim()` default). */
    private const string ASCII_WHITESPACE = " \t\n\r\0\x0B";

    public function __construct(private Factory $http, private BotMetrics $metrics, private ?int $retries = null) {}

    /** The same client, sending each call once whatever `telegram.http.retries` says. */
    public function withoutRetries(): self
    {
        return new self($this->http, $this->metrics, 0);
    }

    /**
     * Calls a Bot API method and answers its `result`: an object, a list or `true`, as the method documents.
     *
     * @param  array<string, mixed>  $params  the method's parameters as the Bot API names them, sent as the JSON body
     *                                        (or as multipart fields, nested values JSON-encoded): chat ids and texts,
     *                                        so `#[\SensitiveParameter]` and no stack trace shows them
     * @param  array<string, string|array{contents: string, filename?: string}>  $files  files to upload by field
     *                                                                                   name (`photo`, or a name an
     *                                                                                   `attach://` value refers to)
     *
     * @throws TelegramException when the call is not configured, not answered, or answered with `ok: false`, a status
     *                           that is not `2xx`, or no `result`
     */
    public function call(string $method, #[\SensitiveParameter] array $params = [], #[\SensitiveParameter] array $files = []): mixed
    {
        if (preg_match('/^[A-Za-z]+$/D', $method) !== 1) {
            throw new LogicException('A Bot API method is a word.');
        }

        $problem = self::problem();

        if ($problem !== null) {
            throw TelegramException::notConfigured($method, $problem);
        }

        $token = self::configuredToken();
        $attempts = 1 + $this->retryCount();

        for ($attempt = 1; ; $attempt++) {
            try {
                $request = $this->request();

                if ($files === [] && $params === []) {
                    $response = $request->withBody('{}', 'application/json')->post(self::path($token, $method));
                } elseif ($files === []) {
                    $response = $request->asJson()->post(self::path($token, $method), $params);
                } else {
                    foreach ($files as $name => $file) {
                        $request = is_array($file)
                            ? $request->attach($name, $file['contents'], $file['filename'] ?? $name)
                            : $request->attach($name, $file, $name);
                    }

                    $response = $request->asMultipart()->post(self::path($token, $method), self::multipart($params));
                }
            } catch (Throwable $failure) {
                if ($failure instanceof ConnectionException && $attempt < $attempts) {
                    $this->pause($attempt);

                    continue;
                }

                $this->count($method, 'transport');

                throw TelegramException::transport($method, $failure::class, self::redactedUrl($method));
            }

            if ($response->serverError() && $attempt < $attempts) {
                $this->pause($attempt);

                continue;
            }

            break;
        }

        try {
            $result = $this->result($response, $method, $token);
        } catch (TelegramException $failure) {
            $this->count($method, $failure->metricResult());

            throw $failure;
        }

        $this->count($method, 'ok');

        return $result;
    }

    /**
     * Downloads a file by the `file_path` of `getFile` and answers its bytes. Retries as `call()`.
     *
     * @throws InvalidArgumentException when the path is not a relative file path of the Bot API
     * @throws TelegramException when the download is not configured, not answered or not `2xx`
     */
    public function downloadFile(string $filePath): string
    {
        if (preg_match(self::FILE_PATH_FORMAT, $filePath) !== 1) {
            throw new InvalidArgumentException('A Bot API file path is relative and made of letters, digits, _ . - and /.');
        }

        $problem = self::problem();

        if ($problem !== null) {
            throw TelegramException::notConfigured('downloadFile', $problem);
        }

        $token = self::configuredToken();
        $attempts = 1 + $this->retryCount();

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->request()->get(self::filePath($token, $filePath));
            } catch (Throwable $failure) {
                if ($failure instanceof ConnectionException && $attempt < $attempts) {
                    $this->pause($attempt);

                    continue;
                }

                $this->count('downloadFile', 'transport');

                throw TelegramException::transport('downloadFile', $failure::class, rtrim(self::baseUrl(), '/').'/file/bot***/');
            }

            if ($response->serverError() && $attempt < $attempts) {
                $this->pause($attempt);

                continue;
            }

            break;
        }

        if (! $response->successful()) {
            $status = $response->status();
            [$failure, $label] = match (true) {
                $status === 401 => [new Unauthorized('downloadFile', 'the file could not be downloaded', $status), '401'],
                $response->serverError() => [new ServerError('downloadFile', 'the file could not be downloaded', $status), '5xx'],
                default => [new BadRequest('downloadFile', 'the file could not be downloaded', $status), '400'],
            };
            $this->count('downloadFile', $label);

            throw $failure;
        }

        $this->count('downloadFile', 'ok');

        return $response->body();
    }

    /**
     * The `result` of a successful answer; anything else as the `TelegramException` of `fromAnswer()`: Telegram's
     * error code (else the HTTP status), its description without the token, and `parameters.retry_after` when
     * Telegram names one. The response is `#[\SensitiveParameter]`: its effective address and transfer stats hold the
     * token, its body may.
     */
    private function result(#[\SensitiveParameter] Response $response, string $method, #[\SensitiveParameter] string $token): mixed
    {
        try {
            $answer = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $answer = null;
        }

        if (! is_array($answer)) {
            throw TelegramException::fromAnswer($method, 'an answer that is not a Bot API object', $response->successful() ? null : $response->status(), null);
        }

        if ($response->successful() && ($answer['ok'] ?? null) === true) {
            return array_key_exists('result', $answer) ? $answer['result'] : throw new TelegramException($method, 'an answer without a result', $response->status());
        }

        $parameters = is_array($answer['parameters'] ?? null) ? $answer['parameters'] : [];
        $description = is_string($answer['description'] ?? null) ? $answer['description'] : 'no description';

        throw TelegramException::fromAnswer(
            $method,
            str_replace($token, '***', $description),
            is_int($answer['error_code'] ?? null) ? $answer['error_code'] : $response->status(),
            is_int($parameters['retry_after'] ?? null) ? $parameters['retry_after'] : null,
        );
    }

    /**
     * Why no call can be sent, or `null` when the bot token and the Bot API address are usable: the names of the env
     * values at fault, never a value. `ShareService` asks it before it reads anything for a share.
     */
    public static function problem(): ?string
    {
        if (preg_match(self::TOKEN_FORMAT, self::configuredToken()) !== 1) {
            return 'TELEGRAM_BOT_TOKEN is blank or malformed';
        }

        return self::baseUrlProblem();
    }

    /**
     * The host of the Bot API address, lower-cased as the HTTP client writes it, or `null` when the address has none
     * or has a byte outside printable ASCII (`problem()` refuses it, so no call goes there); the address is trimmed of
     * ASCII whitespace only, before that check. `TelescopeServiceProvider` keeps no request to it.
     */
    public static function host(): ?string
    {
        $base = self::configuredBaseUrl();
        $host = preg_match(self::NOT_PRINTABLE_ASCII, $base) === 0 ? parse_url($base, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /** @return array<string, mixed> nothing: the HTTP factory and the metrics are resolved again, the token is never held */
    public function __serialize(): array
    {
        return ['retries' => $this->retries];
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        $this->http = app(Factory::class);
        $this->metrics = app(BotMetrics::class);
        $this->retries = is_int($data['retries'] ?? null) ? $data['retries'] : null;
    }

    private function request(): PendingRequest
    {
        return $this->http->createPendingRequest()
            ->baseUrl(self::baseUrl())
            ->timeout(self::seconds('telegram.http.timeout', 15))
            ->connectTimeout(self::seconds('telegram.http.connect_timeout', 5))
            ->withoutRedirecting()
            ->acceptJson()
            ->withUserAgent('homi-api');
    }

    private function retryCount(): int
    {
        if ($this->retries !== null) {
            return max(0, min(self::MAX_RETRIES, $this->retries));
        }

        $configured = Config::get('telegram.http.retries');

        return is_numeric($configured) ? max(0, min(self::MAX_RETRIES, (int) $configured)) : 0;
    }

    private function pause(int $attempt): void
    {
        Sleep::usleep(self::RETRY_DELAY_MS * 1000 * $attempt);
    }

    private function count(string $method, string $result): void
    {
        $this->metrics->increment('telegram_send_total', ['method' => $method, 'result' => $result]);
    }

    /**
     * The parameters as multipart fields: scalars as text (`true` / `false` for booleans), arrays as JSON, as the Bot
     * API reads a multipart request; `null` values are left out.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    private static function multipart(#[\SensitiveParameter] array $params): array
    {
        $fields = [];

        foreach ($params as $name => $value) {
            if ($value === null) {
                continue;
            }

            $fields[$name] = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                is_scalar($value) => (string) $value,
                default => throw new InvalidArgumentException("The parameter {$name} is not a Bot API value."),
            };
        }

        return $fields;
    }

    /** The address of a call with the token replaced, for a `TransportError`. */
    private static function redactedUrl(string $method): string
    {
        return rtrim(self::baseUrl(), '/')."/bot***/{$method}";
    }

    /** The configured bot token, trimmed (`problem()` checks its form). */
    private static function configuredToken(): string
    {
        $token = Config::get('telegram.bot.token');

        return is_string($token) ? trim($token) : '';
    }

    /** The configured Bot API address, trimmed of ASCII whitespace at both ends, else Telegram's own. */
    private static function configuredBaseUrl(): string
    {
        $configured = Config::get('telegram.http.base_url');
        $configured = is_string($configured) ? trim($configured, self::ASCII_WHITESPACE) : '';

        return $configured !== '' ? $configured : self::DEFAULT_BASE_URL;
    }

    /**
     * Why the Bot API address is not usable, or `null`: it must be a bare origin — `https` (plain `http` only in
     * `local` and `testing`), a host, no user or password, no query or fragment, a port 1…65535 when one is given, no
     * path but `/`, and no backslash and no byte outside printable ASCII (`NOT_PRINTABLE_ASCII`: a space, a control
     * character, any non-ASCII character such as a non-breaking space) once ASCII whitespace is trimmed from both ends —
     * since the token travels in its path. A port over 65 535 is no address to `parse_url()` already.
     */
    private static function baseUrlProblem(): ?string
    {
        $base = self::configuredBaseUrl();
        $parts = preg_match(self::NOT_PRINTABLE_ASCII, $base) !== 0 || str_contains($base, '\\') ? false : parse_url($base);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';

        if (! is_array($parts)
            || ! in_array($scheme, ['https', 'http'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] < 1)
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return 'TELEGRAM_API_BASE_URL is not a Bot API address';
        }

        if ($scheme !== 'https' && ! app()->environment(['local', 'testing'])) {
            return 'TELEGRAM_API_BASE_URL is not https';
        }

        return null;
    }

    /** The Bot API address without its trailing `/`; `problem()` has checked it. */
    private static function baseUrl(): string
    {
        return rtrim(self::configuredBaseUrl(), '/');
    }

    private static function path(#[\SensitiveParameter] string $token, string $method): string
    {
        return "bot{$token}/{$method}";
    }

    private static function filePath(#[\SensitiveParameter] string $token, string $filePath): string
    {
        return "file/bot{$token}/{$filePath}";
    }

    /** A positive number of seconds from the configuration, else the default (a blank env value casts to 0). */
    private static function seconds(string $key, int $default): int
    {
        $value = Config::get($key);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }
}

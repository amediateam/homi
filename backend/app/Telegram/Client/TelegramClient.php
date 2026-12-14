<?php

namespace App\Telegram\Client;

use App\Enums\Telegram\TelegramBotKey;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\TransportError;
use App\Telegram\Client\Exceptions\Unauthorized;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Throwable;

/**
 * The one way HOMI's servers call the Telegram Bot API (WP-43's minimal client, moved here and grown by WP-50):
 * `POST {telegram.http.base_url}/bot<token>/<method>` with a JSON body (multipart when files are given), and
 * `GET {base_url}/file/bot<token>/<path>` for a download, with the timeouts of `telegram.http` and no redirect.
 *
 * - **Retries** (`send()`). At most `telegram.http.retries` more attempts (2), all within `telegram.http.retry_budget`
 *   (22 s, below a job's 25; one request's timeout never exceeds it): a connection error or a `5xx` only for a method
 *   that is safe to repeat (`repeatable()`),
 *   200 ms × the attempt apart; a `429` of any method after its `retry_after` when that is within
 *   `telegram.http.max_retry_after` (5 s); never after any other answer. A `429` that does not fit is thrown at once
 *   (`TooManyRequests`; a bulk sender releases its job, WP-57). `withoutRetries()` gives a client that sends once
 *   (the share of WP-43, and every bulk sender).
 * - **Body.** Encoded before the first attempt: a value JSON cannot hold is an `InvalidArgumentException`, nothing is
 *   sent and nothing is counted.
 * - **Errors.** Every failure is a `TelegramException` of the class `TelegramException::fromAnswer()` picks, or a
 *   `TransportError` when nothing usable came back.
 * - **Metrics.** Each call that was sent counts `telegram_send_total{method,result}` once, with its final result:
 *   `ok`, `429`, `403`, `400`, `401`, `5xx` or `transport`. The method is a Bot API method name, never an id.
 *
 * The token is a secret in the request path (SEC-REQ-013). It is read from the configuration at each call, never held
 * by the client (a serialised client holds its bot selector and retry setting). A blank or malformed selected token, and an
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

    /** The `delete…` methods sent once: a repeat after a delete that went through fails as "not found". */
    private const array DELETES_ONCE = ['deleteMessage', 'deleteMessages'];

    /** The pause before a retry, times the attempt that failed. */
    public const int RETRY_DELAY_MS = 200;

    /** The most retries the configuration may ask for. */
    private const int MAX_RETRIES = 5;

    private const array PROFILE_METHODS = [
        'getMe', 'getMyName', 'getMyDescription', 'getMyShortDescription', 'getMyCommands', 'getChatMenuButton',
        'setMyName', 'setMyDescription', 'setMyShortDescription', 'setMyCommands', 'setChatMenuButton', 'setMySettings',
    ];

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

    /**
     * @param  (Closure(): void)|null  $beforeCall
     * @param  (Closure(mixed): void)|null  $onAccepted
     * @param  (Closure(BadRequest): void)|null  $onBadRequest
     */
    public function __construct(
        private Factory $http,
        private BotMetrics $metrics,
        private ?int $retries = null,
        private ?Closure $beforeCall = null,
        private ?Closure $onAccepted = null,
        private ?Closure $onBadRequest = null,
        public private(set) TelegramBotKey $bot = TelegramBotKey::Main,
        private bool $supportProfile = false,
    ) {}

    public function forBot(TelegramBotKey $bot): self
    {
        if ($this->beforeCall !== null) {
            throw new LogicException('A paced Telegram client cannot change bots.');
        }

        return new self($this->http, $this->metrics, $this->retries, null, $this->onAccepted, $this->onBadRequest, $bot);
    }

    public function forSupportProfile(): self
    {
        if ($this->bot !== TelegramBotKey::Support || $this->beforeCall !== null) {
            throw new LogicException('The support profile requires a dedicated support client.');
        }

        return new self($this->http, $this->metrics, $this->retries, bot: $this->bot, supportProfile: true);
    }

    /** The same client, sending each call once whatever `telegram.http.retries` says. */
    public function withoutRetries(): self
    {
        return new self($this->http, $this->metrics, 0, $this->beforeCall, $this->onAccepted, $this->onBadRequest, $this->bot, $this->supportProfile);
    }

    /**
     * @param  Closure(): void  $reserve  A send-time guard for this local client, after the body is prepared.
     * @param  (Closure(mixed): void)|null  $onAccepted  Runs before message bookkeeping after a successful response.
     * @param  (Closure(BadRequest): void)|null  $onBadRequest  Records a definite refusal before a caller handles it.
     */
    public function forPacedSend(Closure $reserve, ?Closure $onAccepted = null, ?Closure $onBadRequest = null): self
    {
        return new self($this->http, $this->metrics, 0, $reserve, $onAccepted, $onBadRequest, $this->bot);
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

        if ($this->supportProfile && ! in_array($method, self::PROFILE_METHODS, true)) {
            throw new LogicException('The support profile client only accepts profile methods.');
        }

        $problem = $this->supportProfile ? self::tokenProblem($this->bot) : self::problem($this->bot);

        if ($problem !== null) {
            throw TelegramException::notConfigured($method, $problem);
        }

        [$json, $fields] = self::body($method, $params, $files);
        $token = self::configuredToken($this->bot);
        $path = self::path($token, $method);

        ($this->beforeCall)?->__invoke();

        $response = $this->send($method, function (PendingRequest $request) use ($json, $fields, $files, $path): Response {
            if ($json !== null) {
                return $request->withBody($json, 'application/json')->post($path);
            }

            foreach ($files as $name => $file) {
                $request = is_array($file)
                    ? $request->attach($name, $file['contents'], $file['filename'] ?? $name)
                    : $request->attach($name, $file, $name);
            }

            return $request->asMultipart()->post($path, $fields);
        }, self::redactedUrl($method));

        try {
            $result = $this->result($response, $method, $token);
        } catch (TelegramException $failure) {
            if ($failure instanceof BadRequest) {
                ($this->onBadRequest)?->__invoke($failure);
            }

            $this->count($method, $failure->metricResult());

            throw $failure;
        }

        ($this->onAccepted)?->__invoke($result);
        $this->count($method, 'ok');

        return $result;
    }

    /**
     * Downloads a file by the `file_path` of `getFile` and answers its bytes. Retries as `call()`.
     *
     * With `$maxBytes` the body is streamed and read up to `$maxBytes + 1` bytes only: a longer body is cut there and
     * its transfer closed, never buffered whole, so an answer longer than `$maxBytes` means the file is too large.
     *
     * @throws InvalidArgumentException when the path is not a relative file path of the Bot API
     * @throws TelegramException when the download is not configured, not answered or not `2xx`
     */
    public function downloadFile(string $filePath, ?int $maxBytes = null): string
    {
        if ($this->supportProfile) {
            throw new LogicException('The support profile client only accepts profile methods.');
        }

        if (preg_match(self::FILE_PATH_FORMAT, $filePath) !== 1) {
            throw new InvalidArgumentException('A Bot API file path is relative and made of letters, digits, _ . - and /.');
        }

        $problem = self::problem($this->bot);

        if ($problem !== null) {
            throw TelegramException::notConfigured('downloadFile', $problem);
        }

        $token = self::configuredToken($this->bot);
        $path = self::filePath($token, $filePath);
        $redacted = rtrim(self::baseUrl(), '/').'/file/bot***/';
        $response = $this->send('downloadFile', fn (PendingRequest $request): Response => ($maxBytes === null ? $request : $request->withOptions(['stream' => true]))->get($path), $redacted);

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

        if ($maxBytes === null) {
            $this->count('downloadFile', 'ok');

            return $response->body();
        }

        try {
            $bytes = self::readAtMost($response, max(0, $maxBytes) + 1);
        } catch (Throwable $failure) {
            $this->count('downloadFile', 'transport');

            throw TelegramException::transport('downloadFile', $failure::class, $redacted);
        }

        $this->count('downloadFile', 'ok');

        return $bytes;
    }

    /** At most `$limit` bytes of a streamed body, read in chunks; the stream is closed after. */
    private static function readAtMost(#[\SensitiveParameter] Response $response, int $limit): string
    {
        $stream = $response->toPsrResponse()->getBody();
        $bytes = '';

        try {
            while (strlen($bytes) < $limit && ! $stream->eof()) {
                $chunk = $stream->read(min(8192, $limit - strlen($bytes)));

                if ($chunk === '') {
                    break;
                }

                $bytes .= $chunk;
            }
        } finally {
            $stream->close();
        }

        return $bytes;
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
            throw TelegramException::fromAnswer($method, 'an answer that is not a Bot API object', $response->successful() ? null : $response->status(), null, $this->bot);
        }

        if ($response->successful() && ($answer['ok'] ?? null) === true) {
            return array_key_exists('result', $answer) ? $answer['result'] : throw new TelegramException($method, 'an answer without a result', $response->status());
        }

        $parameters = is_array($answer['parameters'] ?? null) ? $answer['parameters'] : [];
        $description = is_string($answer['description'] ?? null) ? $answer['description'] : 'no description';

        throw TelegramException::fromAnswer(
            $method,
            str_replace($token, '***', $description),
            $this->beforeCall !== null && $response->serverError()
                ? $response->status()
                : (is_int($answer['error_code'] ?? null) ? $answer['error_code'] : $response->status()),
            is_int($parameters['retry_after'] ?? null) ? $parameters['retry_after'] : null,
            $this->bot,
        );
    }

    /**
     * Why no call can be sent, or `null` when the bot token and the Bot API address are usable: the names of the env
     * values at fault, never a value. `ShareService` asks it before it reads anything for a share.
     */
    public static function problem(TelegramBotKey $bot = TelegramBotKey::Main): ?string
    {
        $identity = TelegramBotIdentity::for($bot);

        if ($identity->isSupport() && ! $identity->isConfigured()) {
            return 'TELEGRAM_SUPPORT_BOT_TOKEN, TELEGRAM_SUPPORT_WEBHOOK_URL and TELEGRAM_SUPPORT_WEBHOOK_SECRET must all be configured';
        }

        return self::tokenProblem($bot);
    }

    private static function tokenProblem(TelegramBotKey $bot): ?string
    {
        if (preg_match(self::TOKEN_FORMAT, self::configuredToken($bot)) !== 1) {
            return TelegramBotIdentity::for($bot)->tokenEnv().' is blank or malformed';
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

    /** @return array<string, mixed> the bot selector and retry setting, with no credentials */
    public function __serialize(): array
    {
        if ($this->beforeCall !== null) {
            throw new LogicException('A paced Telegram client belongs to one send.');
        }

        return ['retries' => $this->retries, 'bot' => $this->bot->value];
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        $this->http = app(Factory::class);
        $this->metrics = app(BotMetrics::class);
        $this->retries = is_int($data['retries'] ?? null) ? $data['retries'] : null;
        $this->beforeCall = null;
        $this->onAccepted = null;
        $this->onBadRequest = null;
        $this->bot = TelegramBotKey::fromSerialized($data);
        $this->supportProfile = false;
    }

    /**
     * Sends one call with its retries and answers the last response; a transport failure that is not retried becomes a
     * `TransportError`, counted.
     *
     * A retry happens only while `telegram.http.retries` allows another attempt, and only when the time since the
     * first attempt, the wait and the request timeout together stay within `telegram.http.retry_budget` (22 s, below
     * the 25 s of a job; `requestTimeout()` is never above it), so a call never outlives the job that makes it:
     * - a connection error or a `5xx` is retried after 200 ms × the attempt, for a method that is safe to repeat
     *   (`repeatable()`) only: any other method may have reached the chat already;
     * - a `429` is retried after its `retry_after` for any method (Telegram refused the call, nothing was done), when
     *   that wait is within `telegram.http.max_retry_after`; otherwise it is answered at once.
     *
     * @param  Closure(PendingRequest): Response  $send
     */
    private function send(string $method, Closure $send, string $redactedUrl): Response
    {
        $started = now()->getTimestampMs();
        $repeatable = self::repeatable($method);
        $retries = $this->retryCount();

        for ($attempt = 1; ; $attempt++) {
            $retry = $attempt <= $retries;

            try {
                $response = $send($this->request());
            } catch (Throwable $failure) {
                $wait = self::backoff($attempt);

                if ($failure instanceof ConnectionException && $retry && $repeatable && $this->fits($started, $wait)) {
                    $this->pause($wait);

                    continue;
                }

                $this->count($method, 'transport');

                throw TelegramException::transport($method, $failure::class, $redactedUrl);
            }

            $wait = match (true) {
                ! $retry => null,
                $response->serverError() => $repeatable ? self::backoff($attempt) : null,
                $response->status() === 429 => self::interactiveRetryAfter($response),
                default => null,
            };

            if ($wait !== null && $this->fits($started, $wait)) {
                $this->pause($wait);

                continue;
            }

            return $response;
        }
    }

    /**
     * Whether a Bot API method is safe to send again after a timeout or a `5xx`, when Telegram may have done it
     * already: the readers and the idempotent writers (`get…`, `set…`, `delete…`, `edit…`) and `downloadFile`. Every
     * other method — `send…`, `forward…`, `copy…`, `answer…`, `pin…`, `stop…`, `leaveChat`, … — would repeat its
     * effect, and `deleteMessage` / `deleteMessages` repeated after a timeout answer "message to delete not found".
     */
    public static function repeatable(string $method): bool
    {
        return $method === 'downloadFile'
            || (preg_match('/^(?:get|set|delete|edit)[A-Z]/', $method) === 1 && ! in_array($method, self::DELETES_ONCE, true));
    }

    /** Whether a wait of `$wait` seconds and a whole request after it still end within the retry budget. */
    private function fits(int $startedMs, float $wait): bool
    {
        $elapsed = max(0, now()->getTimestampMs() - $startedMs) / 1000;

        return $elapsed + $wait + self::requestTimeout() <= self::retryBudget();
    }

    /** The whole time a call may take with its retries, in seconds (`telegram.http.retry_budget`, 22). */
    private static function retryBudget(): int
    {
        return self::seconds('telegram.http.retry_budget', 22);
    }

    /**
     * The timeout of one request: `telegram.http.timeout` (15 s), never above the retry budget, so a misconfigured
     * timeout cannot keep a call past the 25 s of its job.
     */
    private static function requestTimeout(): int
    {
        return min(self::seconds('telegram.http.timeout', 15), self::retryBudget());
    }

    /** The pause before retry `$attempt` after a connection error or a `5xx`, in seconds. */
    private static function backoff(int $attempt): float
    {
        return self::RETRY_DELAY_MS * $attempt / 1000;
    }

    /**
     * The `retry_after` of a `429` answer (capped at an hour) when an interactive call may wait for it
     * (`telegram.http.max_retry_after`), else `null`: no `retry_after`, or a longer wait. Read only for an HTTP `429`,
     * so a downloaded file or a normal answer is never decoded twice.
     */
    private static function interactiveRetryAfter(#[\SensitiveParameter] Response $response): ?float
    {
        $answer = json_decode($response->body(), true);

        if (! is_array($answer)) {
            return null;
        }

        $seconds = $answer['parameters']['retry_after'] ?? null;

        if (! is_int($seconds)) {
            return null;
        }

        $seconds = max(1, min(TelegramException::MAX_RETRY_AFTER, $seconds));

        return $seconds <= self::seconds('telegram.http.max_retry_after', 5) ? (float) $seconds : null;
    }

    /**
     * The request body, built before anything is sent: the JSON (`{}` without parameters) when no file is given, else
     * the multipart fields. A value JSON cannot hold (invalid UTF-8, a resource) is an `InvalidArgumentException` that
     * names the method only; in a multipart body a text field or a file name that is not valid UTF-8 is one naming
     * the method and the field. Nothing is sent and nothing is counted.
     *
     * @param  array<string, mixed>  $params
     * @param  array<array-key, mixed>  $files
     * @return array{0: string|null, 1: array<string, string>}
     */
    private static function body(string $method, #[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files): array
    {
        try {
            if ($files === []) {
                return [$params === [] ? '{}' : json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), []];
            }

            foreach ($files as $name => $file) {
                $filename = is_array($file) ? ($file['filename'] ?? $name) : $name;

                if (! mb_check_encoding((string) $name, 'UTF-8') || (is_string($filename) && ! mb_check_encoding($filename, 'UTF-8'))) {
                    throw new InvalidArgumentException("The file {$name} of {$method} has a name that is not valid UTF-8.");
                }
            }

            return [null, self::multipart($method, $params)];
        } catch (JsonException) {
            throw new InvalidArgumentException("The parameters of {$method} cannot be encoded: a value is not valid UTF-8 or not a JSON value.");
        }
    }

    private function request(): PendingRequest
    {
        return $this->http->createPendingRequest()
            ->baseUrl(self::baseUrl())
            ->timeout(self::requestTimeout())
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

    private function pause(float $seconds): void
    {
        Sleep::usleep((int) round($seconds * 1_000_000));
    }

    private function count(string $method, string $result): void
    {
        $this->metrics->increment(MetricLabels::forBot($this->bot, 'telegram_send_total'), ['method' => $method, 'result' => $result]);
    }

    /**
     * The parameters as multipart fields: scalars as text (`true` / `false` for booleans), arrays as JSON, as the Bot
     * API reads a multipart request; `null` values are left out. A text that is not valid UTF-8 is refused by name.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    private static function multipart(string $method, #[\SensitiveParameter] array $params): array
    {
        $fields = [];

        foreach ($params as $name => $value) {
            if ($value === null) {
                continue;
            }

            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException("The parameter {$name} of {$method} is not valid UTF-8.");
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
    private static function configuredToken(TelegramBotKey $bot): string
    {
        $token = Config::get(TelegramBotIdentity::for($bot)->tokenKey());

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

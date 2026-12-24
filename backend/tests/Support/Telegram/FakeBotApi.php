<?php

namespace Tests\Support\Telegram;

use App\Enums\Telegram\TelegramBotKey;
use App\Telegram\Client\TelegramBotIdentity;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Assert;

/**
 * The Bot API of the tests (WP-50, KV-QA-003): `install()` answers `{base_url}/bot*` and `{base_url}/file/bot*`
 * through `Http::fake()` (and fakes `Sleep`, so the client's retries cost no time), records every call as
 * `[method, params]` — never the address, so never the token — and validates the calls that carry a text, a caption or
 * a keyboard (`VALIDATED`) as Telegram would refuse them:
 *
 * - `text` 1 to 4 096 and `caption` at most 1 024, counted after the HTML is parsed, in UTF-16 code units (the Bot
 *   API counts "characters" without naming the unit; its entity offsets are UTF-16, and UTF-16 is never more lenient
 *   than code points);
 * - with `parse_mode: HTML`: only the tags Telegram allows, well nested and closed, no bare `<`, `>` or `&`;
 * - `callback_data` 1 to 64 bytes; `url` and `web_app.url` buttons `https` — HOMI's own rule: the Bot API also takes
 *   `http` and `tg://` in a `url` button;
 * - a media group of two to ten items, each caption by the same rules;
 * - `answerCallbackQuery`: `text` at most 200; `setMyCommands`: at most 100 commands, each 1 to 32 characters of
 *   `a-z 0-9 _` with a description of 1 to 256; `setMyDescription` at most 512 and `setMyShortDescription` at most
 *   120 characters.
 *
 * A refused call is answered `400 Bad Request: FakeBotApi refused <reasons>` (no further colon: the client keeps a
 * description only up to its second one), so the client throws `BadRequest` naming the
 * reason, and the reason is kept in `violations()` (`assertNoViolations()`). Without `parse_mode` the HTML rules are not
 * applied. The limits and tags are those of Bot API 10.5 (core.telegram.org, read 2026-12-05).
 *
 * Answers: `answer($method, ...$answers)` queues answers for the next calls of a method (`ok()`, `tooManyRequests()`,
 * `blocked()`, `notModified()`, `unauthorized()`, `serverError()`, `connectionFailure()`, `error()`, `file()`); after
 * them, and for every other method, a default answer shaped as the Bot API's (`getMe` and `getWebhookInfo` from the
 * configuration, a Message for a send or an edit — an edit keeps the edited `message_id`, a sent sticker carries its
 * `file_id`, a sent photo (alone or in an album) its sizes with the `file_id` `photo-<message_id>`, a photo of a rich
 * message `photo-<message_id>-<position>` — and `true`
 * otherwise). `result($index)` gives the `result` of each call, so a test knows the `message_id`
 * of a sent message.
 */
final class FakeBotApi
{
    /** The methods whose text, caption, media and keyboard are validated. */
    public const array VALIDATED = [
        'sendMessage', 'sendPhoto', 'sendRichMessage', 'sendVenue', 'sendMediaGroup', 'editMessageText', 'editMessageCaption',
        'editMessageMedia', 'editMessageReplyMarkup',
    ];

    /** The tags Telegram's HTML allows, with the attributes each may carry. */
    private const array TAGS = [
        'b' => [], 'strong' => [], 'i' => [], 'em' => [], 'u' => [], 'ins' => [], 's' => [], 'strike' => [], 'del' => [],
        'tg-spoiler' => [], 'span' => ['class'], 'a' => ['href'], 'tg-emoji' => ['emoji-id'], 'code' => ['class'],
        'pre' => [], 'blockquote' => ['expandable'], 'tg-time' => ['unix', 'format'],
    ];

    /** The multipart fields that carry JSON. */
    private const array JSON_FIELDS = [
        'reply_markup', 'media', 'entities', 'caption_entities', 'allowed_updates', 'commands', 'scope', 'menu_button',
        'reaction', 'link_preview_options', 'reply_parameters', 'result', 'rich_message',
    ];

    private const string CONNECTION = 'connection';

    private const array PROFILE_FIELDS = [
        'MyCommands' => 'commands',
        'MyName' => 'name',
        'MyDescription' => 'description',
        'MyShortDescription' => 'short_description',
        'ChatMenuButton' => 'menu_button',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $profile = [];

    /** @var array{supports_inline_queries: bool, can_join_groups: bool} */
    private array $settings = ['supports_inline_queries' => true, 'can_join_groups' => true];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<TelegramBotKey> the selector for each call in order */
    private array $bots = [];

    /** @var list<string> */
    private array $violations = [];

    /** @var array<int, mixed> the `result` of each call that answered `ok`, by the call's index */
    private array $results = [];

    /** @var array<string, list<array{status: int, body: array<string, mixed>|string}|string>> */
    private array $queued = [];

    private int $messageId = 1000;

    /** @var array<string, list<Closure(array<string, mixed>): void>> */
    private array $during = [];

    public static function install(): self
    {
        $fake = new self;
        $base = rtrim((string) (Config::get('telegram.http.base_url') ?: 'https://api.telegram.org'), '/');

        Sleep::fake();
        Http::fake([
            $base.'/file/bot*' => fn (Request $request): PromiseInterface => $fake->download($request),
            $base.'/bot*' => fn (Request $request): PromiseInterface => $fake->handle($request),
        ]);

        return $fake;
    }

    /**
     * Runs a callback while a call of the method is being answered (after it is recorded, before the answer), as if
     * Telegram took that long: what the callback does happens during the call.
     *
     * @param  Closure(array<string, mixed>): void  $callback  receives the call's parameters
     */
    public function during(string $method, Closure $callback): self
    {
        $this->during[$method][] = $callback;

        return $this;
    }

    /**
     * Queues answers for the next calls of a method, in order.
     *
     * @param  array{status: int, body: array<string, mixed>|string}|string  ...$answers
     */
    public function answer(string $method, array|string ...$answers): self
    {
        $this->queued[$method] = [...($this->queued[$method] ?? []), ...array_values($answers)];

        return $this;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function ok(mixed $result = true): array
    {
        return ['status' => 200, 'body' => ['ok' => true, 'result' => $result]];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function error(int $code, string $description, array $parameters = []): array
    {
        return ['status' => $code, 'body' => array_filter(['ok' => false, 'error_code' => $code, 'description' => $description, 'parameters' => $parameters], fn (mixed $value): bool => $value !== [])];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function tooManyRequests(int $retryAfter): array
    {
        return self::error(429, "Too Many Requests: retry after {$retryAfter}", ['retry_after' => $retryAfter]);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function blocked(): array
    {
        return self::error(403, 'Forbidden: bot was blocked by the user');
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function notModified(): array
    {
        return self::error(400, 'Bad Request: message is not modified: specified new message content and reply markup are exactly the same as a current content and reply markup of the message');
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function unauthorized(): array
    {
        return self::error(401, 'Unauthorized');
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function serverError(): array
    {
        return self::error(500, 'Internal Server Error');
    }

    /** A connection failure: the client sees a `ConnectionException`. */
    public static function connectionFailure(): string
    {
        return self::CONNECTION;
    }

    /** @return array{status: int, body: string} the bytes of a download */
    public static function file(string $bytes, int $status = 200): array
    {
        return ['status' => $status, 'body' => $bytes];
    }

    /**
     * A synthetic Ogg Opus voice of the given length (WP-55): the `OpusHead` page, then one audio page whose granule
     * position is the length at 48 kHz and whose packet is `$payload` (at most 255 bytes). No real audio.
     */
    public static function oggOpus(float $seconds, string $payload = 'synthetic-file-bytes'): string
    {
        $page = static fn (int $type, int $granule, int $sequence, string $packet): string => 'OggS'.chr(0).chr($type)
            .pack('P', $granule).pack('V', 1).pack('V', $sequence).pack('V', 0).chr(1).chr(strlen($packet)).$packet;

        return $page(2, 0, 0, 'OpusHead'.chr(1).chr(1).pack('v', 312).pack('V', 48_000).pack('v', 0).chr(0))
            .$page(4, (int) round($seconds * 48_000), 1, $payload);
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> every call as `[method, params]`, in order */
    public function calls(): array
    {
        return $this->calls;
    }

    /** @return list<TelegramBotKey> */
    public function bots(): array
    {
        return $this->bots;
    }

    /**
     * The `result` Telegram's answer carried for the call at that index of `calls()` (a sent Message with its
     * `message_id`, for example), or null when the call was refused or failed.
     */
    public function result(int $index): mixed
    {
        return $this->results[$index] ?? null;
    }

    /** @return list<string> the methods called, in order */
    public function methods(): array
    {
        return array_map(fn (array $call): string => $call[0], $this->calls);
    }

    /** @return list<string> the reasons of the refused calls */
    public function violations(): array
    {
        return $this->violations;
    }

    /**
     * Asserts a call of the method was sent, with the given parameters (a subset, compared strictly) or matching the
     * closure.
     *
     * @param  array<string, mixed>|(Closure(array<string, mixed>): bool)|null  $params
     */
    public function assertSent(string $method, array|Closure|null $params = null): void
    {
        foreach ($this->calls as [$called, $sent]) {
            if ($called !== $method) {
                continue;
            }

            if ($params === null
                || ($params instanceof Closure && $params($sent) === true)
                || (is_array($params) && self::subset($params, $sent))) {
                Assert::assertTrue(true);

                return;
            }
        }

        Assert::fail("No call of {$method} matched. Calls: ".implode(', ', $this->methods()));
    }

    public function assertNotSent(string $method): void
    {
        Assert::assertNotContains($method, $this->methods(), "{$method} was sent.");
    }

    /**
     * Asserts the methods were sent in this order (other calls may come between them).
     *
     * @param  list<string>  $methods
     */
    public function assertSentInOrder(array $methods): void
    {
        $next = 0;

        foreach ($this->methods() as $called) {
            if ($next < count($methods) && $called === $methods[$next]) {
                $next++;
            }
        }

        Assert::assertSame(count($methods), $next, 'Not sent in order: '.implode(', ', $methods).'. Calls: '.implode(', ', $this->methods()));
    }

    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->methods(), 'Bot API calls were sent.');
    }

    public function assertNoViolations(): void
    {
        Assert::assertSame([], $this->violations, 'FakeBotApi refused calls.');
    }

    /**
     * The reasons Telegram would refuse a call of the method with these parameters; none for a method outside
     * `VALIDATED`.
     *
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    public static function violationsOf(string $method, array $params): array
    {
        $other = self::profileViolations($method, $params);

        if (! in_array($method, self::VALIDATED, true)) {
            return $other;
        }

        $html = strcasecmp((string) ($params['parse_mode'] ?? ''), 'HTML') === 0;
        $found = [
            ...(in_array($method, ['sendMessage', 'editMessageText'], true) && ($params['text'] ?? null) === '' ? ['text is empty'] : []),
            ...self::textViolations('text', $params['text'] ?? null, 4096, $html),
            ...self::textViolations('caption', $params['caption'] ?? null, 1024, $html),
            ...self::markupViolations($params['reply_markup'] ?? null),
            ...self::richViolations($method, $params['rich_message'] ?? null),
        ];
        $media = $params['media'] ?? null;

        if ($method === 'sendMediaGroup') {
            $items = is_array($media) && array_is_list($media) ? $media : [];

            if (count($items) < 2 || count($items) > 10) {
                $found[] = 'a media group has '.count($items).' items (2 to 10 allowed)';
            }
        } else {
            $items = is_array($media) ? [$media] : [];
        }

        foreach ($items as $item) {
            if (is_array($item)) {
                $found = [...$found, ...self::textViolations('caption', $item['caption'] ?? null, 1024, strcasecmp((string) ($item['parse_mode'] ?? ''), 'HTML') === 0)];
            }
        }

        return $found;
    }

    /**
     * The documented limits of a rich message (Bot API, "Rich message limits"), and the flags typed `True`, which are
     * sent as `true` or left out.
     *
     * @return list<string>
     */
    private static function richViolations(string $method, mixed $rich): array
    {
        if ($rich === null) {
            return $method === 'sendRichMessage' ? ['rich_message is missing'] : [];
        }

        $blocks = is_array($rich) ? ($rich['blocks'] ?? null) : null;

        if (! is_array($blocks) || $blocks === [] || ! array_is_list($blocks)) {
            return ['rich_message has no blocks'];
        }

        $found = [];
        $media = 0;
        $text = 0;
        array_walk_recursive($blocks, function (mixed $value, int|string $key) use (&$found, &$media, &$text): void {
            $media += $key === 'media' ? 1 : 0;
            $text += in_array($key, ['text', 'summary'], true) && is_string($value) ? mb_strlen($value) : 0;

            if (in_array($key, ['is_bordered', 'is_striped', 'is_compact', 'is_open', 'is_header'], true) && $value !== true) {
                $found[] = "{$key} is not true";
            }
        });

        return [
            ...$found,
            ...($media > 50 ? ["a rich message has {$media} media (50 allowed)"] : []),
            ...($text > 32768 ? ["a rich message has {$text} characters (32768 allowed)"] : []),
        ];
    }

    /**
     * The blocks as Telegram answers them: each photo with its sizes in place of the media sent.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     */
    private static function sentBlocks(array $blocks, int $messageId, int &$photo = 0): array
    {
        foreach ($blocks as $key => $block) {
            if (! is_array($block)) {
                continue;
            }

            if (($block['type'] ?? null) === 'photo') {
                $id = 'photo-'.$messageId.'-'.(++$photo);
                $blocks[$key] = ['type' => 'photo', 'photo' => [['file_id' => $id, 'file_unique_id' => $id, 'width' => 800, 'height' => 600]]];
            } elseif (is_array($block['blocks'] ?? null)) {
                $blocks[$key]['blocks'] = self::sentBlocks($block['blocks'], $messageId, $photo);
            }
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function withRich(array $message, array $params): array
    {
        $blocks = is_array($params['rich_message'] ?? null) ? ($params['rich_message']['blocks'] ?? null) : null;

        return is_array($blocks) ? [...$message, 'rich_message' => ['blocks' => self::sentBlocks($blocks, (int) $message['message_id'])]] : $message;
    }

    private function handle(Request $request): PromiseInterface
    {
        $method = (string) preg_replace('~^.*/~', '', parse_url($request->url(), PHP_URL_PATH) ?: '');
        $params = self::paramsOf($request);
        $identity = self::identityFor($request);
        $this->calls[] = [$method, $params];
        $this->bots[] = $identity->key;

        foreach ($this->during[$method] ?? [] as $callback) {
            $callback($params);
        }

        $refused = self::violationsOf($method, $params);

        if ($refused !== []) {
            $this->violations = [...$this->violations, ...$refused];

            return Factory::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: FakeBotApi refused '.str_replace(':', ' -', implode('; ', $refused))], 400);
        }

        $answer = $this->next($method) ?? self::ok($this->defaultResult($method, $params, $identity));

        if (is_array($answer) && is_array($answer['body']) && ($answer['body']['ok'] ?? false) === true) {
            $this->results[count($this->calls) - 1] = $answer['body']['result'] ?? null;

            if (($answer['body']['result'] ?? null) === true) {
                $this->storeProfile($method, $params);
            }
        }

        return $this->respond($method, $answer);
    }

    private function download(Request $request): PromiseInterface
    {
        $path = (string) preg_replace('~^.*/file/bot[^/]*/~', '', parse_url($request->url(), PHP_URL_PATH) ?: '');
        $this->calls[] = ['downloadFile', ['file_path' => $path]];
        $this->bots[] = self::identityFor($request)->key;

        return $this->respond('downloadFile', $this->next('downloadFile') ?? self::file(self::oggOpus(5.0)));
    }

    private static function identityFor(#[\SensitiveParameter] Request $request): TelegramBotIdentity
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $support = TelegramBotIdentity::for(TelegramBotKey::Support);
        $raw = Config::get($support->tokenKey());
        $token = is_string($raw) ? trim($raw) : '';

        if (is_string($path) && $token !== ''
            && preg_match('~^/(?:file/)?bot([^/]+)/~', $path, $parts) === 1
            && rawurldecode($parts[1]) === $token) {
            return $support;
        }

        return TelegramBotIdentity::for();
    }

    /** @return array{status: int, body: array<string, mixed>|string}|string|null */
    private function next(string $method): array|string|null
    {
        if (($this->queued[$method] ?? []) === []) {
            return null;
        }

        return array_shift($this->queued[$method]);
    }

    /** @param  array{status: int, body: array<string, mixed>|string}|string  $answer */
    private function respond(string $method, array|string $answer): PromiseInterface
    {
        if ($answer === self::CONNECTION || is_string($answer)) {
            throw new ConnectionException("FakeBotApi: connection failure of {$method}");
        }

        return Factory::response($answer['body'], $answer['status']);
    }

    /** @param  array<string, mixed>  $params */
    private function defaultResult(string $method, array $params, TelegramBotIdentity $identity): mixed
    {
        $message = fn (?int $id = null): array => array_filter([
            'message_id' => $id ?? ++$this->messageId,
            'date' => now()->getTimestamp(),
            'chat' => ['id' => $params['chat_id'] ?? 0, 'type' => 'private'],
            'text' => $params['text'] ?? null,
        ], fn (mixed $value): bool => $value !== null);

        return match ($method) {
            'getMe' => ['id' => $identity->id(), 'is_bot' => true, 'first_name' => 'HOMI test', 'username' => $identity->username(), ...$this->settings],
            'getWebhookInfo' => [
                'url' => (string) Config::get($identity->webhookKey('url')),
                'has_custom_certificate' => false,
                'pending_update_count' => 0,
                'max_connections' => Config::integer('telegram.webhook.max_connections', 40),
                'allowed_updates' => $identity->allowedUpdates(),
            ],
            'copyMessage' => ['message_id' => ++$this->messageId],
            'sendMessage', 'sendVenue' => $message(),
            'sendPhoto' => self::withPhoto($message()),
            'sendRichMessage' => self::withRich($message(), $params),
            'sendSticker' => $message() + ['sticker' => ['file_id' => is_string($params['sticker'] ?? null) && ! str_starts_with($params['sticker'], '@file:') ? $params['sticker'] : 'uploaded-sticker-file-id', 'file_unique_id' => 'sticker']],
            'editMessageText', 'editMessageCaption', 'editMessageMedia', 'editMessageReplyMarkup' => isset($params['inline_message_id']) ? true : self::withRich($message(is_int($params['message_id'] ?? null) ? $params['message_id'] : null), $params),
            'sendMediaGroup' => array_map(fn (): array => self::withPhoto($message()), is_array($params['media'] ?? null) ? $params['media'] : []),
            'getFile' => ['file_id' => $params['file_id'] ?? 'file', 'file_unique_id' => 'unique', 'file_size' => 1024, 'file_path' => 'voice/file_1.oga'],
            'getStickerSet' => ['name' => $params['name'] ?? 'set', 'title' => 'Synthetic', 'sticker_type' => 'regular', 'stickers' => []],
            'getMyCommands' => self::defaultProfileScope($params) ? ($this->profile['MyCommands'][self::profileScope($params)] ?? []) : [],
            'getChatMenuButton' => isset($params['chat_id']) ? ['type' => 'default'] : ($this->profile['ChatMenuButton'][''] ?? ['type' => 'default']),
            'getMyName' => ['name' => $this->profile['MyName'][self::profileScope($params)] ?? 'HOMI test'],
            'getMyDescription' => ['description' => $this->profile['MyDescription'][self::profileScope($params)] ?? ''],
            'getMyShortDescription' => ['short_description' => $this->profile['MyShortDescription'][self::profileScope($params)] ?? ''],
            'savePreparedInlineMessage' => ['id' => 'prepared-'.(++$this->messageId), 'expiration_date' => now()->addHour()->getTimestamp()],
            default => true,
        };
    }

    /** @param array<string, mixed> $params */
    private function storeProfile(string $method, array $params): void
    {
        if ($method === 'setMySettings') {
            foreach (array_keys($this->settings) as $key) {
                if (is_bool($params[$key] ?? null)) {
                    $this->settings[$key] = $params[$key];
                }
            }

            return;
        }

        $setting = substr($method, 3);
        $field = self::PROFILE_FIELDS[$setting] ?? null;

        if (str_starts_with($method, 'set') && $field !== null && isset($params[$field]) && self::defaultProfileScope($params)) {
            $this->profile[$setting][self::profileScope($params)] = $params[$field];
        }
    }

    /** @param array<string, mixed> $params */
    private static function profileScope(array $params): string
    {
        return is_string($params['language_code'] ?? null) ? $params['language_code'] : '';
    }

    /** @param array<string, mixed> $params */
    private static function defaultProfileScope(array $params): bool
    {
        return ! isset($params['chat_id']) && ($params['scope'] ?? ['type' => 'default']) === ['type' => 'default'];
    }

    /**
     * A sent photo message as Telegram answers it: its `photo` sizes, the largest last, with a `file_id` named after the
     * message (`photo-<message_id>`), so a test knows what a sender caches.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private static function withPhoto(array $message): array
    {
        $id = is_int($message['message_id'] ?? null) ? $message['message_id'] : 0;

        return $message + ['photo' => [
            ['file_id' => 'photo-'.$id.'-small', 'file_unique_id' => 'ps'.$id, 'width' => 90, 'height' => 90],
            ['file_id' => 'photo-'.$id, 'file_unique_id' => 'p'.$id, 'width' => 1280, 'height' => 960],
        ]];
    }

    /**
     * The parameters of a request: its JSON body, or its multipart fields with the JSON fields decoded and each file
     * as `@file:<filename>`.
     *
     * @return array<string, mixed>
     */
    private static function paramsOf(Request $request): array
    {
        if (! $request->isMultipart()) {
            $data = $request->data();

            return is_array($data) ? $data : [];
        }

        $params = [];

        foreach ($request->data() as $part) {
            $name = (string) ($part['name'] ?? '');
            $contents = $part['contents'] ?? '';

            if (isset($part['filename'])) {
                $params[$name] = '@file:'.$part['filename'];
            } elseif (in_array($name, self::JSON_FIELDS, true) && is_string($contents)) {
                $params[$name] = json_decode($contents, true) ?? $contents;
            } else {
                $params[$name] = is_string($contents) ? $contents : '';
            }
        }

        return $params;
    }

    /** @return list<string> */
    private static function textViolations(string $field, mixed $value, int $limit, bool $html): array
    {
        if (! is_string($value)) {
            return [];
        }

        $found = $html ? self::htmlViolations($field, $value) : [];
        $visible = $html ? html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value;
        $length = self::utf16Length($visible);

        if ($length > $limit) {
            $found[] = "{$field} is {$length} UTF-16 code units (at most {$limit})";
        }

        return $found;
    }

    /** The length of a text in UTF-16 code units. */
    private static function utf16Length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * The rules of the methods without a message: the callback answer's text, the command list and the bot's
     * descriptions.
     *
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    private static function profileViolations(string $method, array $params): array
    {
        $found = [];
        $long = fn (string $field, int $limit): ?string => is_string($params[$field] ?? null) && mb_strlen($params[$field]) > $limit
            ? "{$field} is ".mb_strlen($params[$field])." characters (at most {$limit})"
            : null;

        if ($method === 'answerCallbackQuery') {
            $found = self::textViolations('text', $params['text'] ?? null, 200, false);
        } elseif ($method === 'setMyName') {
            $found = array_values(array_filter([$long('name', 64)]));
        } elseif ($method === 'setMySettings') {
            foreach (['supports_inline_queries', 'can_join_groups'] as $setting) {
                if (array_key_exists($setting, $params) && ! is_bool($params[$setting])) {
                    $found[] = "{$setting} must be a boolean";
                }
            }
        } elseif ($method === 'setMyDescription') {
            $found = array_values(array_filter([$long('description', 512)]));
        } elseif ($method === 'setMyShortDescription') {
            $found = array_values(array_filter([$long('short_description', 120)]));
        } elseif ($method === 'setMyCommands') {
            $commands = is_array($params['commands'] ?? null) ? $params['commands'] : [];

            if (count($commands) > 100) {
                $found[] = 'setMyCommands has '.count($commands).' commands (at most 100)';
            }

            foreach ($commands as $command) {
                $name = is_array($command) ? (string) ($command['command'] ?? '') : '';
                $description = is_array($command) ? (string) ($command['description'] ?? '') : '';

                if (preg_match('/^[a-z0-9_]{1,32}$/D', $name) !== 1) {
                    $found[] = "the command {$name} is not 1 to 32 characters of a-z 0-9 _";
                }

                if (mb_strlen($description) < 1 || mb_strlen($description) > 256) {
                    $found[] = "the description of {$name} is ".mb_strlen($description).' characters (1 to 256)';
                }
            }
        }

        return $found;
    }

    /** @return list<string> */
    private static function htmlViolations(string $field, string $html): array
    {
        $found = [];
        $open = [];
        $offset = 0;
        $length = strlen($html);

        while ($offset < $length) {
            $char = $html[$offset];

            if ($char === '<') {
                if (preg_match('~\G<(/?)([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[a-zA-Z-]+(?:="[^"<>]*")?)*)\s*>~', $html, $tag, 0, $offset) !== 1) {
                    $found[] = "{$field}: a bare < (write &lt;)";
                    $offset++;

                    continue;
                }

                $name = strtolower($tag[2]);
                $offset += strlen($tag[0]);

                if (! array_key_exists($name, self::TAGS)) {
                    $found[] = "{$field}: the tag <{$name}> is not allowed";

                    continue;
                }

                if ($tag[1] === '/') {
                    $last = array_pop($open);

                    if ($last !== $name) {
                        $found[] = $last === null ? "{$field}: </{$name}> closes nothing" : "{$field}: </{$name}> closes <{$last}>";
                    }

                    continue;
                }

                preg_match_all('~([a-zA-Z-]+)(?:="([^"]*)")?~', $tag[3], $attributes, PREG_SET_ORDER);

                foreach ($attributes as $attribute) {
                    if (! in_array(strtolower($attribute[1]), self::TAGS[$name], true)) {
                        $found[] = "{$field}: the attribute {$attribute[1]} is not allowed on <{$name}>";
                    }
                }

                if ($name === 'span' && ! str_contains($tag[3], 'class="tg-spoiler"')) {
                    $found[] = "{$field}: a <span> needs class=\"tg-spoiler\"";
                }

                $open[] = $name;

                continue;
            }

            if ($char === '>') {
                $found[] = "{$field}: a bare > (write &gt;)";
            } elseif ($char === '&' && preg_match('~\G&(?:lt|gt|amp|quot|#\d+|#x[0-9a-fA-F]+);~', $html, $entity, 0, $offset) !== 1) {
                $found[] = "{$field}: a bare & (write &amp;)";
            }

            $offset++;
        }

        foreach (array_reverse($open) as $name) {
            $found[] = "{$field}: the tag <{$name}> is not closed";
        }

        return $found;
    }

    /** @return list<string> */
    private static function markupViolations(mixed $markup): array
    {
        if (! is_array($markup)) {
            return [];
        }

        $found = [];

        foreach (['inline_keyboard', 'keyboard'] as $kind) {
            foreach (is_array($markup[$kind] ?? null) ? $markup[$kind] : [] as $row) {
                foreach (is_array($row) ? $row : [] as $button) {
                    if (! is_array($button)) {
                        continue;
                    }

                    if (isset($button['callback_data'])) {
                        $bytes = strlen((string) $button['callback_data']);

                        if ($bytes < 1 || $bytes > 64) {
                            $found[] = "callback_data is {$bytes} bytes (1 to 64 allowed)";
                        }
                    }

                    if (isset($button['url']) && ! str_starts_with((string) $button['url'], 'https://')) {
                        $found[] = 'a button url is not https';
                    }

                    if (is_array($button['web_app'] ?? null) && ! str_starts_with((string) ($button['web_app']['url'] ?? ''), 'https://')) {
                        $found[] = 'a button web_app.url is not https';
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     */
    private static function subset(array $expected, array $actual): bool
    {
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $actual) || $actual[$key] !== $value) {
                return false;
            }
        }

        return true;
    }
}

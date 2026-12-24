<?php

use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\TransportError;
use App\Telegram\Client\Exceptions\Unauthorized;
use App\Telegram\Client\TelegramClient;
use App\Telegram\Client\TelegramException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * WP-50, "Unit — client and kit" rows 2, 3, 5, 7 and 8 (created under Feature: they need the HTTP fake and the
 * container): the moved WP-43 client grown into the one Bot API client — `call()` returns `result` whatever its type,
 * sends multipart when files are given, retries a connection error and a 5xx only for a method that is safe to repeat,
 * retries a 429 of any method when its wait fits, never past `telegram.http.retry_budget`,
 * and no text it produces holds the token. Each call counts `telegram_send_total{method,result}`.
 */

const CLIENT_TOKEN = '123456789:TEST-homi-synthetic-token';

beforeEach(function (): void {
    Sleep::fake();
    $this->logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $record): void {
        $this->logged[] = $record->message.' '.json_encode($record->context);
    });
});

/**
 * Answers the Bot API with the given answers in order, then with `ok: true, result: true`.
 *
 * @param  list<PromiseInterface|Closure>  $answers
 */
function queueBotAnswers(array $answers): ArrayObject
{
    $queue = new ArrayObject($answers);

    Http::fake(['api.telegram.org/*' => function (Request $request) use ($queue): PromiseInterface {
        $left = $queue->getArrayCopy();
        $next = array_shift($left);
        $queue->exchangeArray($left);

        return match (true) {
            $next instanceof Closure => $next($request),
            $next instanceof PromiseInterface => $next,
            default => Factory::response(['ok' => true, 'result' => true]),
        };
    }]);

    return $queue;
}

function botApiRequestCount(): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'api.telegram.org'))->count();
}

it('returns the result of the answer whatever its type', function (mixed $result): void {
    queueBotAnswers([Factory::response(['ok' => true, 'result' => $result])]);

    expect(app(TelegramClient::class)->call('deleteMessage', ['chat_id' => 1, 'message_id' => 2]))->toBe($result);
})->with([
    'true' => [true],
    'an object' => [['message_id' => 5]],
    'a list' => [[['message_id' => 5], ['message_id' => 6]]],
]);

/** A 429 of the Bot API asking for `$seconds`. */
function tooManyRequests(int $seconds): PromiseInterface
{
    return Factory::response(['ok' => false, 'error_code' => 429, 'description' => "Too Many Requests: retry after {$seconds}", 'parameters' => ['retry_after' => $seconds]], 429);
}

it('throws TooManyRequests on a 429 with its retry_after, with one request and no sleep, when the client sends once', function (): void {
    queueBotAnswers([tooManyRequests(3)]);

    expect(fn () => app(TelegramClient::class)->withoutRetries()->call('sendMessage', ['chat_id' => 1, 'text' => 'x']))
        ->toThrow(fn (TooManyRequests $e) => expect($e->retryAfter())->toBe(3))
        ->and(botApiRequestCount())->toBe(1);
    Sleep::assertNeverSlept();
});

it('retries a 429 of any method after its retry_after when the wait fits the budget and the interactive maximum', function (): void {
    queueBotAnswers([tooManyRequests(3), Factory::response(['ok' => true, 'result' => ['message_id' => 4]])]);

    expect(app(TelegramClient::class)->call('sendMessage', ['chat_id' => 1, 'text' => 'x']))->toBe(['message_id' => 4])
        ->and(botApiRequestCount())->toBe(2);
    Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalSeconds === 3, 1);
});

it('throws a 429 at once when its wait does not fit', function (int $retryAfter, array $config): void {
    config($config);
    queueBotAnswers([tooManyRequests($retryAfter), Factory::response(['ok' => true, 'result' => true])]);

    expect(fn () => app(TelegramClient::class)->call('getMe'))->toThrow(TooManyRequests::class)
        ->and(botApiRequestCount())->toBe(1);
    Sleep::assertNeverSlept();
})->with([
    'longer than the interactive maximum' => [6, []],
    'past the budget: 3 s + the 15 s timeout > 17 s' => [3, ['telegram.http.retry_budget' => 17]],
    'far past the budget' => [60, ['telegram.http.max_retry_after' => 120]],
]);

it('sends a non-repeatable method once on a timeout or a 5xx: Telegram may have delivered it', function (Closure $failure, string $class): void {
    config(['telegram.http.retries' => 2]);
    $queue = queueBotAnswers([$failure, Factory::response(['ok' => true, 'result' => ['message_id' => 5]])]);

    expect(fn () => app(TelegramClient::class)->call('sendMessage', ['chat_id' => 1, 'text' => 'x']))->toThrow($class)
        ->and($queue->count())->toBe(1);
    Sleep::assertNeverSlept();
})->with([
    'a timeout' => [fn () => throw new ConnectionException('cURL error 28: timed out'), TransportError::class],
    'a 500' => [fn (): PromiseInterface => Factory::response(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error'], 500), ServerError::class],
]);

it('classifies the methods that are safe to repeat', function (string $method, bool $repeatable): void {
    expect(TelegramClient::repeatable($method))->toBe($repeatable);
})->with([
    ['getMe', true], ['getWebhookInfo', true], ['setMyCommands', true], ['setWebhook', true],
    ['deleteWebhook', true], ['deleteMyCommands', true], ['deleteChatPhoto', true],
    ['deleteMessage', false], ['deleteMessages', false], ['editMessageText', true], ['downloadFile', true],
    ['sendMessage', false], ['sendPhoto', false], ['sendRichMessage', false], ['sendMediaGroup', false], ['forwardMessage', false],
    ['copyMessage', false], ['answerCallbackQuery', false], ['pinChatMessage', false], ['stopPoll', false],
    ['savePreparedInlineMessage', false], ['leaveChat', false], ['settle', false], ['getaway', false],
]);

it('does not retry a slow first failure that would end past the budget', function (): void {
    config(['telegram.http.retries' => 2]);
    $queue = queueBotAnswers([
        function (): PromiseInterface {
            test()->travel(8)->seconds();

            return Factory::response(['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway'], 502);
        },
        Factory::response(['ok' => true, 'result' => true]),
    ]);

    expect(fn () => app(TelegramClient::class)->call('getMe'))->toThrow(ServerError::class)
        ->and($queue->count())->toBe(1);
    Sleep::assertNeverSlept();
});

it('retries a fast 5xx of a repeatable method within the budget', function (): void {
    config(['telegram.http.retries' => 2]);
    $queue = queueBotAnswers([
        function (): PromiseInterface {
            test()->travel(4)->seconds();

            return Factory::response(['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway'], 502);
        },
        Factory::response(['ok' => true, 'result' => ['id' => 1]]),
    ]);

    expect(app(TelegramClient::class)->call('getMe'))->toBe(['id' => 1])
        ->and($queue->count())->toBe(0);
});

it('retries a 5xx: two 500s, then the result after three requests', function (): void {
    config(['telegram.http.retries' => 2]);
    queueBotAnswers([
        Factory::response(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error'], 500),
        Factory::response(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error'], 500),
        Factory::response(['ok' => true, 'result' => ['message_id' => 9]]),
    ]);

    expect(app(TelegramClient::class)->call('editMessageText', ['chat_id' => 1, 'message_id' => 2, 'text' => 'x']))->toBe(['message_id' => 9])
        ->and(botApiRequestCount())->toBe(3)
        ->and(app(BotMetrics::class)->read('telegram_send_total'))->toBe(['method=editMessageText,result=ok' => 1]);
});

it('gives up after the retries with ServerError, and never retries without retries', function (): void {
    config(['telegram.http.retries' => 2]);
    $five = fn (): PromiseInterface => Factory::response(['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway'], 502);
    queueBotAnswers([$five(), $five(), $five(), $five()]);

    expect(fn () => app(TelegramClient::class)->call('getMe'))->toThrow(ServerError::class)
        ->and(botApiRequestCount())->toBe(3)
        ->and(fn () => app(TelegramClient::class)->withoutRetries()->call('getMe'))->toThrow(ServerError::class)
        ->and(botApiRequestCount())->toBe(4)
        ->and(app(BotMetrics::class)->read('telegram_send_total'))->toBe(['method=getMe,result=5xx' => 2]);
});

it('retries a connection error', function (): void {
    config(['telegram.http.retries' => 2]);
    $queue = queueBotAnswers([fn () => throw new ConnectionException('cURL error 28')]);
    expect(app(TelegramClient::class)->call('getMe'))->toBeTrue()
        ->and($queue->count())->toBe(0)
        ->and(botApiRequestCount())->toBe(1);
    Sleep::assertSleptTimes(1);
});

it('does not retry a 400', function (): void {
    config(['telegram.http.retries' => 2]);
    queueBotAnswers([Factory::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400)]);
    expect(fn () => app(TelegramClient::class)->call('getMe'))->toThrow(BadRequest::class)
        ->and(Http::recorded()->count())->toBe(1);
});

it('does not retry a 401', function (): void {
    config(['telegram.http.retries' => 2]);
    queueBotAnswers([Factory::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401)]);
    expect(fn () => app(TelegramClient::class)->call('getMe'))->toThrow(Unauthorized::class)
        ->and(Http::recorded()->count())->toBe(1);
});

it('turns a connection failure into TransportError naming /bot***/ and never the token', function (): void {
    config(['telegram.http.retries' => 1]);
    queueBotAnswers([
        fn () => throw new ConnectionException('cURL error 7: failed to connect to https://api.telegram.org/bot'.CLIENT_TOKEN.'/getMe'),
        fn () => throw new ConnectionException('cURL error 7: failed to connect to https://api.telegram.org/bot'.CLIENT_TOKEN.'/getMe'),
    ]);

    try {
        app(TelegramClient::class)->call('getMe');
        $this->fail('The call did not fail.');
    } catch (TransportError $e) {
        expect($e->getMessage())->toContain('/bot***/')
            ->and($e->getMessage())->not->toContain(CLIENT_TOKEN)
            ->and($e->getMessage())->not->toContain('TEST-homi-synthetic-token')
            ->and($e->getPrevious())->toBeNull()
            ->and((string) $e)->not->toContain('TEST-homi-synthetic-token');
    }

    expect(app(BotMetrics::class)->read('telegram_send_total'))->toBe(['method=getMe,result=transport' => 1])
        ->and(implode("\n", $this->logged->getArrayCopy()))->not->toContain('TEST-homi-synthetic-token');
});

it('sends multipart with the file, the caption and parse_mode when files are given', function (): void {
    queueBotAnswers([Factory::response(['ok' => true, 'result' => ['message_id' => 3]])]);

    app(TelegramClient::class)->call('sendPhoto', [
        'chat_id' => 10_000_001,
        'caption' => '<b>Synthetic</b> caption',
        'parse_mode' => 'HTML',
        'reply_markup' => ['inline_keyboard' => [[['text' => 'Open', 'callback_data' => 'open:1']]]],
        'disable_notification' => true,
    ], ['photo' => ['contents' => 'synthetic-jpeg-bytes', 'filename' => 'photo.jpg']]);

    $request = Http::recorded()->first()[0];
    $parts = collect($request->data())->mapWithKeys(fn (array $part): array => [$part['name'] => $part])->all();

    expect($request->isMultipart())->toBeTrue()
        ->and($request->url())->toEndWith('/sendPhoto')
        ->and($parts['caption']['contents'])->toBe('<b>Synthetic</b> caption')
        ->and($parts['parse_mode']['contents'])->toBe('HTML')
        ->and($parts['chat_id']['contents'])->toBe('10000001')
        ->and($parts['disable_notification']['contents'])->toBe('true')
        ->and(json_decode($parts['reply_markup']['contents'], true))->toBe(['inline_keyboard' => [[['text' => 'Open', 'callback_data' => 'open:1']]]])
        ->and($parts['photo']['contents'])->toBe('synthetic-jpeg-bytes')
        ->and($parts['photo']['filename'])->toBe('photo.jpg');
});

it('downloads a file from /file/bot<token>/<path>, and fails without the token in the message', function (): void {
    Http::fake(['api.telegram.org/file/*' => Http::sequence()
        ->push('synthetic-voice-bytes')
        ->push('not here', 404)
        ->pushFailedConnection('cURL error 7: https://api.telegram.org/file/bot'.CLIENT_TOKEN.'/voice/file_1.oga')
        ->pushFailedConnection('cURL error 7: https://api.telegram.org/file/bot'.CLIENT_TOKEN.'/voice/file_1.oga')
        ->pushFailedConnection('cURL error 7: https://api.telegram.org/file/bot'.CLIENT_TOKEN.'/voice/file_1.oga')]);
    $client = app(TelegramClient::class);

    expect($client->downloadFile('voice/file_1.oga'))->toBe('synthetic-voice-bytes')
        ->and(Http::recorded()->first()[0]->url())->toBe('https://api.telegram.org/file/bot'.CLIENT_TOKEN.'/voice/file_1.oga');

    foreach ([TelegramException::class, TransportError::class] as $expected) {
        try {
            $client->downloadFile('voice/file_1.oga');
            $this->fail('The download did not fail.');
        } catch (TelegramException $e) {
            expect($e)->toBeInstanceOf($expected)
                ->and($e->getMessage())->not->toContain('TEST-homi-synthetic-token')
                ->and($e->getMessage())->toContain('downloadFile');
        }
    }
});

it('reads a capped download up to one byte past the cap and closes the transfer there, without buffering the body', function (): void {
    $pumped = 0;
    $body = new PumpStream(function (int $length) use (&$pumped): string|false {
        if ($pumped >= 10_485_760) {
            return false;
        }

        $pumped += $length;

        return str_repeat('x', $length);
    });
    Http::fake(['api.telegram.org/file/*' => fn () => Create::promiseFor(new Psr7Response(200, [], $body)), 'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    $bytes = app(TelegramClient::class)->downloadFile('voice/file_1.oga', 1000);

    expect(strlen($bytes))->toBe(1001)
        ->and($pumped)->toBeLessThan(65_536)
        ->and(Http::recorded()->first()[0]->url())->toBe('https://api.telegram.org/file/bot'.CLIENT_TOKEN.'/voice/file_1.oga');
});

it('answers a capped download whole when it is not larger than the cap', function (): void {
    Http::fake(['api.telegram.org/file/*' => Http::sequence()->push('synthetic-voice-bytes')->push('synthetic-voice-bytes')]);

    expect(app(TelegramClient::class)->downloadFile('voice/file_1.oga', 21))->toBe('synthetic-voice-bytes')
        ->and(app(TelegramClient::class)->downloadFile('voice/file_1.oga', 5))->toBe('synthe');
});

it('refuses a file path that could leave the file area, before any request', function (string $path): void {
    Http::fake();

    expect(fn () => app(TelegramClient::class)->downloadFile($path))->toThrow(InvalidArgumentException::class)
        ->and(Http::recorded())->toHaveCount(0);
})->with(['../bot/getMe', 'voice/../../x', '/etc/passwd', 'voice/file 1.oga', 'voice/file_1.oga?x=1', 'https://evil.example/x', '']);

it('reads the token at call time and keeps it out of a serialised client', function (): void {
    $client = app(TelegramClient::class);
    $serialized = serialize($client);

    config(['telegram.bot.token' => '987654321:TEST-homi-second-synthetic']);
    queueBotAnswers([]);
    unserialize($serialized)->call('getMe');

    expect($serialized)->not->toContain('TEST-homi-synthetic-token')
        ->and(Http::recorded()->first()[0]->url())->toBe('https://api.telegram.org/bot987654321:TEST-homi-second-synthetic/getMe');
});

it('counts each call once by method and result, and nothing for a call that was never sent', function (): void {
    config(['telegram.http.retries' => 0]);
    queueBotAnswers([
        Factory::response(['ok' => true, 'result' => true]),
        Factory::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403),
        Factory::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400),
        Factory::response(['ok' => false, 'error_code' => 404, 'description' => 'Not Found'], 404),
        Factory::response(['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 1', 'parameters' => ['retry_after' => 1]], 429),
    ]);
    $client = app(TelegramClient::class);

    foreach (range(1, 5) as $ignored) {
        try {
            $client->call('sendMessage', ['chat_id' => 10_000_001, 'text' => 'x']);
        } catch (TelegramException) {
        }
    }

    config(['telegram.bot.token' => '']);
    expect(fn () => $client->call('sendMessage', ['chat_id' => 10_000_001, 'text' => 'x']))->toThrow(TelegramException::class, 'not sent');

    expect(app(BotMetrics::class)->read('telegram_send_total'))->toBe([
        'method=sendMessage,result=400' => 1,
        'method=sendMessage,result=401' => 1,
        'method=sendMessage,result=403' => 1,
        'method=sendMessage,result=429' => 1,
        'method=sendMessage,result=ok' => 1,
    ]);
});

it('replaces the configured token in a description even when it is too short to look like one', function (): void {
    config(['telegram.bot.token' => '4:ab']);
    queueBotAnswers([Factory::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: token 4:ab echoed'], 400)]);

    expect(fn () => app(TelegramClient::class)->call('getMe'))
        ->toThrow(fn (TelegramException $e) => expect($e->getMessage())->not->toContain('4:ab')->and($e->description)->toBe('Bad Request: token *** echoed'));
});

it('caps retry_after at an hour, and reads it only through retryAfter()', function (): void {
    $huge = TelegramException::fromAnswer('sendMessage', 'Too Many Requests: retry after 999999', 429, 999_999);

    expect($huge instanceof TooManyRequests ? $huge->retryAfter() : null)->toBe(TooManyRequests::MAX_RETRY_AFTER)
        ->and(TooManyRequests::MAX_RETRY_AFTER)->toBe(3600)
        ->and((new ReflectionProperty(TelegramException::class, 'retryAfter'))->isPrivate())->toBeTrue();
});

it('decides fitsInteractiveWait at the configured maximum and one second above it', function (): void {
    config(['telegram.http.max_retry_after' => 5]);
    $at = TelegramException::fromAnswer('sendMessage', 'Too Many Requests', 429, 5);
    $above = TelegramException::fromAnswer('sendMessage', 'Too Many Requests', 429, 6);

    expect($at instanceof TooManyRequests ? $at->fitsInteractiveWait() : null)->toBeTrue()
        ->and($above instanceof TooManyRequests ? $above->fitsInteractiveWait() : null)->toBeFalse();
});

it('scrubs a URL-encoded token, as a pattern and as the configured value', function (): void {
    config(['telegram.bot.token' => '42:abcdefgh']);

    expect(TelegramException::scrub('GET /bot123456789%3ATEST-homi-synthetic-token/getMe'))->toBe('GET /bot***/getMe')
        ->and(TelegramException::scrub('see bot123456789%3atest-homi-synthetic-token'))->toBe('see bot***')
        ->and(TelegramException::scrub('short 42%3Aabcdefgh here'))->toBe('short *** here')
        ->and(TelegramException::scrub('secret '.rawurlencode((string) config('telegram.webhook.secret'))))->toBe('secret ***');
});

it('keeps a Telegram description only up to its second colon, so a quoted fragment and a short number never reach the message', function (): void {
    queueBotAnswers([Factory::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: can\'t parse entities: Unsupported start tag "x" at byte offset 12 <b class="tel">+998 90 12</b> call 901234'], 400)]);

    try {
        app(TelegramClient::class)->call('sendMessage', ['chat_id' => 1, 'text' => 'x', 'parse_mode' => 'HTML']);
        $this->fail('The call did not fail.');
    } catch (BadRequest $e) {
        expect($e->description)->toBe('Bad Request: can\'t parse entities')
            ->and($e->getMessage())->toBe('The Bot API method sendMessage failed (400): Bad Request: can\'t parse entities')
            ->and($e->getMessage())->not->toContain('901234')
            ->and($e->getMessage())->not->toContain('tel');
    }

    $notModified = TelegramException::fromAnswer('editMessageText', 'Bad Request: message is not modified: specified new message content 12345', 400, null);
    expect($notModified)->toBeInstanceOf(MessageNotModified::class)
        ->and($notModified->description)->toBe('Bad Request: message is not modified');
});

it('encodes the body before sending: invalid UTF-8 throws InvalidArgumentException, sends nothing, counts nothing and names no value', function (array $files): void {
    queueBotAnswers([]);

    try {
        app(TelegramClient::class)->call('sendMessage', ['chat_id' => 1, 'text' => "SENTINEL-\xB1\x31", 'reply_markup' => ['inline_keyboard' => [[['text' => "SENTINEL-\xB1", 'callback_data' => 'a:1']]]]], $files);
        $this->fail('The call did not fail.');
    } catch (InvalidArgumentException $e) {
        expect($e)->not->toBeInstanceOf(TelegramException::class)
            ->and($e->getMessage())->not->toContain('SENTINEL')
            ->and($e->getPrevious())->toBeNull();
    }

    expect(Http::recorded())->toHaveCount(0)
        ->and(app(BotMetrics::class)->read('telegram_send_total'))->toBe([]);
})->with([
    'JSON' => [[]],
    'multipart' => [['photo' => ['contents' => 'jpeg', 'filename' => 'p.jpg']]],
]);

it('waits out a 429 of 5 s after a 300 ms first attempt with the default budget', function (): void {
    $queue = queueBotAnswers([
        function (): PromiseInterface {
            test()->travel(300)->milliseconds();

            return tooManyRequests(5);
        },
        Factory::response(['ok' => true, 'result' => ['message_id' => 6]]),
    ]);

    expect(config('telegram.http.retry_budget'))->toBe(22)
        ->and(app(TelegramClient::class)->call('sendMessage', ['chat_id' => 1, 'text' => 'x']))->toBe(['message_id' => 6])
        ->and($queue->count())->toBe(0);
    Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalSeconds === 5, 1);
});

it('gives each request a timeout of at most the retry budget', function (int $timeout, int $budget, int $expected): void {
    config(['telegram.http.timeout' => $timeout, 'telegram.http.retry_budget' => $budget]);
    $seen = new ArrayObject;
    Http::fake(function (Request $request, array $options) use ($seen): PromiseInterface {
        $seen[] = $options['timeout'] ?? null;

        return Factory::response(['ok' => true, 'result' => true]);
    });

    app(TelegramClient::class)->call('getMe');

    expect($seen->getArrayCopy())->toBe([$expected]);
})->with([
    'the configured timeout' => [15, 22, 15],
    'a timeout above the budget' => [60, 22, 22],
]);

it('refuses a multipart field or a file name that is not valid UTF-8, naming the method and the field only', function (array $params, array $files, string $field): void {
    queueBotAnswers([]);

    try {
        app(TelegramClient::class)->call('sendPhoto', $params, $files);
        $this->fail('The call did not fail.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('sendPhoto')
            ->and($e->getMessage())->toContain($field)
            ->and($e->getMessage())->not->toContain('SENTINEL');
    }

    expect(Http::recorded())->toHaveCount(0)
        ->and(app(BotMetrics::class)->read('telegram_send_total'))->toBe([]);
})->with([
    'a caption' => [['chat_id' => 1, 'caption' => "SENTINEL-\xB1\x31"], ['photo' => ['contents' => 'jpeg', 'filename' => 'p.jpg']], 'caption'],
    'a file name' => [['chat_id' => 1], ['photo' => ['contents' => 'jpeg', 'filename' => "SENTINEL-\xB1.jpg"]], 'photo'],
]);

it('scrubs a double-encoded token, as a pattern and as the configured value', function (): void {
    config(['telegram.bot.token' => '42:abcdefgh']);

    expect(TelegramException::scrub('GET /bot123456789%253ATEST-homi-synthetic-token/getMe'))->toBe('GET /bot***/getMe')
        ->and(TelegramException::scrub('id 12345%253atest-homi-synthetic here'))->toBe('id bot*** here')
        ->and(TelegramException::scrub('triple 123456789%25253ATEST-homi-synthetic-token'))->toBe('triple bot***')
        ->and(TelegramException::scrub('short 42%253Aabcdefgh here'))->toBe('short *** here')
        ->and(TelegramException::scrub('secret '.rawurlencode(rawurlencode((string) config('telegram.webhook.secret')))))->toBe('secret ***');
});

it('cuts a description at the first quote as well as at the second colon, and keeps an apostrophe', function (string $description, string $kept): void {
    expect(TelegramException::fromAnswer('sendMessage', $description, 400, null)->description)->toBe($kept);
})->with([
    'a quote with a colon inside' => ['Bad Request: Wrong text "Ivan: secret phrase"', 'Bad Request: Wrong text'],
    'a quote before the second colon' => ['Bad Request: can\'t parse entities near "name: Ivan secret"', 'Bad Request: can\'t parse entities near'],
    'guillemets' => ['Bad Request: chat «Ivan Petrov» not found', 'Bad Request: chat'],
    'the second colon first' => ['Bad Request: can\'t parse entities: unsupported "x"', 'Bad Request: can\'t parse entities'],
    'no colon, no quote' => ['Forbidden', 'Forbidden'],
]);

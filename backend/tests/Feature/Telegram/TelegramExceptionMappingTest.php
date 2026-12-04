<?php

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
use App\Telegram\Client\TelegramClient;
use App\Telegram\Client\TelegramException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * WP-50, "Unit — client and kit" row 4 (created under Feature: it needs the HTTP fake): each row of the exception table
 * of "Design → Bot API client" maps to its class, through the client and through `TelegramException::fromAnswer()`.
 * The descriptions are the ones the specification names; they were not confirmed against the live Bot API.
 */

beforeEach(function (): void {
    Sleep::fake();
});

/** One Telegram answer for every request. */
function answerEveryCall(int $status, array $body): void
{
    Http::fake(['api.telegram.org/*' => Factory::response($body, $status)]);
}

it('maps each Telegram answer to its class', function (int $status, array $body, string $class): void {
    answerEveryCall($status, $body);

    try {
        app(TelegramClient::class)->call('sendMessage', ['chat_id' => 1, 'text' => 'x']);
        $this->fail('The call did not fail.');
    } catch (TelegramException $e) {
        expect($e)->toBeInstanceOf($class)
            ->and($e::class)->toBe($class)
            ->and(TelegramException::fromAnswer('sendMessage', (string) ($body['description'] ?? ''), $body['error_code'] ?? $status, $body['parameters']['retry_after'] ?? null)::class)->toBe($class);
    }
})->with([
    '429 with retry_after' => [429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 3', 'parameters' => ['retry_after' => 3]], TooManyRequests::class],
    '403 blocked' => [403, ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], ChatUnreachable::class],
    '403 deactivated' => [403, ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: user is deactivated'], ChatUnreachable::class],
    '403 kicked' => [403, ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was kicked from the group chat'], ChatUnreachable::class],
    '400 not modified' => [400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message is not modified: specified new message content and reply markup are exactly the same'], MessageNotModified::class],
    '400 to edit not found' => [400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message to edit not found'], MessageNotFound::class],
    '400 can\'t be edited' => [400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message can\'t be edited'], MessageCantBeEdited::class],
    '400 query too old' => [400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: query is too old and response timeout expired or query ID is invalid'], QueryTooOld::class],
    'another 400' => [400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], BadRequest::class],
    '401' => [401, ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], Unauthorized::class],
    '404 for an unknown token' => [404, ['ok' => false, 'error_code' => 404, 'description' => 'Not Found'], Unauthorized::class],
    '500' => [500, ['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error'], ServerError::class],
    '502 that is no Bot API answer' => [502, [], ServerError::class],
    '200 with ok false and error_code 429' => [200, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 7', 'parameters' => ['retry_after' => 7]], TooManyRequests::class],
    '200 with ok false and error_code 403' => [200, ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], ChatUnreachable::class],
]);

it('keeps another 403 and a 409 as the base class, which every caller still catches', function (int $code, string $description): void {
    answerEveryCall($code, ['ok' => false, 'error_code' => $code, 'description' => $description]);

    expect(fn () => app(TelegramClient::class)->call('sendMessage', ['chat_id' => 1, 'text' => 'x']))
        ->toThrow(fn (TelegramException $e) => expect($e::class)->toBe(TelegramException::class)->and($e->errorCode)->toBe($code));
})->with([
    'a 403 that is not about the chat' => [403, 'Forbidden: not enough rights to send text messages to the chat'],
    'a 409' => [409, 'Conflict: terminated by other getUpdates request'],
]);

it('maps a connection failure after the retries to TransportError', function (): void {
    Http::fake(['api.telegram.org/*' => fn () => throw new ConnectionException('cURL error 7: failed')]);

    expect(fn () => app(TelegramClient::class)->call('getMe'))->toThrow(TransportError::class);
});

it('reads retry_after, and waits 30 s when a 429 names none', function (): void {
    $named = TelegramException::fromAnswer('sendMessage', 'Too Many Requests: retry after 3', 429, 3);
    $unnamed = TelegramException::fromAnswer('sendMessage', 'Too Many Requests', 429, null);

    expect($named)->toBeInstanceOf(TooManyRequests::class)
        ->and($named instanceof TooManyRequests ? $named->retryAfter() : null)->toBe(3)
        ->and($named instanceof TooManyRequests ? $named->fitsInteractiveWait() : null)->toBeTrue()
        ->and($unnamed instanceof TooManyRequests ? $unnamed->retryAfter() : null)->toBe(TooManyRequests::DEFAULT_RETRY_AFTER)
        ->and($unnamed instanceof TooManyRequests ? $unnamed->fitsInteractiveWait() : null)->toBeFalse();
});

it('builds every message from the method and the scrubbed description: no token, no secret, no chat id, no phone', function (): void {
    $e = TelegramException::fromAnswer('sendMessage', 'Bad Request: chat 10000001 of bot123456789:TEST-homi-synthetic-token, secret '.config('telegram.webhook.secret').', phone +998000000001', 400, null);

    expect($e->getMessage())->toBe('The Bot API method sendMessage failed (400): Bad Request: chat *** of bot***, secret ***, phone +***')
        ->and($e->description)->not->toContain('10000001')
        ->and($e->description)->not->toContain('998000000001');
});

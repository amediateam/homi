<?php

use App\Events\Telegram\ChatUnreachable;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Delivery\DeliveryPause;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\TelegramBot;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Tests\Support\Telegram\FakeBotApi;

final class PacedTelegramTestJob implements PacedTelegramJob
{
    use InteractsWithQueue;

    private ?TelegramBot $bot = null;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    /** @return list<PaceTelegramSends> */
    public function middleware(): array
    {
        return [new PaceTelegramSends(1)];
    }

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    public function send(int $chatId): void
    {
        $this->bot->sendMessage(['chat_id' => $chatId, 'text' => 'Test alert']);
    }

    public function edit(int $chatId): void
    {
        $this->bot->editMessageText(['chat_id' => $chatId, 'message_id' => 7, 'text' => 'Withdrawn']);
    }
}

/**
 * Calls `$call` up to `$times` times, catching a definite refusal after each; answers how the calls ended.
 *
 * @param  Closure(): void  $call
 * @return list<string>
 */
function refusedCalls(Closure $call, int $times): array
{
    $outcomes = [];

    for ($i = 0; $i < $times; $i++) {
        try {
            $call();
            $outcomes[] = 'ok';
        } catch (BadRequest) {
            $outcomes[] = 'refused';
        } catch (LogicException) {
            $outcomes[] = 'blocked';
        }
    }

    return $outcomes;
}

it('releases a paced job on pause and on a short 429 without sleeping', function (): void {
    $job = (new PacedTelegramTestJob)->withFakeQueueInteractions();
    $middleware = $job->middleware()[0];
    $bot = FakeBotApi::install();
    $send = static fn (PacedTelegramTestJob $job) => $job->send(42);

    $pause = app(DeliveryPause::class);
    $pause->on();
    $middleware->handle($job, $send);
    $job->assertReleased(60);
    $bot->assertNothingSent();

    $pause->off();
    $bot->answer('sendMessage', FakeBotApi::tooManyRequests(3));
    $middleware->handle($job, $send);
    $job->assertReleased(3);
    expect($bot->methods())->toBe(['sendMessage']);
    Sleep::assertNeverSlept();
});

it('fails a paced job whose outcome could already have reached the chat', function (): void {
    $job = (new PacedTelegramTestJob)->withFakeQueueInteractions();
    $bot = FakeBotApi::install()->answer('sendMessage', FakeBotApi::serverError());
    $middleware = $job->middleware()[0];

    $middleware->handle($job, static fn (PacedTelegramTestJob $job) => $job->send(42));

    $job->assertFailed()->assertNotReleased();
    expect($bot->methods())->toBe(['sendMessage']);
});

it('releases a generic 403 and signals chat loss only for a chat refusal', function (array $answer, bool $blocked): void {
    Event::fake([ChatUnreachable::class]);
    $job = (new PacedTelegramTestJob)->withFakeQueueInteractions();
    FakeBotApi::install()->answer('sendMessage', $answer);

    $job->middleware()[0]->handle($job, static fn (PacedTelegramTestJob $job) => $job->send(42));

    Event::assertDispatchedTimes(ChatUnreachable::class, $blocked ? 1 : 0);
    if ($blocked) {
        $job->assertNotReleased();
    } else {
        $job->assertReleased(60);
    }
})->with([
    'proxy refusal' => [['status' => 403, 'body' => 'Forbidden'], false],
    'chat unreachable' => [FakeBotApi::blocked(), true],
]);

it('puts the paced job deadline into the Laravel payload', function (): void {
    $this->freezeSecond();
    $queue = new class extends SyncQueue
    {
        public function payload(PacedTelegramTestJob $job): string
        {
            return $this->createPayload($job, 'notifications');
        }
    };
    $payload = json_decode($queue->payload(new PacedTelegramTestJob), true);

    expect($payload['retryUntil'])->toBe(now()->addHours(6)->getTimestamp())
        ->and($payload['maxTries'])->toBeNull()
        ->and($payload['data']['command'])->not->toContain(PaceTelegramSends::class, 'chatId');
});

it('keeps a job that is not an edit to one call, even after a definite refusal', function (): void {
    $job = (new PacedTelegramTestJob)->withFakeQueueInteractions();
    $bot = FakeBotApi::install()->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: chat not found'), FakeBotApi::ok());
    $outcomes = [];

    $job->middleware()[0]->handle($job, function (PacedTelegramTestJob $job) use (&$outcomes): void {
        $outcomes = refusedCalls(fn () => $job->send(42), 2);
    });

    expect($outcomes)->toBe(['refused', 'blocked'])
        ->and($bot->methods())->toBe(['sendMessage']);
});

it('allows an edit job at most two follow-up calls, each after a definite refusal', function (): void {
    $job = (new PacedTelegramTestJob)->withFakeQueueInteractions();
    $refused = FakeBotApi::error(400, 'Bad Request: wrong file identifier');
    $bot = FakeBotApi::install()->answer('editMessageText', $refused, $refused, $refused, FakeBotApi::ok());
    $middleware = new PaceTelegramSends(1, repeatableEdit: true);
    $outcomes = [];

    $middleware->handle($job, function (PacedTelegramTestJob $job) use (&$outcomes): void {
        $outcomes = refusedCalls(fn () => $job->edit(42), 4);
    });

    expect($outcomes)->toBe(['refused', 'refused', 'refused', 'blocked'])
        ->and($bot->methods())->toBe(['editMessageText', 'editMessageText', 'editMessageText']);
});

it('allows no follow-up of an edit that Telegram accepted', function (): void {
    $job = (new PacedTelegramTestJob)->withFakeQueueInteractions();
    $bot = FakeBotApi::install();
    $outcomes = [];

    (new PaceTelegramSends(1, repeatableEdit: true))->handle($job, function (PacedTelegramTestJob $job) use (&$outcomes): void {
        $outcomes = refusedCalls(fn () => $job->edit(42), 2);
    });

    expect($outcomes)->toBe(['ok', 'blocked'])
        ->and($bot->methods())->toBe(['editMessageText']);
});

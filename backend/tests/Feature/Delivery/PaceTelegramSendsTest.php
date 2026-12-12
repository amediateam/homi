<?php

use App\Jobs\Middleware\PaceTelegramSends;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Delivery\DeliveryPause;
use App\Telegram\Client\TelegramBot;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Sleep;
use Tests\Support\Telegram\FakeBotApi;

final class PacedTelegramTestJob implements PacedTelegramJob
{
    use InteractsWithQueue;

    public int $tries = 5;

    private ?TelegramBot $bot = null;

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    public function send(int $chatId): void
    {
        $this->bot->sendMessage(['chat_id' => $chatId, 'text' => 'Test alert']);
    }
}

it('releases a paced job on pause and on a short 429 without sleeping', function (): void {
    $job = (new PacedTelegramTestJob)->withFakeQueueInteractions();
    $middleware = new PaceTelegramSends(1, 42);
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
    $middleware = new PaceTelegramSends(1, 42);

    $middleware->handle($job, static fn (PacedTelegramTestJob $job) => $job->send(42));

    $job->assertFailed()->assertNotReleased();
    expect($bot->methods())->toBe(['sendMessage']);
});

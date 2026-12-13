<?php

use App\Enums\NoticeKind;
use App\Jobs\Notices\SendBotNotice;
use App\Models\BotNotice;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('makes one Telegram send for two concurrent claims of the same notice', function (): void {
    $request = NoticeFixtures::request();
    $requestId = $request->id;
    $ownerId = $request->owner_id;
    $start = microtime(true) + 2;

    $claim = static function () use ($requestId, $ownerId, $start): int {
        config(['telegram.bot.token' => '123456789:TEST-homi-synthetic-token', 'cache.default' => 'array']);
        $bot = FakeBotApi::install()->during('sendMessage', static function (): void {
            usleep(300_000);
        });
        $job = (new SendBotNotice(NoticeKind::RequestNew, $requestId, '', $ownerId))->withFakeQueueInteractions();
        $job->usePacedTelegramBot(new TelegramBot(app(TelegramClient::class)));
        $remaining = $start - microtime(true);
        if ($remaining > 0) {
            usleep((int) ($remaining * 1_000_000));
        }
        app()->call([$job, 'handle']);

        return count($bot->calls());
    };

    expect(concurrently([$claim, $claim]))->toEqualCanonicalizing([0, 1]);
    expect(BotNotice::query()->sole())->status->toBe('sent')->message_id->toBe(1001);
});

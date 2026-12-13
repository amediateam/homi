<?php

use App\Enums\ContactRequestStatus;
use App\Enums\Identity\BotChatState;
use App\Enums\NoticeKind;
use App\Exceptions\Owner\PersonalDataWriteFailed;
use App\Jobs\Notices\EraseBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Models\BotNotice;
use App\Models\UserSetting;
use App\Services\Delivery\DeliveryPause;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Bot\WizardReferenceFixture;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('claims once and never creates a second copy', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();

    NoticeFixtures::send($request->id, $request->owner_id);
    NoticeFixtures::send($request->id, $request->owner_id);

    expect($bot->calls())->toHaveCount(1)
        ->and(BotNotice::query()->sole())->status->toBe('sent')->message_id->toBe(1001);
});

it('does not send a stale or gone request', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $request->update(['status' => ContactRequestStatus::Given]);

    NoticeFixtures::send($request->id, $request->owner_id);
    NoticeFixtures::send((string) Str::ulid(), $request->owner_id);

    expect($bot->calls())->toBe([])
        ->and(BotNotice::query()->sole()->fail_reason)->toBe('stale');
});

it('releases a fresh claim and retires an old claim as unknown', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $notice = BotNotice::factory()->create([
        'kind' => NoticeKind::RequestNew, 'subject' => $request->id, 'user_id' => $request->owner_id, 'claimed_at' => now(),
    ]);

    NoticeFixtures::send($request->id, $request->owner_id)->assertReleased(60);
    $this->travel(5)->minutes();
    NoticeFixtures::send($request->id, $request->owner_id);

    expect($notice->refresh()->status)->toBe('unknown')->and($bot->calls())->toBe([]);
});

it('sends silently during quiet hours', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30:00', 'Asia/Tashkent')->utc());
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    UserSetting::factory()->for($request->owner)->create();

    NoticeFixtures::send($request->id, $request->owner_id)->assertNotReleased();

    expect($bot->calls()[0][1]['disable_notification'])->toBeTrue();
});

it('marks a 403 as blocked', function (): void {
    FakeBotApi::install()->answer('sendMessage', FakeBotApi::blocked());
    $request = NoticeFixtures::request();

    NoticeFixtures::send($request->id, $request->owner_id)->assertNotReleased();

    expect($request->owner->refresh()->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and(BotNotice::query()->sole())->status->toBe('failed')->fail_reason->toBe('blocked');
});

it('drops the claim when a definite deferral allows a retry', function (bool $paused): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    if ($paused) {
        app(DeliveryPause::class)->on();
    } else {
        $bot->answer('sendMessage', FakeBotApi::tooManyRequests(17));
    }

    $job = NoticeFixtures::send($request->id, $request->owner_id);
    $paused ? $job->assertReleased() : $job->assertReleased(17);
    expect(BotNotice::query()->count())->toBe(0);
    app(DeliveryPause::class)->off();
    $this->travel(18)->seconds();
    NoticeFixtures::send($request->id, $request->owner_id);

    expect(BotNotice::query()->sole()->status)->toBe('sent');
})->with(['429' => false, 'paused' => true]);

it('records an ambiguous outcome once and never resends', function (array|string $answer): void {
    $bot = FakeBotApi::install()->answer('sendMessage', $answer);
    $request = NoticeFixtures::request();

    NoticeFixtures::send($request->id, $request->owner_id);
    NoticeFixtures::send($request->id, $request->owner_id);

    expect($bot->calls())->toHaveCount(1)->and(BotNotice::query()->sole()->status)->toBe('unknown')
        ->and(app(BotMetrics::class)->read('notice_unknown_total'))->toBe(['_' => 1])
        ->and(app(BotMetrics::class)->read('bot_notice_total'))->toBe(['kind=request_new,result=unknown' => 1]);
})->with([
    '5xx' => [FakeBotApi::serverError()],
    'transport' => [FakeBotApi::connectionFailure()],
    'missing message id' => [FakeBotApi::ok([])],
]);

it('keeps a bounded permanent reason for a bad request', function (): void {
    $bot = FakeBotApi::install()->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: invalid chat'));
    $request = NoticeFixtures::request();

    NoticeFixtures::send($request->id, $request->owner_id);
    NoticeFixtures::send($request->id, $request->owner_id);

    expect($bot->calls())->toHaveCount(1)
        ->and(BotNotice::query()->sole())->status->toBe('failed')->fail_reason->toBe('bad_request');
});

it('releases a missing configuration without retaining the claim', function (): void {
    config(['telegram.bot.token' => '']);
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();

    NoticeFixtures::send($request->id, $request->owner_id)->assertReleased(300);

    expect($bot->calls())->toBe([])->and(BotNotice::query()->count())->toBe(0);
});

it('uses a separate occasion for each give', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    foreach ([now(), now()->addSecond()] as $answer) {
        $this->travelTo($answer);
        $request->update(['status' => ContactRequestStatus::Given, 'answered_at' => $answer]);
        NoticeFixtures::send($request->id, $request->seeker_id, NoticeKind::RequestGiven, (string) $answer->timestamp);
    }

    expect(BotNotice::query()->where('status', 'sent')->count())->toBe(2)->and($bot->calls())->toHaveCount(2);
});

it('releases a 401 claim and records exactly one accepted message after retry', function (): void {
    $bot = FakeBotApi::install()->answer('sendMessage', FakeBotApi::unauthorized());
    $request = NoticeFixtures::request();

    NoticeFixtures::send($request->id, $request->owner_id)->assertReleased(60);
    expect(BotNotice::query()->count())->toBe(0);

    $this->travel(60)->seconds();
    NoticeFixtures::send($request->id, $request->owner_id);
    NoticeFixtures::send($request->id, $request->owner_id);

    expect($bot->methods())->toBe(['sendMessage', 'sendMessage'])
        ->and($bot->result(0))->toBeNull()->and($bot->result(1)['message_id'])->toBe(1001)
        ->and(BotNotice::query()->sole()->status)->toBe('sent');
});

it('skips an unwritable chat before calling Telegram', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $request->owner->forceFill(['bot_chat_state' => BotChatState::Blocked])->save();

    NoticeFixtures::send($request->id, $request->owner_id);

    expect($bot->methods())->toBe([])
        ->and(BotNotice::query()->sole())->status->toBe('failed')->fail_reason->toBe('chat_unreachable');
});

it('records a late success when a duplicate has already retired the claim as unknown', function (): void {
    Queue::fake();
    $request = NoticeFixtures::request();
    $bot = FakeBotApi::install()->during('sendMessage', function () use ($request): void {
        $this->travel(5)->minutes();
        NoticeFixtures::send($request->id, $request->owner_id);
        expect(BotNotice::query()->sole()->status)->toBe('unknown');
    });

    NoticeFixtures::send($request->id, $request->owner_id);

    expect($bot->methods())->toBe(['sendMessage'])
        ->and(BotNotice::query()->sole())->status->toBe('sent')->message_id->toBe(1001)->chat_id->toBe($request->owner->telegram_user_id);
    Queue::assertNotPushed(EraseBotNotice::class);
});

it('keeps the seekers quote on one escaped line', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $request->update(['message' => "<b>\nНомер дали\r\n\u{2028}Можно?</b>"]);

    NoticeFixtures::send($request->id, $request->owner_id);

    expect($bot->calls()[0][1]['text'])->toContain('«&lt;b&gt; Номер дали Можно?&lt;/b&gt;»')
        ->not->toContain("\nНомер дали\n");
});

it('redacts a failed finish write before it can be stored in failed jobs', function (): void {
    $request = NoticeFixtures::request();
    FakeBotApi::install();
    $chat = (string) $request->owner->telegram_user_id;
    $job = new SendBotNotice(NoticeKind::RequestNew, $request->id, '', $request->owner_id);
    Queue::connection('database')->pushOn('notifications', $job);
    $payload = DB::table('jobs')->sole()->payload;
    $job->usePacedTelegramBot(new TelegramBot(app(TelegramClient::class)));
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($chat): void {
        if (str_starts_with($sql, 'update "bot_notices"') && in_array((int) $chat, $bindings, true)) {
            throw new QueryException('test', $sql, $bindings, new RuntimeException('Injected finish failure'));
        }
    });

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    try {
        app()->call([$job, 'handle']);
        $this->fail('Expected a sanitized ledger write exception.');
    } catch (PersonalDataWriteFailed $failure) {
        app('queue.failer')->log('database', 'notifications', $payload, $failure);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
    }

    $failed = DB::table('failed_jobs')->sole();
    expect($failed->exception)->toContain(PersonalDataWriteFailed::class)->not->toContain($chat)
        ->and($failed->payload)->not->toContain($chat);
});

it('logs a bounded warning when the notice title uses its fallback', function (): void {
    $bot = FakeBotApi::install();
    WizardReferenceFixture::bind()->down = true;
    Log::spy();
    $request = NoticeFixtures::request();

    NoticeFixtures::send($request->id, $request->owner_id);

    Log::shouldHaveReceived('warning')->once()->with('bot.notice.summary_fallback', ['count' => 1]);
    expect($bot->calls()[0][1]['text'])->toContain('Отклик на квартиру');
});

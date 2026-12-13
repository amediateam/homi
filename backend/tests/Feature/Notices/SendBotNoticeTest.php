<?php

use App\Enums\ContactRequestStatus;
use App\Enums\Identity\BotChatState;
use App\Enums\NoticeKind;
use App\Models\BotNotice;
use App\Models\UserSetting;
use App\Services\Delivery\DeliveryPause;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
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

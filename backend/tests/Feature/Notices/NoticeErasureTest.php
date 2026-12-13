<?php

use App\Enums\NoticeKind;
use App\Jobs\Notices\EraseBotNotice;
use App\Models\BotNotice;
use App\Services\Privacy\ErasureService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ErasureFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('erases the owner copy of a request and deletes the seekers ledger rows', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();

    NoticeFixtures::send($request->id, $request->owner_id);
    BotNotice::factory()->create(['user_id' => $request->seeker_id, 'kind' => NoticeKind::RequestExpired, 'subject' => $request->id]);

    $receipt = app(ErasureService::class)->erase($request->seeker, 'bot');

    expect($receipt->tables['bot_notices'])->toBe(1)
        ->and($request->fresh())->toBeNull()->and(BotNotice::query()->count())->toBe(0);
    $job = Queue::pushed(EraseBotNotice::class)->sole()->withFakeQueueInteractions();
    expect($job->userId)->toBe($request->owner_id)->and($job->messageId)->toBe(1001);

    $this->travel(1)->seconds();
    $job->middleware()[1]->handle($job, static fn (EraseBotNotice $job) => $job->handle());

    expect($bot->calls()[1])->toBe(['editMessageText', [
        'text' => 'Отклик удалён по просьбе пользователя',
        'parse_mode' => 'HTML',
        'reply_markup' => ['inline_keyboard' => []],
        'link_preview_options' => ['is_disabled' => true],
        'chat_id' => $request->owner->telegram_user_id,
        'message_id' => 1001,
    ]]);
});

it('redacts a request notice accepted during seeker erasure', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $request = NoticeFixtures::request();
    $bot = FakeBotApi::install()->during('sendMessage', static function () use ($request): void {
        app(ErasureService::class)->erase($request->seeker, 'bot');
    });

    NoticeFixtures::send($request->id, $request->owner_id);

    expect($bot->methods())->toBe(['sendMessage'])
        ->and(BotNotice::query()->count())->toBe(0);
    Queue::assertPushed(EraseBotNotice::class, fn (EraseBotNotice $job) => $job->userId === $request->owner_id && $job->messageId === 1001);
});

it('prunes every notice status by creation date', function (): void {
    $old = now()->subDays(91);
    foreach (['claimed', 'sent', 'failed', 'unknown'] as $status) {
        BotNotice::factory()->create(['status' => $status, 'created_at' => $old]);
    }
    $recent = BotNotice::factory()->create(['created_at' => now()->subDays(89)]);

    $this->artisan('model:prune', ['--model' => [BotNotice::class]])->assertSuccessful();

    expect(BotNotice::query()->sole()->id)->toBe($recent->id);
});

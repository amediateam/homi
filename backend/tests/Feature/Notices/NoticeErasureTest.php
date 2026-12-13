<?php

use App\Enums\ContactRequestStatus;
use App\Enums\NoticeKind;
use App\Enums\RedactionCause;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\EraseBotNotice;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Services\Privacy\ErasureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ErasureFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('redacts both owner copies and deletes the seekers ledger rows', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $second = ContactRequest::factory()->for($request->seeker, 'seeker')->create();
    $second->owner->forceFill(['telegram_user_id' => $request->owner->telegram_user_id + 1, 'bot_chat_state' => 'active'])->save();

    NoticeFixtures::send($request->id, $request->owner_id);
    NoticeFixtures::send($second->id, $second->owner_id);
    BotNotice::factory()->create(['user_id' => $request->seeker_id, 'kind' => NoticeKind::RequestExpired, 'subject' => $request->id]);

    $receipt = app(ErasureService::class)->erase($request->seeker, 'bot');

    expect($receipt->tables['bot_notices'])->toBe(1)
        ->and($request->fresh())->toBeNull()->and($second->fresh())->toBeNull()
        ->and(BotNotice::query()->where('status', BotNotice::ERASING)->count())->toBe(2);
    $this->travel(1)->seconds();
    foreach (Queue::pushed(EraseBotNotice::class) as $job) {
        runNoticeErasure($job);
    }

    expect(BotNotice::query()->count())->toBe(0);
    foreach ([$request, $second] as $offset => $copy) {
        expect($bot->calls()[2 + $offset])->toBe(['editMessageText', [
            'text' => 'Отклик удалён по просьбе пользователя',
            'parse_mode' => 'HTML',
            'reply_markup' => ['inline_keyboard' => []],
            'link_preview_options' => ['is_disabled' => true],
            'chat_id' => $copy->owner->telegram_user_id,
            'message_id' => 1001 + $offset,
        ]]);
    }
});

function runNoticeErasure(EraseBotNotice $job): void
{
    $job->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, static fn (EraseBotNotice $job) => $job->handle());
}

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
        ->and(BotNotice::query()->sole())->status->toBe(BotNotice::ERASING)->message_id->toBe(1001);
    $this->travel(1)->seconds();
    runNoticeErasure(Queue::pushed(EraseBotNotice::class)->sole());
    expect($bot->methods())->toBe(['sendMessage', 'editMessageText'])->and(BotNotice::query()->count())->toBe(0);
});

it('prunes every notice status by creation date', function (): void {
    $old = now()->subDays(91);
    foreach (['claimed', 'sent', 'failed', 'unknown'] as $status) {
        BotNotice::factory()->create(['kind' => NoticeKind::RequestGiven, 'status' => $status, 'created_at' => $old]);
    }
    $recent = BotNotice::factory()->create(['kind' => NoticeKind::RequestGiven, 'created_at' => now()->subDays(89)]);

    $this->artisan('model:prune', ['--model' => [BotNotice::class]])->assertSuccessful();

    expect(BotNotice::query()->sole()->id)->toBe($recent->id);
});

it('redacts the owner copy as pruned on day 91, and an erasure before the edit lands keeps the erasure wording', function (bool $erasedFirst): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    NoticeFixtures::send($request->id, $request->owner_id);
    $request->update(['status' => ContactRequestStatus::Given, 'answered_at' => now()]);
    $notice = BotNotice::query()->sole();

    $this->travel(91)->days();
    $this->artisan('model:prune', ['--model' => [BotNotice::class]])->assertSuccessful();
    $this->artisan('requests:prune-texts')->assertSuccessful();
    Queue::assertNotPushed(EditBotNotice::class);
    expect($notice->refresh())->status->toBe(BotNotice::ERASING)->redaction_cause->toBe(RedactionCause::Pruned)
        ->and($notice->redaction_started_at)->not->toBeNull()->and($notice->redacted_at)->toBeNull();
    if ($erasedFirst) {
        app(ErasureService::class)->erase($request->seeker, 'bot');
        expect($notice->refresh()->redaction_cause)->toBe(RedactionCause::Erased);
    }

    $this->travel(1)->seconds();
    runNoticeErasure(Queue::pushed(EraseBotNotice::class)->last());
    expect($bot->calls()[1][0])->toBe('editMessageText')
        ->and($bot->calls()[1][1]['text'])->toBe($erasedFirst ? 'Отклик удалён по просьбе пользователя' : 'Имя и сообщение удалены по сроку хранения.')
        ->and($bot->calls()[1][1]['reply_markup']['inline_keyboard'])->toBe([])
        ->and($notice->fresh())->toBeNull();
})->with(['pruned' => false, 'erased before the edit' => true]);

it('prunes an owner notice seven days after text pruning or when its request is missing', function (): void {
    $request = NoticeFixtures::request();
    $request->update(['texts_erased_at' => now()->subDays(6)]);
    $copy = BotNotice::factory()->create(['subject' => $request->id, 'user_id' => $request->owner_id]);
    BotNotice::factory()->create();
    $tombstone = BotNotice::factory()->create(['status' => BotNotice::ERASING]);

    $this->artisan('model:prune', ['--model' => [BotNotice::class]])->assertSuccessful();
    expect(BotNotice::query()->pluck('id')->all())->toEqualCanonicalizing([$copy->id, $tombstone->id]);

    $this->travel(1)->days();
    $this->artisan('model:prune', ['--model' => [BotNotice::class]])->assertSuccessful();
    expect(BotNotice::query()->sole()->id)->toBe($tombstone->id);
});

it('sweeps a redaction after its original job exhausts retries', function (): void {
    Storage::fake('erasure-ledger');
    config(['queue.default' => 'database', 'erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $this->freezeSecond();
    $bot = FakeBotApi::install()->answer('editMessageText', FakeBotApi::serverError());
    $request = NoticeFixtures::request();
    NoticeFixtures::send($request->id, $request->owner_id);
    app(ErasureService::class)->erase($request->seeker, 'bot');
    $notice = BotNotice::query()->sole();

    $this->travel(1)->seconds();
    $work = ['connection' => 'database', '--queue' => 'notifications', '--once' => true, '--sleep' => 0];
    $this->artisan('queue:work', $work)->assertSuccessful();
    expect($bot->methods())->toBe(['sendMessage', 'editMessageText']);
    $this->artisan('notices:sweep-erasing')->assertSuccessful();
    expect(DB::table('jobs')->where('queue', 'notifications')->count())->toBe(1);

    $this->travel(7)->hours();
    $this->artisan('queue:work', $work)->assertSuccessful();
    expect(DB::table('failed_jobs')->where('queue', 'notifications')->count())->toBe(1)
        ->and($notice->refresh()->status)->toBe(BotNotice::ERASING);

    $this->artisan('notices:sweep-erasing')->assertSuccessful();
    $this->artisan('queue:work', $work)->assertSuccessful();
    expect($bot->methods())->toBe(['sendMessage', 'editMessageText', 'editMessageText'])->and($notice->fresh())->toBeNull();
});

it('deletes the tombstone on a terminal Telegram edit response', function (array $response): void {
    Queue::fake();
    FakeBotApi::install()->answer('editMessageText', $response);
    $request = NoticeFixtures::request();
    $notice = BotNotice::factory()->create([
        'subject' => $request->id, 'user_id' => $request->owner_id, 'status' => BotNotice::ERASING,
        'chat_id' => $request->owner->telegram_user_id, 'message_id' => 1001,
    ]);

    runNoticeErasure(new EraseBotNotice($notice->id, $notice->user_id));

    expect($notice->fresh())->toBeNull();
})->with([
    'not found' => [FakeBotApi::error(400, 'Bad Request: message to edit not found')],
    'cannot edit' => [FakeBotApi::error(400, "Bad Request: message can't be edited")],
    'not modified' => [FakeBotApi::notModified()],
]);

it('cannot schedule a redaction for an unknown owner notice without a message id', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $request = NoticeFixtures::request();
    $notice = BotNotice::factory()->create(['subject' => $request->id, 'user_id' => $request->owner_id, 'status' => 'unknown']);

    app(ErasureService::class)->erase($request->seeker, 'bot');

    Queue::assertNotPushed(EraseBotNotice::class);
    expect($notice->refresh())->status->toBe('unknown')->message_id->toBeNull();
    $this->artisan('model:prune', ['--model' => [BotNotice::class]])->assertSuccessful();
    expect($notice->fresh())->toBeNull();
});

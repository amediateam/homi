<?php

use App\Console\Commands\Notices\SweepErasingNotices;
use App\Enums\NoticeKind;
use App\Enums\OwnerListingStatus;
use App\Enums\RedactionCause;
use App\Events\Owner\OwnerListingErased;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Jobs\Notices\EraseBotNotice;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Notices\OwnerNoticeRedactor;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ErasureFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-89, part A second fix round: one redactor for every path that removes a seeker's text (P17), tombstones that
 * outlive both users (P18), retention that waits for the edit (P19) and the bounded sweep (P20).
 */

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('local');
    Storage::fake('public');
    Event::fake([OwnerListingErased::class, OwnerListingWithdrawn::class]);
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
});

function runRedaction(EraseBotNotice $job): void
{
    $job->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, static fn (EraseBotNotice $job) => $job->handle());
}

/** @return array{text: mixed, chat_id: mixed, message_id: mixed} */
function redactionEdit(FakeBotApi $bot, int $index): array
{
    [$method, $params] = $bot->calls()[$index];
    expect($method)->toBe('editMessageText');

    return ['text' => $params['text'], 'chat_id' => $params['chat_id'], 'message_id' => $params['message_id']];
}

it('leaves an erasing pruned tombstone when owner:purge deletes the requests on day 90, then renders texts_pruned', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    NoticeFixtures::send($request->id, $request->owner_id);
    $request->ownerListing->forceFill(['status' => OwnerListingStatus::Removed, 'left_feed_at' => now()])->save();

    $this->travel(90)->days();
    $this->travel(1)->seconds();
    $this->artisan('owner:purge')->expectsOutputToContain('1 owner listings purged')->assertSuccessful();

    $notice = BotNotice::query()->sole();
    expect($request->fresh())->toBeNull()
        ->and($notice)->status->toBe(BotNotice::ERASING)->redaction_cause->toBe(RedactionCause::Pruned)
        ->and($notice->redaction_started_at)->not->toBeNull();

    $this->travel(1)->seconds();
    runRedaction(Queue::pushed(EraseBotNotice::class)->sole());
    expect(redactionEdit($bot, 1))->toBe([
        'text' => 'Имя и сообщение удалены по сроку хранения.', 'chat_id' => $request->owner->telegram_user_id, 'message_id' => 1001,
    ])->and(BotNotice::query()->count())->toBe(0);
});

it('runs requests:prune-texts before owner:purge, and the bot_notices eraser before every request and listing delete', function (): void {
    $events = collect(app(Schedule::class)->events());
    $at = fn (string $command): string => (string) $events->first(fn ($event): bool => str_contains((string) $event->command, $command))?->expression;
    $tables = array_keys(config('erasure.tables'));
    $order = array_flip($tables);

    expect($at('requests:prune-texts'))->toBe('30 4 * * *')
        ->and($at('owner:purge'))->toBe('45 4 * * *')
        ->and(config('erasure.tables.bot_notices.strategy'))->toBe('custom')
        ->and($order['bot_notices'])->toBeLessThan($order['contact_requests'])
        ->and($order['contact_requests'])->toBeLessThan($order['owner_listings'])
        ->and($order['owner_listings'])->toBeLessThan($order['users']);
});

it('still edits the owner message when the seeker and then the owner erase before the queue runs', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $chat = $request->owner->telegram_user_id;
    NoticeFixtures::send($request->id, $request->owner_id);

    app(ErasureService::class)->erase($request->seeker, 'bot');
    app(ErasureService::class)->erase($request->owner, 'bot');

    $notice = BotNotice::query()->sole();
    expect(User::query()->count())->toBe(0)
        ->and($notice)->status->toBe(BotNotice::ERASING)->user_id->toBeNull()->redaction_cause->toBe(RedactionCause::Erased);

    $this->travel(1)->seconds();
    foreach (Queue::pushed(EraseBotNotice::class) as $job) {
        runRedaction($job);
    }

    expect(redactionEdit($bot, 1))->toBe([
        'text' => BotText::get('requests.owner.erased', [], BotLocale::fromLanguageCode(null)), 'chat_id' => $chat, 'message_id' => 1001,
    ])->and($bot->methods())->toBe(['sendMessage', 'editMessageText'])
        ->and(BotNotice::query()->count())->toBe(0);
});

it('redacts every seeker text in the owner chat when the owner erases first', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $second = ContactRequest::factory()->on($request->ownerListing)->create();
    $chat = $request->owner->telegram_user_id;
    NoticeFixtures::send($request->id, $request->owner_id);
    $this->travel(1)->seconds();
    NoticeFixtures::send($second->id, $request->owner_id);
    $moderation = BotNotice::factory()->create([
        'user_id' => $request->owner_id, 'kind' => NoticeKind::OwnerPublished, 'status' => 'sent',
        'chat_id' => $chat, 'message_id' => 7021,
    ]);

    $receipt = app(ErasureService::class)->erase($request->owner, 'bot');

    expect($receipt->tables['bot_notices'])->toBe(0)
        ->and(ContactRequest::query()->count())->toBe(0)
        ->and(BotNotice::query()->pluck('status')->all())->toBe([BotNotice::ERASING, BotNotice::ERASING, BotNotice::ERASING])
        ->and($moderation->refresh()->redaction_cause)->toBe(RedactionCause::Erased)
        ->and(BotNotice::query()->whereNotNull('user_id')->count())->toBe(0);

    foreach (Queue::pushed(EraseBotNotice::class) as $job) {
        $this->travel(1)->seconds();
        runRedaction($job);
    }

    $text = BotText::get('requests.owner.erased', [], BotLocale::fromLanguageCode(null));
    expect([redactionEdit($bot, 2), redactionEdit($bot, 3), redactionEdit($bot, 4)])->toEqualCanonicalizing([
        ['text' => $text, 'chat_id' => $chat, 'message_id' => 1001],
        ['text' => $text, 'chat_id' => $chat, 'message_id' => 1002],
        ['text' => 'Объявление удалено', 'chat_id' => $chat, 'message_id' => 7021],
    ])->and(BotNotice::query()->count())->toBe(0);
});

it('redacts a message that lands during the owner erasure', function (): void {
    $request = NoticeFixtures::request();
    $chat = $request->owner->telegram_user_id;
    $bot = FakeBotApi::install()->during('sendMessage', static function () use ($request): void {
        app(ErasureService::class)->erase($request->owner, 'bot');
    });

    NoticeFixtures::send($request->id, $request->owner_id);

    $notice = BotNotice::query()->sole();
    expect($bot->methods())->toBe(['sendMessage'])
        ->and($notice)->status->toBe(BotNotice::ERASING)->user_id->toBeNull()->message_id->toBe(1001)
        ->redaction_cause->toBe(RedactionCause::Erased)
        ->and($notice->redaction_started_at)->not->toBeNull();

    $this->travel(1)->seconds();
    runRedaction(Queue::pushed(EraseBotNotice::class)->sole());
    expect(redactionEdit($bot, 1)['chat_id'])->toBe($chat)->and(BotNotice::query()->count())->toBe(0);
});

it('never prunes a notice whose redaction started and did not land', function (): void {
    $old = now()->subDays(120);
    $pending = BotNotice::factory()->create([
        'status' => 'sent', 'chat_id' => 1, 'message_id' => 1, 'created_at' => $old, 'redaction_started_at' => $old,
    ]);
    $tombstone = BotNotice::factory()->create([
        'status' => BotNotice::ERASING, 'chat_id' => 1, 'message_id' => 2, 'created_at' => $old,
        'redaction_cause' => RedactionCause::Pruned, 'redaction_started_at' => $old,
    ]);
    BotNotice::factory()->create(['status' => 'sent', 'created_at' => $old, 'redaction_started_at' => $old, 'redacted_at' => $old]);

    $this->artisan('model:prune', ['--model' => [BotNotice::class]])->assertSuccessful();

    expect(BotNotice::query()->pluck('id')->all())->toEqualCanonicalizing([$pending->id, $tombstone->id]);
});

it('gives up a redaction after 30 days with one counted log line and retries the others older than an hour', function (): void {
    Log::spy();
    $rows = [];
    foreach (['given_up' => 31 * 24 * 60, 'due' => 61, 'fresh' => 30] as $name => $minutes) {
        $rows[$name] = BotNotice::factory()->create([
            'status' => BotNotice::ERASING, 'chat_id' => 1, 'message_id' => 1, 'user_id' => null,
            'redaction_cause' => RedactionCause::Erased, 'redaction_started_at' => now()->subMinutes($minutes),
        ]);
    }

    $this->artisan('notices:sweep-erasing')->assertSuccessful();

    expect($rows['given_up']->fresh())->toBeNull()
        ->and(BotNotice::query()->count())->toBe(2)
        ->and(app(BotMetrics::class)->read('notice_redaction_gave_up_total'))->toBe(['_' => 1])
        ->and(Queue::pushed(EraseBotNotice::class)->map(fn (EraseBotNotice $job): array => [$job->noticeId, $job->userId])->all())
        ->toBe([[$rows['due']->id, 0]])
        ->and(SweepErasingNotices::GIVE_UP_DAYS)->toBe(30);
    Log::shouldHaveReceived('warning')->once()->with('bot.notice.redaction_gave_up', ['count' => 1]);
});

it('never turns an erasure into a retention redaction when both reach the same owner message', function (): void {
    FakeBotApi::install();
    $request = NoticeFixtures::request();
    NoticeFixtures::send($request->id, $request->owner_id);
    $redactor = app(OwnerNoticeRedactor::class);

    $redactor->forRequests([$request->id], RedactionCause::Erased);
    $started = BotNotice::query()->sole()->redaction_started_at;
    $this->travel(1)->minutes();
    $redactor->forRequests([$request->id], RedactionCause::Pruned);

    $notice = BotNotice::query()->sole();
    expect($notice->status)->toBe(BotNotice::ERASING)
        ->and($notice->redaction_cause)->toBe(RedactionCause::Erased)
        ->and($notice->redaction_started_at?->equalTo($started))->toBeTrue();
});

it('gives up an erasing row without a start time once it is 30 days old', function (): void {
    $old = BotNotice::factory()->create([
        'status' => BotNotice::ERASING, 'chat_id' => 1, 'message_id' => 1, 'user_id' => null,
        'redaction_cause' => RedactionCause::Erased, 'redaction_started_at' => null, 'updated_at' => now()->subDays(31),
    ]);
    $recent = BotNotice::factory()->create([
        'status' => BotNotice::ERASING, 'chat_id' => 2, 'message_id' => 2, 'user_id' => null,
        'redaction_cause' => RedactionCause::Erased, 'redaction_started_at' => null, 'updated_at' => now()->subDays(2),
    ]);

    $this->artisan('notices:sweep-erasing')->assertSuccessful();

    expect($old->fresh())->toBeNull()
        ->and($recent->fresh())->not->toBeNull();
});

it('writes a departed owner\'s redaction in the bot\'s default locale, not app.locale', function (): void {
    config(['app.locale' => 'en']);
    $bot = FakeBotApi::install();
    $notice = BotNotice::factory()->create([
        'status' => BotNotice::ERASING, 'chat_id' => 7001, 'message_id' => 11, 'user_id' => null,
        'redaction_cause' => RedactionCause::Erased, 'redaction_started_at' => now(),
    ]);

    runRedaction(new EraseBotNotice($notice->id, 0));

    expect(redactionEdit($bot, 0)['text'])->toBe(BotText::get('requests.owner.erased', [], BotLocale::fromLanguageCode(null)))
        ->and(BotLocale::fromLanguageCode(null))->not->toBe('en')
        ->and($notice->fresh())->toBeNull();
});

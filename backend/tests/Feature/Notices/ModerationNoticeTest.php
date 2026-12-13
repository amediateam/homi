<?php

use App\Enums\Identity\BotChatState;
use App\Enums\MediaVisibility;
use App\Enums\NoticeKind;
use App\Enums\OwnerHoldReason;
use App\Enums\RedactionCause;
use App\Events\Owner\OwnerHoldOverdue;
use App\Events\Owner\OwnerListingEdited;
use App\Events\Owner\OwnerListingPublished;
use App\Jobs\Notices\EraseBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Models\BotNotice;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\OwnerModeration;
use App\Services\Owner\OwnerRetention;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\ImageManager;
use Tests\Support\ErasureFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-13 09:15:00', 'UTC'));
    config(['telegram.metrics.driver' => 'array']);
});

function noticeModerator(): User
{
    return User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active]);
}

function sendModerationJob(SendBotNotice $job): SendBotNotice
{
    return NoticeFixtures::send($job->subject, $job->userId, $job->kind, $job->occasion);
}

function moderationCover(OwnerListing $listing): void
{
    Storage::fake(MediaVisibility::Private->disk());
    $cover = OwnerListingPhoto::factory()->for($listing, 'listing')->create();
    $image = (string) app(ImageManager::class)->createImage(1500, 900)->encode(new JpegEncoder);
    $exif = "Exif\0\0Synthetic GPS metadata";
    $image = substr($image, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($image, 2);
    Storage::disk(MediaVisibility::Private->disk())->put($cover->original_path, $image);
}

it('resolves reachable moderators once and logs just the missed count', function (): void {
    $first = noticeModerator();
    $second = noticeModerator();
    $closed = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Blocked]);
    config(['owner.moderator_ids' => [0, $first->telegram_user_id, $closed->telegram_user_id, $first->telegram_user_id, $second->telegram_user_id, 9123456789]]);
    Log::spy();
    $listing = OwnerListing::factory()->active()->create();

    OwnerListingPublished::dispatch($listing->id, $listing->number, 'first');

    expect(Queue::pushed(SendBotNotice::class)->pluck('userId')->all())->toBe([$first->id, $second->id]);
    Log::shouldHaveReceived('warning')->once()->with('notices.moderators_unreachable', ['count' => 2]);
});

it('neither dispatches nor warns for an empty moderator list', function (): void {
    config(['owner.moderator_ids' => []]);
    Log::spy();
    $listing = OwnerListing::factory()->active()->create();
    OwnerListingPublished::dispatch($listing->id, $listing->number, 'first');
    Queue::assertNotPushed(SendBotNotice::class);
    Log::shouldNotHaveReceived('warning');
});

it('drops a first publish overtaken by an automatic hold and sends a same-hour release with a live button', function (): void {
    $moderator = noticeModerator();
    config(['owner.moderator_ids' => [$moderator->telegram_user_id]]);
    $bot = FakeBotApi::install();
    $listing = OwnerListing::factory()->active()->create();
    OwnerListingPublished::dispatch($listing->id, $listing->number, 'first');
    app(OwnerModeration::class)->hold($listing, OwnerHoldReason::CheckAgent, 'system', ['legacy_numbers' => 3]);

    sendModerationJob(Queue::pushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::OwnerPublished)->sole());
    $bot->assertNothingSent();
    expect(BotNotice::query()->count())->toBe(0)
        ->and(app(BotMetrics::class)->read('bot_notice_total'))->toBe(['kind=owner_published,result=stale' => 1]);

    $this->artisan('owner:release', ['listing' => $listing->id, '--by' => 'op'])->assertSuccessful();
    sendModerationJob(Queue::pushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->occasion === 'r2026121314')->sole());
    $bot->assertSent('sendMessage', fn (array $params): bool => $params['reply_markup']['inline_keyboard'][1][0]['text'] === 'Снять');
});

it('folds photo and description edits into their own hours and announces only edited resumes', function (): void {
    $moderator = noticeModerator();
    config(['owner.moderator_ids' => [$moderator->telegram_user_id]]);
    $bot = FakeBotApi::install();
    $listing = OwnerListing::factory()->active()->create();
    OwnerListingPublished::dispatch($listing->id, $listing->number, 'resumed');
    OwnerListingEdited::dispatch($listing->id, ['price']);
    Queue::assertNotPushed(SendBotNotice::class);

    OwnerListingEdited::dispatch($listing->id, ['photos']);
    sendModerationJob(Queue::pushed(SendBotNotice::class)->sole());
    OwnerListingPublished::dispatch($listing->id, $listing->number, 'resumed', ['description']);
    OwnerListingEdited::dispatch($listing->id, ['photos']);
    $next = Queue::pushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->occasion === '2026121315');
    expect($next)->not->toBeEmpty()
        ->and($next->first()->delay->toIso8601String())->toBe('2026-12-13T15:00:00+05:00');

    $this->travel(45)->minutes();
    foreach ($next as $job) {
        sendModerationJob($job);
    }

    expect($bot->methods())->toBe(['sendMessage', 'sendMessage'])
        ->and($bot->calls()[0][1]['text'])->toContain('изменено: фото')
        ->and($bot->calls()[1][1]['text'])->toContain('изменено: фото / описание');
});

it('uploads a stripped private cover and only retries definite photo refusals as text', function (bool $refused): void {
    $moderator = noticeModerator();
    config(['owner.moderator_ids' => [$moderator->telegram_user_id]]);
    $listing = OwnerListing::factory()->active()->create();
    moderationCover($listing);
    $bot = FakeBotApi::install();
    if ($refused) {
        $bot->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: IMAGE_PROCESS_FAILED'));
    }
    OwnerListingPublished::dispatch($listing->id, $listing->number, 'first');
    $job = Queue::pushed(SendBotNotice::class)->sole();
    $attempt = sendModerationJob($job);
    $upload = Http::recorded()->first()[0]->body();
    $start = strpos($upload, "\xff\xd8");
    $end = strpos($upload, "\xff\xd9", (int) $start);
    expect($start)->not->toBeFalse()->and($end)->not->toBeFalse();
    $jpeg = substr($upload, $start, $end + 2 - $start);
    expect($jpeg)->not->toContain("Exif\0\0", 'Synthetic GPS metadata')
        ->and(getimagesizefromstring($jpeg)[0])->toBe(1280);

    if ($refused) {
        $attempt->assertReleased(1);
        expect(BotNotice::query()->sole())->status->toBe('claimed')->fail_reason->toBe('photo_refused');
        $this->travel(2)->seconds();
        sendModerationJob($job);
        sendModerationJob($job);
        expect($bot->methods())->toBe(['sendPhoto', 'sendMessage']);
    } else {
        expect($bot->methods())->toBe(['sendPhoto']);
    }
    expect(BotNotice::query()->sole())->status->toBe('sent')->fail_reason->toBeNull()->is_photo->toBe(! $refused);
})->with(['photo accepted' => false, 'photo refused' => true]);

it('renders held evidence and a reminder for the same hold without leaking the owner', function (): void {
    $moderator = noticeModerator();
    $owner = User::factory()->telegram()->create(['name' => 'Synthetic Owner Secret', 'telegram_user_id' => 9432105678]);
    config(['owner.moderator_ids' => [$moderator->telegram_user_id]]);
    $logs = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $entry) use (&$logs): void {
        $logs[] = [$entry->message, $entry->context];
    });
    $bot = FakeBotApi::install();
    $listing = OwnerListing::factory()->for($owner)->active()->withPhone('+998000000081')->create(['description' => 'Balcony. +998 00 000-00-81']);
    moderationCover($listing);

    OwnerListingPublished::dispatch($listing->id, $listing->number, 'first');
    sendModerationJob(Queue::pushed(SendBotNotice::class)->last());
    $this->travel(2)->seconds();
    OwnerListingEdited::dispatch($listing->id, ['description']);
    sendModerationJob(Queue::pushed(SendBotNotice::class)->last());
    $this->travel(2)->seconds();
    app(OwnerModeration::class)->hold($listing, OwnerHoldReason::VotesAgent, '9432105678', ['voters' => 3, 'weight' => 3.5, 'telegram_id' => 9432105678]);
    sendModerationJob(Queue::pushed(SendBotNotice::class)->last());
    $this->travel(25)->hours();
    $heldAt = $listing->refresh()->held_at;
    OwnerHoldOverdue::dispatch($listing->id, $listing->number, 'votes_agent', $heldAt->toIso8601String());
    $reminder = Queue::pushed(SendBotNotice::class)->last();
    expect($reminder->occasion)->toBe($heldAt->utc()->format('YmdHis'));
    sendModerationJob($reminder);
    sendModerationJob($reminder);

    expect($bot->methods())->toBe(['sendPhoto', 'sendPhoto', 'sendPhoto', 'sendMessage'])
        ->and($bot->calls()[2][1]['caption'])->toContain('3,5', 'owner:release')
        ->and($bot->calls()[3][1]['text'])->toContain('ждёт решения');
    $visible = json_encode([$bot->calls(), $logs]).serialize(Queue::pushed(SendBotNotice::class)->all());
    expect($visible)->not->toContain('000000081', '000-00-81', '9432105678', 'Synthetic Owner Secret', '41.28512', '69.20345');
    expect($logs)->toContain(['Owner moderation', ['listing' => $listing->id, 'action' => 'hold']]);
});

it('tombstones photo and text copies and replaces the photo during redaction', function (string $cause): void {
    $moderator = noticeModerator();
    config(['owner.moderator_ids' => [$moderator->telegram_user_id], 'erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    Storage::fake('erasure-ledger');
    Storage::fake('tmp');
    $bot = FakeBotApi::install();
    $listing = OwnerListing::factory()->active()->create();
    $make = fn (bool $photo): BotNotice => BotNotice::factory()->create([
        'kind' => $photo ? NoticeKind::OwnerPublished : NoticeKind::OwnerEdited,
        'subject' => $listing->id, 'user_id' => $moderator->id, 'status' => 'sent',
        'chat_id' => $moderator->telegram_user_id, 'message_id' => $photo ? 51 : 52, 'is_photo' => $photo,
    ]);
    $photo = $make(true);
    $text = $make(false);
    $unknown = BotNotice::factory()->create(['kind' => NoticeKind::OwnerHeld, 'subject' => $listing->id, 'user_id' => $moderator->id, 'status' => 'unknown']);

    match ($cause) {
        'withdrawn' => app(OwnerModeration::class)->withdraw($listing, 'test', 'op'),
        'purged' => app(OwnerRetention::class)->purge($listing->id, replay: true),
        'erased' => app(ErasureService::class)->erase($listing->user, 'bot'),
    };

    $expected = $cause === 'purged' ? RedactionCause::Pruned : RedactionCause::Erased;
    foreach ([$photo, $text, $unknown] as $notice) {
        expect($notice->refresh())->status->toBe(BotNotice::ERASING)->redaction_cause->toBe($expected);
    }
    foreach ([$photo, $text] as $notice) {
        $this->travel(2)->seconds();
        $job = (new EraseBotNotice($notice->id, $moderator->id))->withFakeQueueInteractions();
        $job->middleware()[1]->handle($job, static fn (EraseBotNotice $job) => $job->handle());
        expect($notice->fresh())->toBeNull();
    }
    $bot->assertSent('editMessageMedia', fn (array $params): bool => $params['media']['caption'] === 'Объявление удалено');
    $bot->assertSent('editMessageText', ['text' => 'Объявление удалено', 'reply_markup' => ['inline_keyboard' => []]]);
})->with(['withdrawn', 'purged', 'erased']);

it('marks a send that races with withdrawal for redaction', function (): void {
    $moderator = noticeModerator();
    config(['owner.moderator_ids' => [$moderator->telegram_user_id]]);
    $listing = OwnerListing::factory()->active()->create();
    FakeBotApi::install()->during('sendMessage', static fn () => app(OwnerModeration::class)->withdraw($listing, 'test', 'op'));
    OwnerListingPublished::dispatch($listing->id, $listing->number, 'first');

    sendModerationJob(Queue::pushed(SendBotNotice::class)->sole());

    expect(BotNotice::query()->sole())->status->toBe(BotNotice::ERASING)->redaction_cause->toBe(RedactionCause::Erased);
    Queue::assertPushed(EraseBotNotice::class);
});

it('tests configured positions without writing a ledger or printing Telegram ids', function (): void {
    $first = noticeModerator();
    $third = noticeModerator();
    config(['owner.moderator_ids' => [$first->telegram_user_id, 9123456789, $third->telegram_user_id]]);
    $bot = FakeBotApi::install()->answer('sendMessage', FakeBotApi::ok(['message_id' => 11]), FakeBotApi::blocked());

    $this->artisan('notices:test-moderators')
        ->expectsOutput('1. sent')
        ->expectsOutput('2. no HOMI user or chat closed: the operator must press Start')
        ->expectsOutput('3. refused')
        ->assertFailed();
    expect($bot->methods())->toBe(['sendMessage', 'sendMessage'])->and(BotNotice::query()->count())->toBe(0);
});

it('keeps an ambiguous photo send unknown without falling back or resending', function (): void {
    $moderator = noticeModerator();
    config(['owner.moderator_ids' => [$moderator->telegram_user_id]]);
    $listing = OwnerListing::factory()->active()->create();
    moderationCover($listing);
    $bot = FakeBotApi::install()->answer('sendPhoto', FakeBotApi::connectionFailure());
    OwnerListingPublished::dispatch($listing->id, $listing->number, 'first');
    $job = Queue::pushed(SendBotNotice::class)->sole();
    sendModerationJob($job);

    $this->travel(2)->seconds();
    sendModerationJob($job);

    expect(BotNotice::query()->sole())->status->toBe('unknown')->is_photo->toBeFalse();
    expect($bot->methods())->toBe(['sendPhoto']);
});

it('keeps the photo tombstone when Telegram only accepts the caption edit', function (): void {
    $moderator = noticeModerator();
    $listing = OwnerListing::factory()->active()->create();
    $notice = BotNotice::factory()->create([
        'kind' => NoticeKind::OwnerPublished, 'subject' => $listing->id,
        'user_id' => $moderator->id, 'status' => BotNotice::ERASING,
        'chat_id' => $moderator->telegram_user_id, 'message_id' => 51, 'is_photo' => true,
        'redaction_started_at' => now()->subHours(2),
    ]);
    $bot = FakeBotApi::install()->answer('editMessageMedia', FakeBotApi::error(400, 'Bad Request: wrong file identifier'));
    $job = (new EraseBotNotice($notice->id, $moderator->id))->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, static fn (EraseBotNotice $job) => $job->handle());

    expect($bot->methods())->toBe(['editMessageMedia', 'editMessageCaption'])
        ->and($notice->refresh()->status)->toBe(BotNotice::ERASING);
    $this->artisan('notices:sweep-erasing')->assertSuccessful();
    Queue::assertPushed(EraseBotNotice::class, fn (EraseBotNotice $edit) => $edit->noticeId === $notice->id);
});

it('retains old moderation rows while their listing is still retained', function (): void {
    $listing = OwnerListing::factory()->active()->create();
    $notice = BotNotice::factory()->create([
        'kind' => NoticeKind::OwnerPublished, 'subject' => $listing->id, 'created_at' => now()->subYears(2),
    ]);

    expect($notice->prunable()->whereKey($notice->id)->exists())->toBeFalse();
    $listing->forceFill(['purged_at' => now()])->save();
    expect($notice->prunable()->whereKey($notice->id)->exists())->toBeTrue();
});

it('returns success only when a nonempty list of moderators all receive the command test', function (bool $configured): void {
    $moderator = noticeModerator();
    config(['owner.moderator_ids' => $configured ? [$moderator->telegram_user_id] : []]);
    $bot = FakeBotApi::install();
    $command = $this->artisan('notices:test-moderators');

    if ($configured) {
        $command->expectsOutput('1. sent')->assertSuccessful()->run();
        $bot->assertSent('sendMessage');
    } else {
        $command->assertFailed()->run();
        $bot->assertNothingSent();
    }
})->with([true, false]);

it('drops an overdue reminder after its hold changed and ignores a manual hold event', function (): void {
    $moderator = noticeModerator();
    config(['owner.moderator_ids' => [$moderator->telegram_user_id]]);
    $bot = FakeBotApi::install();
    $listing = OwnerListing::factory()->active()->create(['held_at' => now(), 'hold_reason' => OwnerHoldReason::VotesFraud]);
    OwnerHoldOverdue::dispatch($listing->id, $listing->number, 'moderator', now()->toIso8601String());
    Queue::assertNotPushed(SendBotNotice::class);
    OwnerHoldOverdue::dispatch($listing->id, $listing->number, 'votes_fraud', now()->toIso8601String());
    $listing->forceFill(['held_at' => now()->addSecond()])->save();
    sendModerationJob(Queue::pushed(SendBotNotice::class)->sole());

    expect(BotNotice::query()->count())->toBe(0);
    $bot->assertNothingSent();
});

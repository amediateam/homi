<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Enums\Identity\BotChatState;
use App\Enums\RadarMode;
use App\Enums\RequestWho;
use App\Events\Listings\ListingWithdrawn;
use App\Exceptions\Sources\SourceNotFound;
use App\Jobs\Delivery\EditCardWithdrawn;
use App\Jobs\Delivery\EditDigestWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Models\BotDigestSnapshot;
use App\Models\BotListingMessage;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\OperatorAction;
use App\Models\OwnerListing;
use App\Models\Radar;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\CardEditor;
use App\Services\Delivery\DeliveryEligibility;
use App\Services\Listings\ListingPointer;
use App\Services\Listings\TakedownListingSource;
use App\Services\Personal\VoteDetectors;
use App\Services\Requests\ContactRequestService;
use App\Services\Requests\RequestForm;
use App\Telegram\Assets\PhotoRegistry;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\Exceptions\BadRequest;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Tests\Support\Bot\RadarSending;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-57, part B fix round (G1 … G12): every logged message of a listing is reached by a takedown, the edit falls back
 * when the placeholder is refused, the mark decides each edit, merged numbers are marked together, operators are
 * audited, digests forget withdrawn rows, and the remaining surfaces refuse a taken-down listing.
 */

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    $this->user = User::factory()->telegram()->create();
});

function takedownMark(int $number): void
{
    ListingMark::factory()->create(['listing_number' => $number, 'rented_at' => null, 'taken_down_at' => now()]);
}

function takedownCopy(User $user, array $attributes): BotListingMessage
{
    return BotListingMessage::factory()->for($user)->create(['listing_number' => 100001, 'chat_id' => $user->telegram_user_id, ...$attributes]);
}

it('edits the phone reply and every album photo on a takedown, and leaves them alone for a source withdrawal (G1)', function (): void {
    $card = takedownCopy($this->user, ['message_id' => 10, 'origin' => CardOrigin::Number, 'is_photo' => false]);
    $phone = takedownCopy($this->user, ['message_id' => 11, 'origin' => CardOrigin::Phone, 'is_photo' => false]);
    $albums = [takedownCopy($this->user, ['message_id' => 12, 'origin' => CardOrigin::Album]), takedownCopy($this->user, ['message_id' => 13, 'origin' => CardOrigin::Album])];

    Queue::fake([EditCardWithdrawn::class]);
    ListingWithdrawn::dispatch(100001, 'source');
    runPushedTakedownEdits();

    expect($this->api->methods())->toBe(['editMessageText'])
        ->and($this->api->calls()[0][1]['message_id'])->toBe(10)
        ->and($phone->refresh()->state)->toBe(CardMessageState::Sent)
        ->and($albums[0]->refresh()->state)->toBe(CardMessageState::Sent);

    takedownMark(100001);
    ListingWithdrawn::dispatch(100001, 'takedown');
    runPushedTakedownEdits();

    $calls = array_slice($this->api->calls(), 1);
    $byMessage = array_column(array_map(fn (array $call): array => [$call[1]['message_id'], $call], $calls), 1, 0);
    expect($byMessage[11][0])->toBe('editMessageText')
        ->and($byMessage[11][1]['text'])->toBe('🚫 Объявление снято')
        ->and($byMessage[12][0])->toBe('editMessageMedia')
        ->and($byMessage[12][1]['media'])->toBe(['type' => 'photo', 'media' => 'attach://placeholder'])
        ->and($byMessage[13][0])->toBe('editMessageMedia')
        ->and(array_keys($byMessage[13][1]['media']))->toBe(['type', 'media'])
        ->and($byMessage[10][1]['text'])->toBe('🚫 Объявление снято');

    foreach ([$card, $phone, ...$albums] as $row) {
        expect($row->refresh()->state)->toBe(CardMessageState::EditedTakedown);
    }
});

it('falls back from the cached placeholder to an upload, then to the caption, and fails the row (G2)', function (): void {
    Log::spy();
    $copy = takedownCopy($this->user, ['message_id' => 20, 'is_photo' => true]);
    takedownMark(100001);
    $registry = app(PhotoRegistry::class);
    $registry->remember('withdrawn', ['photo' => [['file_id' => 'cached-placeholder']]]);
    $this->api->answer('editMessageMedia', FakeBotApi::error(400, 'Bad Request: wrong remote file'), FakeBotApi::error(400, 'Bad Request: IMAGE_PROCESS_FAILED'));

    ListingWithdrawn::dispatch(100001, 'takedown');

    expect($this->api->methods())->toBe(['editMessageMedia', 'editMessageMedia', 'editMessageCaption'])
        ->and($this->api->calls()[0][1]['media']['media'])->toBe('cached-placeholder')
        ->and($this->api->calls()[1][1]['media']['media'])->toBe('attach://placeholder')
        ->and($this->api->calls()[2][1]['caption'])->toBe('🚫 Объявление снято')
        ->and($this->api->calls()[2][1]['reply_markup'])->toBe(['inline_keyboard' => []])
        ->and($registry->fileId('withdrawn'))->toBeNull()
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditFailed);
    Log::shouldHaveReceived('warning')->with('delivery.takedown_media_refused', ['exception_class' => BadRequest::class])->once();
});

it('keeps a fallback row edit_failed when the repeat finds the caption already set (G2, G4)', function (): void {
    $copy = takedownCopy($this->user, ['message_id' => 23, 'is_photo' => true, 'state' => CardMessageState::EditFailed]);
    takedownMark(100001);
    $this->api->answer('editMessageMedia', FakeBotApi::error(400, 'Bad Request: IMAGE_PROCESS_FAILED'))
        ->answer('editMessageCaption', FakeBotApi::notModified());

    runTakedownEdit(new EditCardWithdrawn($copy->id, $copy->user_id, 'takedown'));

    expect($this->api->methods())->toBe(['editMessageMedia', 'editMessageCaption'])
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditFailed);
});

it('does not fall back on a refusal of the message itself (G2)', function (): void {
    $copy = takedownCopy($this->user, ['message_id' => 21, 'is_photo' => true]);
    takedownMark(100001);
    app(PhotoRegistry::class)->remember('withdrawn', ['photo' => [['file_id' => 'cached-placeholder']]]);
    $this->api->answer('editMessageMedia', FakeBotApi::error(400, 'Bad Request: message to edit not found'));

    ListingWithdrawn::dispatch(100001, 'takedown');

    expect($this->api->methods())->toBe(['editMessageMedia'])
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditFailed);
});

it('ends a source edit refused for another reason as edit_failed with a warning carrying only the class (G3)', function (array $answer, bool $warned): void {
    Log::spy();
    $copy = takedownCopy($this->user, ['message_id' => 22, 'is_photo' => false]);
    $this->api->answer('editMessageText', $answer);

    ListingWithdrawn::dispatch(100001, 'source');

    expect($copy->refresh()->state)->toBe(CardMessageState::EditFailed);
    if ($warned) {
        Log::shouldHaveReceived('warning')->with('delivery.withdrawn_edit_refused', ['exception_class' => BadRequest::class])->once();
    } else {
        Log::shouldNotHaveReceived('warning');
    }
})->with([
    'another refusal' => [FakeBotApi::error(400, 'Bad Request: entities too long'), true],
    'too old' => [FakeBotApi::error(400, "Bad Request: message can't be edited"), false],
    'deleted' => [FakeBotApi::error(400, 'Bad Request: message to edit not found'), false],
]);

it('takes source-edited and failed cards to the placeholder and fans out again five minutes later (G4)', function (): void {
    Queue::fake([RepeatTakedownFanOut::class, EditCardWithdrawn::class]);
    $edited = takedownCopy($this->user, ['message_id' => 30, 'is_photo' => false, 'state' => CardMessageState::EditedWithdrawn]);
    $failed = takedownCopy($this->user, ['message_id' => 31, 'is_photo' => false, 'state' => CardMessageState::EditFailed]);

    $this->artisan('delivery:withdraw', ['number' => '100001', '--by' => 'ops', '--reason' => 'author request'])->assertSuccessful();
    runPushedTakedownEdits();

    expect($edited->refresh()->state)->toBe(CardMessageState::EditedTakedown)
        ->and($failed->refresh()->state)->toBe(CardMessageState::EditedTakedown);
    Queue::assertPushed(RepeatTakedownFanOut::class, fn (RepeatTakedownFanOut $job): bool => $job->number === 100001
        && abs($job->delay->getTimestamp() - now()->addMinutes(5)->getTimestamp()) <= 2);

    $late = takedownCopy($this->user, ['message_id' => 32, 'is_photo' => false]);
    $calls = count($this->api->calls());
    app()->call([Queue::pushed(RepeatTakedownFanOut::class)->sole(), 'handle']);
    runPushedTakedownEdits();

    expect($late->refresh()->state)->toBe(CardMessageState::EditedTakedown)
        ->and(array_slice($this->api->methods(), $calls))->toBe(['editMessageText']);
});

it('lets the mark, not the event, decide the edit (G4)', function (): void {
    $copy = takedownCopy($this->user, ['message_id' => 33, 'is_photo' => false]);

    runTakedownEdit(new EditCardWithdrawn($copy->id, $copy->user_id, 'takedown'));
    expect($copy->refresh()->state)->toBe(CardMessageState::Sent);
    $this->api->assertNothingSent();

    takedownMark(100001);
    runTakedownEdit(new EditCardWithdrawn($copy->id, $copy->user_id, 'source'));

    expect($copy->refresh()->state)->toBe(CardMessageState::EditedTakedown);
    $this->api->assertSent('editMessageText', fn (array $params): bool => $params['text'] === '🚫 Объявление снято');
});

it('never lets a source event touch a taken-down card (G4)', function (): void {
    $copy = takedownCopy($this->user, ['message_id' => 34, 'state' => CardMessageState::EditedTakedown]);

    ListingWithdrawn::dispatch(100001, 'source');

    $this->api->assertNothingSent();
    expect($copy->refresh()->state)->toBe(CardMessageState::EditedTakedown);
});

it('updates the row only under the state it read (G4)', function (): void {
    $copy = takedownCopy($this->user, ['message_id' => 35, 'is_photo' => false]);
    $this->api->during('editMessageText', function () use ($copy): void {
        BotListingMessage::query()->whereKey($copy->id)->update(['state' => CardMessageState::EditedTakedown->value]);
    });

    runTakedownEdit(new EditCardWithdrawn($copy->id, $copy->user_id, 'source'));

    expect($copy->refresh()->state)->toBe(CardMessageState::EditedTakedown);
});

it('marks a merged alias, its survivor and every other alias, and fans out for each (G5)', function (): void {
    Event::fake([ListingWithdrawn::class]);
    Queue::fake([RepeatTakedownFanOut::class]);
    ListingRef::factory()->create(['listing_number' => 100002, 'merged_into' => 100001]);
    ListingRef::factory()->create(['listing_number' => 100003, 'merged_into' => 100001]);

    $this->artisan('delivery:withdraw', ['number' => '100002', '--by' => 'ops', '--reason' => 'author request'])->assertSuccessful();

    expect(ListingMark::query()->whereNotNull('taken_down_at')->pluck('listing_number')->sort()->values()->all())->toBe([100001, 100002, 100003]);
    foreach ([100001, 100002, 100003] as $number) {
        Event::assertDispatched(ListingWithdrawn::class, fn (ListingWithdrawn $event): bool => $event->number === $number && $event->cause === 'takedown');
        Queue::assertPushed(RepeatTakedownFanOut::class, fn (RepeatTakedownFanOut $job): bool => $job->number === $number);
    }
    Event::assertDispatchedTimes(ListingWithdrawn::class, 3);

    $this->artisan('delivery:withdraw', ['number' => '100003', '--by' => 'ops', '--reason' => 'mistake', '--restore' => true])->assertSuccessful();

    expect(ListingMark::query()->whereNotNull('taken_down_at')->count())->toBe(0);
});

it('writes one audit row per takedown and restore (G6)', function (): void {
    Event::fake([ListingWithdrawn::class]);
    Queue::fake([RepeatTakedownFanOut::class]);

    $this->artisan('delivery:withdraw', ['number' => '100001', '--by' => ' ops ', '--reason' => 'author request'])->assertSuccessful();
    $this->artisan('delivery:withdraw', ['number' => '100001', '--by' => 'ops', '--reason' => 'mistake', '--restore' => true])->assertSuccessful();

    expect(OperatorAction::query()->orderBy('created_at')->orderBy('id')->get(['action', 'subject', 'operator', 'reason'])->toArray())->toBe([
        ['action' => 'delivery.withdraw', 'subject' => '100001', 'operator' => 'ops', 'reason' => 'author request'],
        ['action' => 'delivery.restore', 'subject' => '100001', 'operator' => 'ops', 'reason' => 'mistake'],
    ]);
});

it('requires --by and --reason and changes nothing without them (G6)', function (array $options): void {
    Event::fake([ListingWithdrawn::class]);

    $this->artisan('delivery:withdraw', ['number' => '100001', ...$options])->assertExitCode(2);

    expect(ListingMark::query()->count())->toBe(0)
        ->and(OperatorAction::query()->count())->toBe(0);
    Event::assertNotDispatched(ListingWithdrawn::class);
})->with([
    'no operator' => [['--reason' => 'author request']],
    'no reason' => [['--by' => 'ops']],
    'blank reason' => [['--by' => 'ops', '--reason' => '  ']],
    'operator too long' => [['--by' => str_repeat('o', 65), '--reason' => 'author request']],
    'control character' => [['--by' => "ops\n", '--reason' => "author\u{7}"]],
]);

it('fails a restore of a number that is not marked and writes no audit row (G6)', function (): void {
    ListingMark::factory()->create(['listing_number' => 100001]);

    $this->artisan('delivery:withdraw', ['number' => '100001', '--by' => 'ops', '--reason' => 'mistake', '--restore' => true])
        ->expectsOutputToContain('not marked')->assertFailed();

    expect(OperatorAction::query()->count())->toBe(0);
});

it('requires --by on every broadcast action that changes state and writes one audit row each (G6)', function (): void {
    Queue::fake();
    config(['access.max_seats' => 5]);
    $this->user->forceFill(['bot_chat_state' => BotChatState::Active])->save();
    UserSetting::factory()->for($this->user)->create(['service_news' => true]);
    $this->artisan('telegram:broadcast', ['action' => 'draft', '--audience' => 'service_news', '--ru' => 'Новости', '--uz' => 'Yangilik', '--en' => 'News'])
        ->expectsOutputToContain('--by')->assertFailed();
    expect(OperatorAction::query()->count())->toBe(0);

    $this->artisan('telegram:broadcast', ['action' => 'draft', '--audience' => 'service_news', '--by' => 'ops', '--ru' => 'Новости', '--uz' => 'Yangilik', '--en' => 'News'])->assertSuccessful();
    $id = OperatorAction::query()->sole()->subject;

    foreach (['dry-run', 'pause', 'resume', 'confirm'] as $action) {
        $this->artisan('telegram:broadcast', ['action' => $action, 'id' => $id, '--token' => 'x', '--i-understand' => true])->assertFailed();
    }
    expect(OperatorAction::query()->count())->toBe(1);

    Artisan::call('telegram:broadcast', ['action' => 'dry-run', 'id' => $id, '--by' => 'ops']);
    preg_match('/Confirmation token: ([a-f0-9]{64})/', Artisan::output(), $token);
    $this->artisan('telegram:broadcast', ['action' => 'confirm', 'id' => $id, '--by' => 'ops', '--token' => $token[1], '--i-understand' => true])->assertSuccessful();
    $this->artisan('telegram:broadcast', ['action' => 'pause', 'id' => $id, '--by' => 'ops'])->assertSuccessful();
    $this->artisan('telegram:broadcast', ['action' => 'resume', 'id' => $id, '--by' => 'ops'])->assertSuccessful();
    $this->artisan('telegram:broadcast', ['action' => 'status', 'id' => $id])->assertSuccessful();

    expect(OperatorAction::query()->orderBy('id')->pluck('action')->all())->toBe(['broadcast.draft', 'broadcast.dry_run', 'broadcast.confirm', 'broadcast.pause', 'broadcast.resume'])
        ->and(OperatorAction::query()->pluck('subject')->unique()->all())->toBe([$id])
        ->and(OperatorAction::query()->pluck('operator')->unique()->all())->toBe(['ops']);
});

it('refuses to update or delete an audit row (G6)', function (): void {
    $action = OperatorAction::factory()->create();

    expect(fn () => $action->update(['operator' => 'someone']))->toThrow(LogicException::class)
        ->and(fn () => $action->delete())->toThrow(LogicException::class);
});

it('shows an edit_failed row withdrawn, writes the new body back and finishes its pending row (G8)', function (): void {
    $chat = (int) $this->user->telegram_user_id;
    $button = fn (int $number): array => ['number' => $number, 'button' => ['text' => (string) $number, 'callback_data' => 'n'.$number]];
    $snapshot = BotDigestSnapshot::factory()->for($this->user)->create(['chat_id' => $chat, 'message_id' => 40, 'body' => [
        'header' => 'Digest',
        'rows' => [['number' => 100001, 'html' => 'Row A'], ['number' => 100002, 'html' => 'Row B'], ['number' => 100003, 'html' => 'Row C']],
        'headings' => [],
        'footer' => null,
        'keyboard' => [[$button(100001), $button(100002), $button(100003)]],
    ]]);
    $digest = ['message_id' => 40, 'origin' => CardOrigin::Digest, 'is_photo' => false];
    $failed = takedownCopy($this->user, [...$digest, 'listing_number' => 100001, 'state' => CardMessageState::EditFailed]);
    $pending = takedownCopy($this->user, [...$digest, 'listing_number' => 100002, 'state' => CardMessageState::WithdrawPending]);
    takedownCopy($this->user, [...$digest, 'listing_number' => 100003]);

    $job = (new EditDigestWithdrawn($chat, 40))->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, fn (EditDigestWithdrawn $job) => $job->handle());

    $params = $this->api->calls()[0][1];
    expect($params['text'])->toBe("Digest\n1. 🚫 снято\n2. 🚫 снято\nRow C")
        ->and($params['reply_markup'])->toBe(['inline_keyboard' => [[$button(100003)['button']]]])
        ->and($snapshot->refresh()->body['rows'])->toBe([['number' => 100001, 'html' => ''], ['number' => 100002, 'html' => ''], ['number' => 100003, 'html' => 'Row C']])
        ->and($snapshot->body['keyboard'])->toBe([[$button(100003)]])
        ->and($pending->refresh()->state)->toBe(CardMessageState::EditedWithdrawn)
        ->and($failed->refresh()->state)->toBe(CardMessageState::EditFailed);
});

it('finishes a pending digest row of a taken-down listing as edited_takedown (G4, G8)', function (): void {
    $chat = (int) $this->user->telegram_user_id;
    BotDigestSnapshot::factory()->for($this->user)->create(['chat_id' => $chat, 'message_id' => 41, 'body' => [
        'header' => 'Digest', 'rows' => [['number' => 100001, 'html' => 'Row A']], 'headings' => [], 'footer' => null, 'keyboard' => [],
    ]]);
    $pending = takedownCopy($this->user, ['message_id' => 41, 'origin' => CardOrigin::Digest, 'is_photo' => false, 'state' => CardMessageState::WithdrawPending]);
    takedownMark(100001);

    $job = (new EditDigestWithdrawn($chat, 41))->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, fn (EditDigestWithdrawn $job) => $job->handle());

    expect($pending->refresh()->state)->toBe(CardMessageState::EditedTakedown);
});

it('logs a failed snapshot step without the body and never edits that digest (G8)', function (): void {
    Log::spy();
    $this->travelTo(RadarSending::at('18:00:00'));
    $user = RadarSending::user();
    $radar = RadarSending::radar($user, RadarMode::Digest);
    RadarSending::settings($user, ['digest_hours' => [19]]);
    RadarSending::plan($radar, 100001);
    BotDigestSnapshot::creating(function (): never {
        throw new RuntimeException('the body would be here');
    });
    $this->travelTo(RadarSending::at('19:00:00'));
    $api = RadarSending::bot();

    RadarSending::deliver($user);

    expect(BotDigestSnapshot::query()->count())->toBe(0)
        ->and(BotListingMessage::query()->where('origin', CardOrigin::Digest)->count())->toBe(1);
    Log::shouldHaveReceived('warning')->with('delivery.digest_snapshot_failed', ['user_id' => $user->id, 'exception_class' => RuntimeException::class])->once();

    $copy = BotListingMessage::query()->sole();
    $before = count($api->calls());
    BotListingMessage::query()->whereKey($copy->id)->update(['state' => CardMessageState::WithdrawPending->value]);
    (new EditDigestWithdrawn((int) $copy->chat_id, (int) $copy->message_id))->handle();

    expect(count($api->calls()))->toBe($before)
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditFailed);
});

it('re-renders a digest left pending, even when a job that never ran still holds its unique lock (G7)', function (): void {
    $chat = (int) $this->user->telegram_user_id;
    BotDigestSnapshot::factory()->for($this->user)->create(['chat_id' => $chat, 'message_id' => 42, 'body' => [
        'header' => 'Digest', 'rows' => [['number' => 100001, 'html' => 'Row A']], 'headings' => [], 'footer' => null, 'keyboard' => [],
    ]]);
    $pending = takedownCopy($this->user, ['message_id' => 42, 'origin' => CardOrigin::Digest, 'is_photo' => false, 'state' => CardMessageState::WithdrawPending, 'edited_at' => now()->subMinutes(11)]);
    expect((new UniqueLock(app(Repository::class)))->acquire(new EditDigestWithdrawn($chat, 42)))->toBeTrue();

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    $this->api->assertSent('editMessageText', fn (array $params): bool => $params['message_id'] === 42 && $params['text'] === "Digest\n1. 🚫 снято");
    expect($pending->refresh()->state)->toBe(CardMessageState::EditedWithdrawn);
});

it('matches only card origins on a press of a dead copy (G9)', function (): void {
    $api = FakeBotApi::install();
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'language_code' => 'ru']);
    BotListingMessage::factory()->for($user)->create([
        'origin' => CardOrigin::Digest, 'is_photo' => false, 'state' => CardMessageState::EditedWithdrawn,
        'chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 300, 'listing_number' => 100001,
    ]);
    $factory = new UpdateFactory;

    $factory->post($factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'ct'), 300))->assertOk();

    $api->assertNotSent('editMessageReplyMarkup');
    expect(array_column(array_column($api->calls(), 1), 'text'))->not->toContain('Объявление снято — кнопки больше не работают');
    $api->assertSent('sendMessage');
});

it('refuses a taken-down listing as listing_taken_down, before the rented rule (G11)', function (): void {
    config(['radar.require_chat' => false]);
    Feature::globally()->activate(VoteDetectors::RENTED);
    $radar = Radar::factory()->for($this->user)->create();
    ListingMark::factory()->create(['listing_number' => 100001, 'rented_at' => now(), 'taken_down_at' => now()]);
    ListingMark::factory()->create(['listing_number' => 100002, 'rented_at' => now()]);
    $eligibility = app(DeliveryEligibility::class);
    $eligibility->prepare();

    expect($eligibility->check($this->user, $radar, new ListingPointer(100001, null, null)))->toBe('listing_taken_down')
        ->and($eligibility->check($this->user, $radar, new ListingPointer(100002, null, null)))->toBe('listing_rented')
        ->and($eligibility->check($this->user, $radar, new ListingPointer(100003, null, null)))->toBeNull();
});

it('answers not found for a contact request on a taken-down native listing (G12)', function (): void {
    $listing = OwnerListing::factory()->active()->create();
    takedownMark($listing->number);

    expect(fn () => app(ContactRequestService::class)->create($this->user, $listing->number, new RequestForm(RequestWho::One, 1, null, null), 'init-data'))
        ->toThrow(SourceNotFound::class);
});

it('queries no takedown mark while native stubs answer (G10)', function (): void {
    config(['sources.native_stubs' => true]);
    takedownMark(100001);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    expect(TakedownListingSource::isTakenDown(100001))->toBeFalse()
        ->and(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'listing_marks')))->toBe([]);
});

function runTakedownEdit(EditCardWithdrawn $job): void
{
    $job->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, fn (EditCardWithdrawn $job) => $job->handle(app(CardEditor::class)));
}

/** Runs every `EditCardWithdrawn` pushed since the last run, a second apart, as the per-chat pacing allows. */
function runPushedTakedownEdits(): void
{
    static $ran = [];

    foreach (Queue::pushed(EditCardWithdrawn::class) as $job) {
        if (in_array($job, $ran, true)) {
            continue;
        }

        $ran[] = $job;
        test()->travel(1)->seconds();
        runTakedownEdit($job);
    }
}

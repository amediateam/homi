<?php

use App\Enums\RadarMode;
use App\Enums\TelegramUpdateStatus;
use App\Features\LlmQueryParsing;
use App\Features\LlmVoiceQueries;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Privacy\PurgeLateActionRows;
use App\Jobs\Requests\FinalizeDecline;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\ActionLogEntry;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\OwnerVerification;
use App\Models\Radar;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Providers\TelegramServiceProvider;
use App\Services\Analytics\ServerEvents;
use App\Services\Parsing\LlmAgent;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TranscriptionUsage;
use Laravel\Ai\Responses\TranscriptionResponse;
use Laravel\Ai\Transcription;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\RadarSending;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    ActionLogTestDatabase::ignoreTestTransaction();
});

function botEventProps(string $name): array
{
    return ActionLogEntry::query()->where('channel', 'bot')->where('name', $name)->orderBy('id')->get()->pluck('props')->all();
}

it('buffers one insert after all replies and stores only the start kind and attribution flags', function (): void {
    Queue::fake([RefreshWelcomeCounters::class]);
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $batches = [];

    DB::listen(function ($query) use ($api, &$batches): void {
        if (str_starts_with($query->sql, 'insert into "user_action_log"')) {
            $batches[] = $api->methods();
        }
    });
    $api->during('sendMessage', fn () => expect(ActionLogEntry::query()->count())->toBe(0));

    $factory->post($factory->command('/start s_web_Insta--l100001--vabc123def4'))->assertOk();

    expect($batches)->toBe([$api->methods()])
        ->and(botEventProps('bot_command'))->toBe([['command' => 'start']])
        ->and(botEventProps('bot_started'))->toEqual([['source' => 'web', 'has_tag' => 'yes', 'has_visit' => 'yes', 'has_listing' => 'yes']])
        ->and(ActionLogEntry::query()->count())->toBe(2);
});

it('records unknown commands and only an allow-listed action on stale callbacks', function (): void {
    Log::spy();
    $chat = conversation()->known()->send('/foo');
    WizardHarness::skip($chat);

    foreach (['invalid payload', 'k1:zzz', 'k1:st:invalid'] as $data) {
        $chat->pressData($data);
        WizardHarness::skip($chat);
    }

    expect(botEventProps('bot_command'))->toBe([['command' => 'unknown']])
        ->and(botEventProps('bot_callback'))->toBe([['outcome' => 'stale'], ['outcome' => 'stale'], ['action' => 'st', 'outcome' => 'stale']]);

    $chat->api()->assertNoViolations();
});

it('records each wizard callback and only one creation on save', function (): void {
    WizardHarness::installReview();
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    config(['radar.starter_enabled' => false]);

    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', 'до $600', '✅ Все объявления', 'bot.wizard.tenant.family', '✅ Не важно');
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    $callbacks = botEventProps('bot_callback');

    expect($callbacks)->toHaveCount(count(array_keys($chat->api()->methods(), 'answerCallbackQuery', true)))
        ->and(array_unique(array_column($callbacks, 'outcome')))->toBe(['ok'])
        ->and(botEventProps('bot_radar_created'))->toEqual([['deal' => 'rent_long', 'mode' => 'instant', 'via' => 'wizard']]);
});

it('records query outcomes from the jobs without the query text or voice file id', function (): void {
    Log::spy();
    WizardHarness::installReview();
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    config([
        'ai.default' => 'openai',
        'ai.text_model' => 'model-a',
        'ai.default_for_transcription' => 'openai',
        'ai.transcription_model' => 'stt-a',
        'ai.providers.openai.key' => 'test-key-a',
    ]);
    Feature::globally()->activate(LlmQueryParsing::class);
    Feature::globally()->activate(LlmVoiceQueries::class);
    $phrases = json_decode(File::get(resource_path('fixtures/llm/phrases.json')), true, flags: JSON_THROW_ON_ERROR)['phrases'];
    LlmAgent::fake([collect($phrases)->firstWhere('id', 'ru-01')['model_output'], []]);
    Transcription::fake([static fn (TranscriptionPrompt $prompt): TranscriptionResponse => new TranscriptionResponse(
        'привет', collect(), new TranscriptionUsage(audioSeconds: null), new Meta($prompt->provider->name(), $prompt->model),
    )]);
    $text = 'двушка в Юнусабаде до 600$';
    $chat = conversation()->send($text);
    $chat->expectReaction('👌');
    WizardHarness::skip($chat);
    $chat->sendVoice();
    $fileId = (new UpdateFactory)->voice()['message']['voice']['file_id'];
    $chat->api()->assertSent('getFile', ['file_id' => $fileId]);

    expect($chat->api()->methods())->toContain('downloadFile')
        ->and(botEventProps('bot_text_parsed'))->toEqual([['understood' => 'yes', 'kind' => 'text'], ['understood' => 'no', 'kind' => 'voice']])
        ->and(ActionLogEntry::query()->count())->toBe(2)
        ->and(ActionLogEntry::query()->get()->toJson(JSON_UNESCAPED_UNICODE))->not->toContain($text)
        ->and(ActionLogEntry::query()->get()->toJson())->not->toContain($fileId);

    $chat->api()->assertNoViolations();
});

it('records a card open and a contact action alongside the original disclosure', function (): void {
    CardFixtures::media();
    config(['contacts.soft_limit' => null, 'contacts.hard_limit' => null]);
    $chat = conversation()->known();
    $card = CallbackCodec::toBase36(100001);
    $chat->pressData(CallbackCodec::encode('ln', $card, 'n'));
    WizardHarness::skip($chat);
    $chat->api()->during('sendMessage', fn () => expect(botEventProps('contact_disclosed'))->toBe([['listing_id' => 100001]])
        ->and(botEventProps('bot_card_action'))->toBe([]));
    $chat->pressData(CallbackCodec::encode('cd', $card, 'ct'));

    expect(botEventProps('bot_card_opened'))->toBe([['origin' => 'number']])
        ->and(botEventProps('bot_card_action'))->toBe([['op' => 'phone']])
        ->and(botEventProps('contact_disclosed'))->toBe([['listing_id' => 100001]]);
});

it('records the owner outcome without the phone or verification hash', function (): void {
    $chat = conversation()->send('/owner');
    WizardHarness::skip($chat);
    $chat->sendContact();

    expect(botEventProps('bot_owner_verified'))->toBe([['outcome' => 'verified']])
        ->and(ActionLogEntry::query()->get()->toJson())->not->toContain(OwnerVerification::query()->sole()->phone_hmac)
        ->and(ActionLogEntry::query()->get()->toJson())->not->toContain(UpdateFactory::PHONE);
});

it('records an applied owner request answer using the callback verb without the request id', function (string $verb, ?string $first): void {
    Queue::fake([SendBotNotice::class, EditBotNotice::class, FinalizeDecline::class]);
    $request = NoticeFixtures::request(UpdateFactory::FIRST_USER_ID);
    $chat = conversation()->known();
    if ($first !== null) {
        $chat->pressData(CallbackCodec::encode('rq', $request->id, $first));
        WizardHarness::skip($chat);
    }
    $chat->pressData(CallbackCodec::encode('rq', $request->id, $verb));

    expect(botEventProps('bot_request_answered'))->toBe($first === null ? [['answer' => $verb]] : [['answer' => $first], ['answer' => $verb]])
        ->and(ActionLogEntry::query()->get()->toJson())->not->toContain($request->id);
})->with([['gv', null], ['dc', null], ['rf', 'dc'], ['ra', null], ['ud', 'gv'], ['lt', 'gv']]);

it('keeps the bot catalogue server-only and drops unknown and invalid properties', function (): void {
    config([
        'analytics.posthog.host' => 'https://analytics.homi.test',
        'analytics.posthog.project_key' => 'synthetic-project-key',
        'analytics.forward_to_posthog' => true,
    ]);
    Queue::fake();
    $user = User::factory()->telegram()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $events = app(BotEvents::class);
    $events->scope($user, fn () => $events->add($user, 'bot_callback', ['action' => 'unexpected', 'outcome' => 'ok', 'text' => 'sensitive']));

    $this->postJson('/api/v1/events', ['name' => 'bot_callback', 'props' => ['action' => 'cd']])->assertNoContent();

    expect(botEventProps('bot_callback'))->toBe([['outcome' => 'ok']])
        ->and(ActionLogEntry::query()->count())->toBe(1)
        ->and(app(ServerEvents::class)->capture($user, 'bot_callback', ['action' => 'cd']))->toBeFalse();
    Queue::assertNothingPushed();
});

it('discards an update job that throws after buffering before the same worker handles another user', function (): void {
    Queue::fake([ProcessTelegramUpdateJob::class, RefreshWelcomeCounters::class]);
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $a = $factory->command('/start s_friend');
    $factory->post($a)->assertOk();
    $api->answer('sendMessage', FakeBotApi::serverError());

    expect(fn () => app()->call([new ProcessTelegramUpdateJob(123456789, $a['update_id']), 'handle']))->toThrow(Throwable::class);
    expect(ActionLogEntry::query()->count())->toBe(0);

    $b = $factory->fromUser(UpdateFactory::FIRST_USER_ID + 1)->command('/help');
    $factory->post($b)->assertOk();
    app()->call([new ProcessTelegramUpdateJob(123456789, $b['update_id']), 'handle']);

    $row = ActionLogEntry::query()->sole();
    expect($row->props)->toBe(['command' => 'help'])
        ->and($row->user_id)->toBe(User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID + 1)->sole()->id);
});

function failBotEventInsert(?Closure $before = null): void
{
    Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
        if ($entry->message === 'The action log refused a write.') {
            throw new RuntimeException('private exception text');
        }
    });
    DB::connection()->beforeExecuting(function (string $sql) use ($before): void {
        if (str_starts_with($sql, 'insert into "user_action_log"')) {
            $before?->__invoke();
            throw new RuntimeException('synthetic database refusal');
        }
    });
}

it('acknowledges and seals the update even when recordMany throws', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $warnings = [];
    $allLogs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$warnings, &$allLogs): void {
        $allLogs[] = [$entry->message, $entry->context];
        if ($entry->message === 'bot.events.write_failed') {
            $warnings[] = $entry->context['exception_class'] ?? null;
        }
    });
    failBotEventInsert();
    $update = $factory->command('/help');

    $factory->post($update)->assertOk();
    $factory->post($update)->assertOk()->assertJson(['duplicate' => true]);

    expect($api->methods())->toBe(['sendMessage'])
        ->and($warnings)->toBe([RuntimeException::class])
        ->and(TelegramUpdate::query()->where('update_id', $update['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(json_encode($allLogs, JSON_THROW_ON_ERROR))->not->toContain('private exception text')
        ->and(json_encode($allLogs, JSON_THROW_ON_ERROR))->not->toContain('synthetic database refusal')
        ->and(app(BotMetrics::class)->read('bot_events_write_failed_total'))->toBe(['_' => 1]);
});

it('flushes after the delivery is saved and never sends a second card on a log failure', function (): void {
    $this->travelTo(RadarSending::at('12:30:00'));
    $api = RadarSending::bot();
    $user = RadarSending::user();
    $item = RadarSending::plan(RadarSending::radar($user), 100001);
    $sentBeforeFlush = false;
    failBotEventInsert(function () use ($item, &$sentBeforeFlush): void {
        $sentBeforeFlush = $item->fresh()->sent_at !== null;
    });

    RadarSending::deliver($user);
    RadarSending::deliver($user);

    expect($api->methods())->toBe(['sendPhoto'])
        ->and($sentBeforeFlush)->toBeTrue()
        ->and($item->fresh()->sent_at)->not->toBeNull()
        ->and(app(BotMetrics::class)->read('bot_events_write_failed_total'))->toBe(['_' => 1]);
});

it('records successful and blocked radar sends from the delivery job', function (): void {
    $this->travelTo(RadarSending::at('12:30:00'));
    $api = RadarSending::bot();
    $user = RadarSending::user();
    RadarSending::plan(RadarSending::radar($user), 100001);
    RadarSending::deliver($user);
    $this->travel(10)->seconds();
    RadarSending::plan(RadarSending::radar($user), 100002);
    $api->answer('sendPhoto', FakeBotApi::blocked());
    RadarSending::deliver($user);

    expect($api->methods())->toBe(['sendPhoto', 'sendPhoto'])
        ->and(botEventProps('bot_alert_sent'))->toBe([['kind' => 'instant']])
        ->and(botEventProps('bot_alert_blocked'))->toBe([['kind' => 'instant']])
        ->and(botEventProps('bot_card_opened'))->toBe([['origin' => 'instant']]);
});

it('discards a batch when its user is gone before flush', function (): void {
    FakeBotApi::install();
    $user = User::factory()->telegram()->create();
    $events = app(BotEvents::class);
    $events->scope($user, function () use ($events, $user): void {
        $events->add($user, 'bot_command', ['command' => 'start']);
        $user->delete();
    });

    expect(ActionLogEntry::query()->count())->toBe(0);
});

it('leaves no bot events after dly, the erasure job and the late-write sweep', function (): void {
    $dir = sys_get_temp_dir().'/homi-erasure-'.bin2hex(random_bytes(8));
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    foreach (['erasure-ledger', 'tmp'] as $disk) {
        Storage::set($disk, Storage::build(['driver' => 'local', 'root' => $dir.'/'.$disk, 'throw' => true]));
    }
    Queue::fake([PurgeLateActionRows::class]);
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;

    try {
        $factory->post($factory->command('/privacy'))->assertOk();
        $user = User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID)->sole();
        $messageId = $api->result(array_key_last($api->calls()))['message_id'];
        $factory->post($factory->callback('k1:pv:dl', $messageId))->assertOk();
        expect(botEventProps('bot_callback'))->toEqual([['action' => 'pv', 'outcome' => 'ok']]);
        $factory->post($factory->callback('k1:pv:dly', $messageId))->assertOk();

        expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
            ->and(ActionLogEntry::query()->where('user_id', $user->id)->count())->toBe(0)
            ->and(app(BotMetrics::class)->read('bot_events_write_failed_total'))->toBe([]);

        ActionLogEntry::factory()->create(['user_id' => $user->id, 'channel' => 'bot', 'name' => 'bot_started']);
        app()->call([new PurgeLateActionRows($user->id), 'handle']);
        expect(ActionLogEntry::query()->where('user_id', $user->id)->count())->toBe(0);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('discards a batch inside a caller transaction without aborting the caller', function (): void {
    Log::spy();
    $user = User::factory()->telegram()->create();
    $events = app(BotEvents::class);

    DB::transaction(function () use ($user, $events): void {
        $events->scope($user, fn () => $events->add($user, 'bot_command', ['command' => 'help']));
        $user->update(['name' => 'Transaction still active']);
    });

    expect($user->refresh()->name)->toBe('Transaction still active')
        ->and(botEventProps('bot_command'))->toBe([])
        ->and(app(BotMetrics::class)->read('bot_events_write_failed_total'))->toBe(['_' => 1]);
    Log::shouldHaveReceived('log')->with('notice', 'bot.events.in_transaction', ['event_count' => 1])->once();
});

it('ignores adds without an open scope', function (): void {
    $user = User::factory()->telegram()->create();
    $events = app(BotEvents::class);
    $events->add($user, 'bot_command', ['command' => 'start']);
    $events->add(new User, 'bot_command', ['command' => 'start']);

    expect((new ReflectionProperty(BotEvents::class, 'events'))->getValue($events))->toBe([]);
    $events->scope($user, fn () => $events->add($user, 'bot_command', ['command' => 'help']));
    expect(botEventProps('bot_command'))->toBe([['command' => 'help']]);
});

it('uses exactly the callback actions registered by the Telegram service provider', function (): void {
    $registered = TelegramServiceProvider::handlers(new HandlerRegistry)->callbackActions();
    $catalogue = config('analytics.events.bot_callback.action.values');
    sort($registered);
    sort($catalogue);

    expect($catalogue)->toBe($registered);
});

it('counts a valid radar callback as accepted even while the switch answers soon', function (): void {
    config(['radar.creation_enabled' => false]);
    conversation()->known()->pressData('k1:nw')->expectSilent()->expectNew('bot.radar.soon');

    expect(botEventProps('bot_callback'))->toEqual([['action' => 'nw', 'outcome' => 'ok']])
        ->and(botEventProps('bot_radar_created'))->toBe([]);
});

it('records the exact source of each start payload', function (string $payload, string $source, string $hasListing = 'no'): void {
    Queue::fake([RefreshWelcomeCounters::class]);
    conversation()->send(trim('/start '.$payload));

    expect(botEventProps('bot_started'))->toEqual([[
        'source' => $source, 'has_tag' => 'no', 'has_visit' => 'no', 'has_listing' => $hasListing,
    ]]);
})->with([
    ['', 'none'], ['invalid.payload', 'unknown'], ['s_seo_uz', 'seo'], ['s_friend', 'friend'],
    ['s_partner', 'source'], ['l_100001', 'app_listing', 'yes'], ['owner_new', 'owner_new'], ['owner_phone', 'owner_phone'],
]);

it('records radar state changes once, including a mode change followed by a no-op', function (): void {
    RadarScreens::install();
    config(['radar.starter_enabled' => false]);
    $radar = RadarScreens::radar(RadarScreens::user());
    $chat = conversation()->known();

    foreach (['ps', 'ps', 'on', 'on', 'dg', 'dg', 'dl', 'dly'] as $op) {
        $chat->pressData(CallbackCodec::encode('sb', $radar->id, $op));
        WizardHarness::skip($chat);
    }

    $instant = ['deal' => 'rent_long', 'mode' => 'instant', 'via' => 'subs'];
    $digest = [...$instant, 'mode' => 'digest'];
    expect(botEventProps('bot_radar_paused'))->toEqual([$instant])
        ->and(botEventProps('bot_radar_resumed'))->toEqual([$instant])
        ->and(botEventProps('bot_radar_updated'))->toEqual([$digest])
        ->and(botEventProps('bot_radar_deleted'))->toEqual([$digest]);
});

it('records a wizard resume separately from creation when the saved filters match a paused twin', function (): void {
    WizardHarness::installReview();
    FakeListingSource::bind()->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    config(['radar.starter_enabled' => false]);
    $steps = ['bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', 'до $600', '✅ Все объявления', 'bot.wizard.tenant.family', '✅ Не важно'];
    $chat = WizardHarness::drive(conversation(), ...$steps);
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);
    Radar::query()->update(['active' => false, 'paused_at' => now()]);

    $chat->send('/new');
    WizardHarness::skip($chat);
    WizardHarness::then($chat, ...$steps);
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');

    $props = ['deal' => 'rent_long', 'mode' => 'instant', 'via' => 'wizard'];
    expect(botEventProps('bot_radar_created'))->toEqual([$props])
        ->and(botEventProps('bot_radar_resumed'))->toEqual([$props]);
});

it('records an edited radar through the radar screen', function (): void {
    RadarScreens::install();
    WizardHarness::installReview();
    config(['radar.starter_enabled' => false]);
    $radar = RadarScreens::radar(RadarScreens::user(), ['rooms_min' => 2, 'rooms_max' => 2]);
    $chat = conversation()->known()->pressData(CallbackCodec::encode('sb', $radar->id, 'ed'));
    WizardHarness::skip($chat);
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');
    $chat->press('bot.radar.edit_save');

    expect(botEventProps('bot_radar_updated'))->toEqual([['deal' => 'rent_long', 'mode' => 'instant', 'via' => 'subs']]);
});

it('records only a changed mode from the first-radar tip', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    $chat = conversation()->known();
    $chat->pressData(CallbackCodec::encode('tp', $radar->id, 'dg'));
    WizardHarness::skip($chat);
    $chat->pressData(CallbackCodec::encode('tp', $radar->id, 'dg'));

    expect(botEventProps('bot_radar_updated'))->toEqual([['deal' => 'rent_long', 'mode' => 'digest', 'via' => 'tip']]);
});

it('records the old and new languages on a language press', function (): void {
    conversation()->known()->pressData('k1:lg:uz');

    expect(botEventProps('bot_language_switched'))->toEqual([['from' => 'ru', 'to' => 'uz']]);
});

it('records the answer and its place as one event per poll press', function (): void {
    RadarScreens::install();
    $radar = RadarScreens::radar(RadarScreens::user());
    $chat = conversation()->known()->pressData(CallbackCodec::encode('sb', $radar->id, 'ps'));
    WizardHarness::skip($chat);
    $chat->press('bot.found.answers.elsewhere');
    WizardHarness::skip($chat);
    $chat->press('bot.found.where_options.olx');

    expect(botEventProps('bot_found_answered'))->toEqual([['answer' => 'elsewhere', 'trigger' => 'pause'], ['place' => 'olx']]);
});

it('records a verification removal only when a verification exists', function (): void {
    $chat = conversation()->send('/owner');
    WizardHarness::skip($chat);
    $chat->sendContact();
    WizardHarness::skip($chat);
    $chat->pressData('k1:ow:rm');
    WizardHarness::skip($chat);
    $chat->pressData('k1:ow:rm');

    expect(OwnerVerification::query()->count())->toBe(0)
        ->and(botEventProps('bot_owner_removed'))->toBe([[]]);
});

it('records a sent or blocked digest once', function (bool $blocked): void {
    $this->travelTo(RadarSending::at('18:00:00'));
    $api = RadarSending::bot();
    $user = RadarSending::user();
    RadarSending::settings($user, ['digest_hours' => [19]]);
    RadarSending::plan(RadarSending::radar($user, RadarMode::Digest), 100001);
    if ($blocked) {
        $api->answer('sendMessage', FakeBotApi::blocked());
    }

    $this->travelTo(RadarSending::at('19:00:00'));
    RadarSending::deliver($user);

    expect($api->methods())->toBe(['sendMessage'])
        ->and(botEventProps('bot_alert_sent'))->toBe($blocked ? [] : [['kind' => 'digest']])
        ->and(botEventProps('bot_alert_blocked'))->toBe($blocked ? [['kind' => 'digest']] : []);
})->with([false, true]);

it('records each card action only for a change or a delivered view', function (int $number, array $press, array $ops): void {
    CardFixtures::media();
    config(['bot.dev010' => true, 'radar.author_hide_rules' => true]);
    $chat = conversation()->known();
    RadarScreens::radar(User::query()->sole());
    ListingRef::factory()->create([
        'listing_number' => $number, 'source_channel' => 'stub_channel_a', 'district_code' => 'yunusobod',
        'author_key' => str_repeat('a', 64),
    ]);
    if ($press[0][0] === 'ha') {
        FakeListingSource::bind()->details = static fn (int $number): ListingDetails => ListingDetails::fromArray(
            ListingArrays::details(['number' => $number, 'author' => ['kind' => 'phone', 'label' => 'x', 'count' => 1]]),
        );
    }

    foreach ($press as $args) {
        $chat->pressData(CallbackCodec::encode('cd', CallbackCodec::toBase36($number), ...$args));
        WizardHarness::skip($chat);
    }

    expect(botEventProps('bot_card_action'))->toBe(array_map(static fn (string $op): array => ['op' => $op], $ops));
})->with([
    'favourite' => [100001, [['fv', '1'], ['fv', '1'], ['fv', '0'], ['fv', '0']], ['fav_on', 'fav_off']],
    'rented' => [100001, [['rt', '1'], ['rt', '1'], ['rt', '0'], ['rt', '0']], ['rented', 'rented_undo']],
    'realtor' => [100001, [['ag', '1'], ['ag', '1'], ['ag', '0'], ['ag', '0']], ['agent', 'agent_undo']],
    'channel' => [100001, [['hc'], ['hc']], ['hide_channel']],
    'district' => [100001, [['hd'], ['hd']], ['hide_district']],
    'author' => [100001, [['ha'], ['ha']], ['hide_author']],
    'map' => [100001, [['map']], ['map']],
    'photos' => [100001, [['ph']], ['photos']],
]);

it('records a realtor vote once when a second press reaches the vote again', function (): void {
    CardFixtures::media();
    config(['bot.dev010' => false]);
    $chat = conversation()->known();
    RadarScreens::radar(User::query()->sole());
    ListingRef::factory()->create([
        'listing_number' => 100001, 'source_channel' => 'stub_channel_a', 'district_code' => 'yunusobod',
        'author_key' => str_repeat('a', 64),
    ]);

    foreach ([1, 2] as $press) {
        $chat->pressData(CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'ag', '1'));
        WizardHarness::skip($chat);
    }

    expect(botEventProps('bot_card_action'))->toBe([['op' => 'agent']])
        ->and(ListingVote::query()->whereNull('withdrawn_at')->count())->toBe(1);
});

it('does not record a parse for a long voice or text refused by the daily limit', function (): void {
    config([
        'bot.limits.queries_per_day' => 1,
        'ai.default' => 'openai',
        'ai.text_model' => 'model-a',
        'ai.default_for_transcription' => 'openai',
        'ai.transcription_model' => 'stt-a',
        'ai.providers.openai.key' => 'test-key-a',
    ]);
    Feature::globally()->activate(LlmQueryParsing::class);
    Feature::globally()->activate(LlmVoiceQueries::class);
    LlmAgent::fake([[]]);
    $chat = conversation()->sendVoice(90);
    WizardHarness::skip($chat);
    $chat->send('двушка');
    WizardHarness::skip($chat);
    $chat->send('трёшка');
    WizardHarness::skip($chat);
    $chat->sendVoice();

    expect($chat->api()->methods())->not->toContain('getFile')
        ->and(botEventProps('bot_text_parsed'))->toEqual([['understood' => 'no', 'kind' => 'text']]);
    LlmAgent::assertPromptedTimes(1);
});

it('does not record a map view when Telegram refuses its venue', function (): void {
    $chat = conversation()->known();
    $chat->api()->answer('sendVenue', FakeBotApi::blocked());
    $chat->pressData(CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'map'))->expectSilent();

    expect($chat->api()->methods())->toBe(['answerCallbackQuery', 'sendVenue'])
        ->and(botEventProps('bot_card_action'))->toBe([]);
});

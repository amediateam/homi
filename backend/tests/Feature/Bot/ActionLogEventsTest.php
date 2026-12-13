<?php

use App\Features\LlmQueryParsing;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Privacy\EraseUserFromBot;
use App\Jobs\Privacy\PurgeLateActionRows;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\ActionLogEntry;
use App\Models\OwnerVerification;
use App\Models\User;
use App\Services\Analytics\ServerEvents;
use App\Services\Parsing\LlmAgent;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackCodec;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RadarSending;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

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
        ->and(botEventProps('bot_started'))->toBe([['source' => 'web', 'has_tag' => 'yes', 'has_visit' => 'yes', 'has_listing' => 'yes']])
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
        ->and(botEventProps('bot_radar_created'))->toBe([['deal' => 'rent_long', 'mode' => 'instant', 'via' => 'wizard']]);
});

it('records query outcomes from the jobs without the query text or voice file id', function (): void {
    Log::spy();
    WizardHarness::installReview();
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    config([
        'ai.default' => 'openai',
        'ai.text_model' => 'model-a',
        'ai.providers.openai.key' => 'test-key-a',
    ]);
    Feature::globally()->activate(LlmQueryParsing::class);
    $phrases = json_decode(File::get(resource_path('fixtures/llm/phrases.json')), true, flags: JSON_THROW_ON_ERROR)['phrases'];
    LlmAgent::fake([collect($phrases)->firstWhere('id', 'ru-01')['model_output']]);
    $text = 'двушка в Юнусабаде до 600$';
    $chat = conversation()->send($text);
    $chat->expectReaction('👌');
    WizardHarness::skip($chat);
    $chat->sendVoice();

    expect(botEventProps('bot_text_parsed'))->toBe([['understood' => 'yes', 'kind' => 'text'], ['understood' => 'no', 'kind' => 'voice']])
        ->and(ActionLogEntry::query()->count())->toBe(2)
        ->and(ActionLogEntry::query()->get()->toJson(JSON_UNESCAPED_UNICODE))->not->toContain($text);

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

    expect(botEventProps('bot_owner_verified'))->toBe([['outcome' => 'verified_no_listings']])
        ->and(ActionLogEntry::query()->get()->toJson())->not->toContain(OwnerVerification::query()->sole()->phone_hmac)
        ->and(ActionLogEntry::query()->get()->toJson())->not->toContain(UpdateFactory::PHONE);
});

it('records an applied owner request answer using the callback verb without the request id', function (): void {
    Queue::fake([SendBotNotice::class, EditBotNotice::class]);
    $request = NoticeFixtures::request(UpdateFactory::FIRST_USER_ID);
    conversation()->known()->pressData(CallbackCodec::encode('rq', $request->id, 'gv'));

    expect(botEventProps('bot_request_answered'))->toBe([['answer' => 'gv']])
        ->and(ActionLogEntry::query()->get()->toJson())->not->toContain($request->id);
});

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
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$warnings): void {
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
        ->and(botEventProps('bot_alert_blocked'))->toBe([['kind' => 'instant']]);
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
    Queue::fake([EraseUserFromBot::class, PurgeLateActionRows::class]);
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;

    try {
        $factory->post($factory->command('/privacy'))->assertOk();
        $user = User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID)->sole();
        $messageId = $api->result(array_key_last($api->calls()))['message_id'];
        $factory->post($factory->callback('k1:pv:dl', $messageId))->assertOk();
        $factory->post($factory->callback('k1:pv:dly', $messageId))->assertOk();
        expect(botEventProps('bot_callback'))->toHaveCount(2);

        Queue::assertPushed(EraseUserFromBot::class, 1);
        app()->call([Queue::pushed(EraseUserFromBot::class)->sole(), 'handle']);
        expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
            ->and(ActionLogEntry::query()->where('user_id', $user->id)->count())->toBe(0);

        ActionLogEntry::factory()->create(['user_id' => $user->id, 'channel' => 'bot', 'name' => 'bot_started']);
        app()->call([new PurgeLateActionRows($user->id), 'handle']);
        expect(ActionLogEntry::query()->where('user_id', $user->id)->count())->toBe(0);
    } finally {
        File::deleteDirectory($dir);
    }
});

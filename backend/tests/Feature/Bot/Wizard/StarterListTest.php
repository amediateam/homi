<?php

use App\Enums\Delivery\CardOrigin;
use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Identity\BotChatState;
use App\Enums\RadarMode;
use App\Jobs\Telegram\SendStarterList;
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Listings\ListingPointer;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarService;
use App\Services\Radar\RadarWriteLimit;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-54 step 14, feature test 10: the starter list (BOT-052, TXT-BOT-035, BTN-031) and the first-radar tip (BOT-053,
 * TXT-BOT-036 … TXT-BOT-038). One job sends the list, then the tip, so they never interleave; each listed number is
 * claimed in WP-46's ledger first (origin `starter`) and a refused claim leaves the number out; a send that fails for
 * good releases the claims; the tip goes once per user (`users.first_radar_tip_sent_at`). A radar written through the
 * API gets the list without the tip; a save in the bot is listed once. No Bot API call runs inside a transaction.
 */

beforeEach(function (): void {
    WizardHarness::installReview();
    CardFixtures::media();
    config(['radar.require_chat' => true, 'radar.starter_enabled' => true, 'brand.miniapp_url' => 'https://app.homi.test/']);
});

/** The listing source of a save: the flow and `$matches` starter candidates of the stub catalogue, newest first. */
function starterSource(int $matches): FakeListingSource
{
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    $source->withItems($matches === 0 ? [] : array_fill_keys(range(100001, 100000 + $matches), []));
    $source->previewsFromItems = true;

    return $source;
}

/** A saved radar of rent_long; the bot's calls of the save consumed. */
function starterSave(string $user = 'A'): Conversation
{
    $chat = WizardHarness::drive(conversation($user), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', 'до $600', '✅ Все объявления', '✅ Не важно', '✅ Не важно');
    $chat->press('bot.review.save');
    WizardHarness::skip($chat);

    return $chat;
}

/** @return list<array{0: string, 1: array<string, mixed>}> the `sendMessage` calls whose text contains `$needle` */
function starterSends(Conversation $chat, string $needle): array
{
    return array_values(array_filter($chat->api()->calls(), static fn (array $call): bool => $call[0] === 'sendMessage' && str_contains((string) ($call[1]['text'] ?? ''), $needle)));
}

/** @return list<list<string>> */
function starterGrid(array $call): array
{
    return array_map(static fn (array $row): array => array_column($row, 'text'), $call[1]['reply_markup']['inline_keyboard']);
}

it('sends the list of eleven with a 5/5/1 grid, then the tip of the first radar', function (): void {
    starterSource(11);
    $chat = starterSave();
    $radar = Radar::query()->sole();
    [$list] = starterSends($chat, '🗂');
    [$tip] = starterSends($chat, '💡');

    expect($list[1]['text'])->toStartWith('🗂 Уже есть за последние 3 дня: 11 — свежие сверху')
        ->toContain("\n\n1. 2-комн. квартира · Юнусабадский · $600 · @stub_channel_a · 13.11 13:10\n2. ")
        ->toEndWith("\n\nНажмите номер, чтобы открыть карточку.")
        ->and(starterGrid($list))->toBe([['1', '2', '3', '4', '5'], ['6', '7', '8', '9', '10'], ['11']])
        ->and($list[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe('k1:ln:'.CallbackCodec::toBase36(100001).':s:'.$radar->id)
        ->and($tip[1]['text'])->toContain('💡 Как пользоваться')->toContain('🔔 Как присылать новые объявления?')
        ->and(array_column($tip[1]['reply_markup']['inline_keyboard'][0], 'callback_data'))->toBe(["k1:tp:{$radar->id}:in", "k1:tp:{$radar->id}:dg"])
        ->and(array_search($list, $chat->api()->calls(), true))->toBeLessThan(array_search($tip, $chat->api()->calls(), true))
        ->and(User::query()->sole()->first_radar_tip_sent_at)->not->toBeNull();
});

it('records every listed listing as delivered by the starter, with the list\'s message', function (): void {
    starterSource(3);
    starterSave();
    $list = RadarDelivery::query()->orderBy('listing_number')->get();

    expect($list->pluck('listing_number')->all())->toBe([100001, 100002, 100003])
        ->and($list->pluck('origin')->unique()->all())->toBe([DeliveryOrigin::Starter])
        ->and($list->pluck('message_id')->filter()->count())->toBe(3)
        ->and(RadarOutboxItem::query()->count())->toBe(0);
});

it('fills four rows of five for twenty', function (): void {
    starterSource(20);
    $chat = starterSave();

    expect(starterGrid(starterSends($chat, '🗂')[0]))->toHaveCount(4)->each->toHaveCount(5);
});

it('leaves out a number another sender claimed meanwhile, and N follows', function (): void {
    starterSource(3);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    app(DeliveryLedger::class)->claim($user, new ListingPointer(100002, null, null), null, DeliveryOrigin::Instant);
    $api = FakeBotApi::install();

    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002, 100003], withTip: false));
    [$method, $params] = $api->calls()[0];

    expect($method)->toBe('sendMessage')
        ->and($params['text'])->toStartWith('🗂 Уже есть за последние 3 дня: 2 — свежие сверху')
        ->and(array_column($params['reply_markup']['inline_keyboard'][0], 'callback_data'))->toBe(['k1:ln:'.CallbackCodec::toBase36(100001).':s:'.$radar->id, 'k1:ln:'.CallbackCodec::toBase36(100003).':s:'.$radar->id]);
});

/** Runs the job as a worker would, its dependencies from the container. */
function starterRun(SendStarterList $job): void
{
    app()->call([$job, 'handle']);
}

it('opens a starter number as a card in a new message with the starter origin, the list unchanged, also after the radar is deleted', function (): void {
    starterSource(2);
    $chat = starterSave();
    $radar = Radar::query()->sole();
    app()->forgetInstance(StubListingSource::class);

    $chat->pressOn(1, '1');
    $calls = $chat->api()->calls();
    WizardHarness::skip($chat);

    expect(array_column(array_slice($calls, -2), 0))->toBe(['sendPhoto', 'answerCallbackQuery'])
        ->and(BotListingMessage::query()->sole()->only(['origin', 'radar_id', 'listing_number']))->toBe(['origin' => CardOrigin::Starter, 'radar_id' => $radar->id, 'listing_number' => 100001]);

    app(RadarService::class)->delete(User::query()->sole(), $radar);
    $chat->pressOn(1, '2');
    $after = $chat->api()->calls();
    WizardHarness::skip($chat);

    expect(array_column(array_slice($after, -2), 0))->toBe(['sendPhoto', 'answerCallbackQuery'])
        ->and(collect($after)->filter(fn (array $call): bool => in_array($call[0], ['editMessageText', 'editMessageReplyMarkup'], true) && str_contains(json_encode($call[1]) ?: '', '🗂'))->count())->toBe(0);
});

it('ends the tip with «Сразу»: the radar back in instant mode, the keyboard removed and the last paragraph replaced, silently', function (): void {
    starterSource(0);
    $chat = starterSave();
    $radar = Radar::query()->sole();
    $radar->forceFill(['mode' => RadarMode::Digest])->save();

    $chat->press('bot.tip.button_instant')->expectSilent()
        ->expectEdit(['parts' => ['bot.tip.body', 'bot.tip.instant']], []);

    expect($radar->refresh()->mode)->toBe(RadarMode::Instant);
});

it('ends the tip with «Подборкой»: the radar in digest mode and the user\'s hours in the text', function (): void {
    starterSource(0);
    $chat = conversation();
    $chat->send('/new');
    WizardHarness::skip($chat);
    User::query()->sole()->settings()->updateOrCreate([], ['digest_hours' => [9, 19]]);
    WizardHarness::then($chat, 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', 'до $600', '✅ Все объявления', '✅ Не важно', '✅ Не важно', 'bot.review.save');

    $chat->press('bot.tip.button_digest')->expectSilent()
        ->expectEdit(['parts' => ['bot.tip.body', ['bot.tip.digest_chosen', ['times' => '09:00, 19:00']]]], []);

    expect(Radar::query()->sole()->mode)->toBe(RadarMode::Digest);
});

it('refuses the tip\'s mode choice as the 31st radar write of a minute: the slow-down toast, the mode and the tip unchanged', function (): void {
    starterSource(0);
    $chat = starterSave();
    $radar = Radar::query()->sole();
    $key = RadarWriteLimit::key($radar->user_id);
    RateLimiter::clear($key);
    foreach (range(1, 30) as $ignored) {
        RateLimiter::hit($key, 60);
    }

    $chat->press('bot.tip.button_digest')->expectToast('bot.common.slow_down')->expectNothing();

    expect($radar->refresh()->mode)->toBe(RadarMode::Instant)
        ->and(RateLimiter::attempts($key))->toBe(30);

    RateLimiter::clear($key);
    $chat->press('bot.tip.button_digest')->expectSilent();
    expect($radar->refresh()->mode)->toBe(RadarMode::Digest);
});

it('answers a tip of a radar that is gone as outdated', function (): void {
    starterSource(0);
    $chat = starterSave();
    app(RadarService::class)->delete(User::query()->sole(), Radar::query()->sole());

    $chat->press('bot.tip.button_digest')->expectAlert('TXT-BOT-039');
    WizardHarness::skip($chat);
});

it('sends no tip for the second radar, nor after every radar was deleted', function (): void {
    starterSource(1);
    $chat = starterSave();
    expect(starterSends($chat, '💡'))->toHaveCount(1);

    app(RadarService::class)->delete(User::query()->sole(), Radar::query()->sole());
    $chat->send('/new');
    WizardHarness::skip($chat);
    WizardHarness::then($chat, 'bot.wizard.deal.sale', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', '✅ Не важно', '✅ Все объявления', 'bot.review.save');

    expect(Radar::query()->count())->toBe(1)
        ->and(starterSends($chat, '💡'))->toHaveCount(1);
});

it('sends the tip once when the job runs twice', function (): void {
    starterSource(0);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();

    starterRun(new SendStarterList($user->id, $radar->id, [], withTip: true));
    starterRun(new SendStarterList($user->id, $radar->id, [], withTip: true));

    expect($api->methods())->toBe(['sendMessage']);
});

it('lists a number once when the job runs twice', function (): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();

    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: false));
    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: false));

    expect($api->methods())->toBe(['sendMessage']);
});

it('lists the claims a dead run of the same radar left without a message, once they are older than the job\'s timeout', function (): void {
    starterSource(3);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $other = Radar::factory()->for($user)->create();
    $ledger = app(DeliveryLedger::class);
    $ledger->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Starter);
    $ledger->claim($user, new ListingPointer(100002, null, null), $radar, DeliveryOrigin::Starter);
    $ledger->claim($user, new ListingPointer(100003, null, null), $other, DeliveryOrigin::Starter);
    $api = FakeBotApi::install();
    $this->travel(61)->seconds();

    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002, 100003], withTip: false));

    expect($api->methods())->toBe(['sendMessage'])
        ->and($api->calls()[0][1]['text'])->toStartWith('🗂 Уже есть за последние 3 дня: 2 — свежие сверху')
        ->and(RadarDelivery::query()->whereNotNull('message_id')->orderBy('listing_number')->pluck('listing_number')->all())->toBe([100001, 100002])
        ->and(RadarDelivery::query()->where('listing_number', 100003)->value('message_id'))->toBeNull();
});

it('hands a stale claim of the radar to one run only, and renews its time', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $radar = Radar::factory()->for($user)->create();
    $ledger = app(DeliveryLedger::class);
    $ledger->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Starter);
    $this->travel(61)->seconds();

    expect($ledger->adoptStarter($user, 100001, $radar, 60))->toBeTrue()
        ->and($ledger->adoptStarter($user, 100001, $radar, 60))->toBeFalse()
        ->and(RadarDelivery::query()->sole()->delivered_at->getTimestamp())->toBe(now()->getTimestamp());
});

it('waits for a claim of the same radar younger than the job\'s timeout, claiming and sending nothing, then lists all in one message', function (): void {
    $this->freezeSecond();
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    app(DeliveryLedger::class)->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Starter);
    $api = FakeBotApi::install();
    $this->travel(59)->seconds();
    $job = (new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: true))->withFakeQueueInteractions();

    starterRun($job);

    $job->assertReleased(1);
    expect($api->calls())->toBe([])
        ->and(RadarDelivery::query()->pluck('listing_number')->all())->toBe([100001]);

    $this->travel(1)->seconds();
    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: false));

    expect($api->methods())->toBe(['sendMessage'])
        ->and($api->calls()[0][1]['text'])->toStartWith('🗂 Уже есть за последние 3 дня: 2 — свежие сверху')
        ->and(array_column($api->calls()[0][1]['reply_markup']['inline_keyboard'][0], 'callback_data'))->toBe(['k1:ln:'.CallbackCodec::toBase36(100001).':s:'.$radar->id, 'k1:ln:'.CallbackCodec::toBase36(100002).':s:'.$radar->id]);
});

it('waits for the youngest of the claims a dead run left', function (): void {
    $this->freezeSecond();
    starterSource(3);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();
    app(DeliveryLedger::class)->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Starter);
    $this->travel(30)->seconds();
    app(DeliveryLedger::class)->claim($user, new ListingPointer(100002, null, null), $radar, DeliveryOrigin::Starter);
    $this->travel(10)->seconds();
    $job = (new SendStarterList($user->id, $radar->id, [100001, 100002, 100003], withTip: false))->withFakeQueueInteractions();

    starterRun($job);

    $job->assertReleased(50);
    expect($api->calls())->toBe([]);
});

it('does not wait on its last try: it lists the other numbers and goes on to the tip', function (): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    app(DeliveryLedger::class)->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Starter);
    $api = FakeBotApi::install();
    $job = (new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: true))->withFakeQueueInteractions();
    $job->job->attempts = 3;

    starterRun($job);

    $job->assertNotReleased();
    expect($api->methods())->toBe(['sendMessage', 'sendMessage'])
        ->and($api->calls()[0][1]['text'])->toStartWith('🗂 Уже есть за последние 3 дня: 1 — свежие сверху')
        ->and($api->calls()[1][1]['text'])->toContain('💡')
        ->and(RadarDelivery::query()->whereNotNull('message_id')->pluck('listing_number')->all())->toBe([100002]);
});

it('never lists again a number whose send had begun when its run died, and does not wait for it', function (int $age): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    app(DeliveryLedger::class)->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Starter);
    app(DeliveryLedger::class)->startStarter($user, [100001], UpdateFactory::FIRST_USER_ID);
    $api = FakeBotApi::install();
    $this->travel($age)->seconds();
    $job = (new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: false))->withFakeQueueInteractions();

    starterRun($job);

    $job->assertNotReleased();
    expect($api->methods())->toBe(['sendMessage'])
        ->and(array_column($api->calls()[0][1]['reply_markup']['inline_keyboard'][0], 'callback_data'))->toBe(['k1:ln:'.CallbackCodec::toBase36(100002).':s:'.$radar->id])
        ->and(RadarDelivery::query()->where('listing_number', 100001)->sole()->message_id)->toBeNull();
})->with(['younger than the job\'s timeout' => [5], 'older than it' => [61]]);

it('marks the claims as handed to the sender before the send, so a run killed during it leaves them marked', function (): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $during = null;
    FakeBotApi::install()->during('sendMessage', static function () use (&$during): void {
        $during = RadarDelivery::query()->orderBy('listing_number')->get()->map(static fn (RadarDelivery $claim): array => [$claim->listing_number, $claim->chat_id, $claim->message_id])->all();
    });

    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: false));

    expect($during)->toBe([[100001, UpdateFactory::FIRST_USER_ID, null], [100002, UpdateFactory::FIRST_USER_ID, null]]);
});

it('waits for no claim that is not an unsent one of its own radar\'s list', function (Closure $claim, int $listed): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $claim(app(DeliveryLedger::class), $user, $radar);
    $api = FakeBotApi::install();
    $job = (new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: false))->withFakeQueueInteractions();

    starterRun($job);

    $job->assertNotReleased();
    expect($api->calls()[0][1]['text'])->toStartWith("🗂 Уже есть за последние 3 дня: {$listed} — свежие сверху");
})->with([
    'another radar of the user' => [fn (DeliveryLedger $ledger, User $user, Radar $radar) => $ledger->claim($user, new ListingPointer(100001, null, null), Radar::factory()->for($user)->create(), DeliveryOrigin::Starter), 1],
    'an instant delivery of the radar' => [fn (DeliveryLedger $ledger, User $user, Radar $radar) => $ledger->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Instant), 1],
    'a listing already in the chat' => [function (DeliveryLedger $ledger, User $user, Radar $radar): void {
        $ledger->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Starter);
        $ledger->attachMessage($user, 100001, UpdateFactory::FIRST_USER_ID, 501);
    }, 1],
    'another user\'s claim' => [fn (DeliveryLedger $ledger, User $user, Radar $radar) => $ledger->claim(User::factory()->create(), new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Starter), 2],
]);

it('claims only the numbers whose rows fit into one message: N, the grid and the claims are the rows shown', function (): void {
    starterSource(0)->withItems(array_fill_keys(range(100001, 100040), [
        'title' => str_repeat('Очень длинный заголовок ', 20),
        'district' => ['code' => 'yunusobod', 'name' => str_repeat('Юнусабад ', 20)],
        'source_ref' => ['channel' => str_repeat('c', 32), 'post_id' => 4812],
    ]));
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();

    starterRun(new SendStarterList($user->id, $radar->id, range(100001, 100040), withTip: false));

    $api->assertNoViolations();
    $list = $api->calls()[0];
    $shown = preg_match_all('/^\d+\. /mu', $list[1]['text']);
    expect($shown)->toBeGreaterThanOrEqual(20)->toBeLessThan(40)
        ->and($list[1]['text'])->toStartWith("🗂 Уже есть за последние 3 дня: {$shown} — свежие сверху")
        ->toEndWith('Нажмите номер, чтобы открыть карточку.')
        ->and(array_merge(...starterGrid($list)))->toBe(array_map(strval(...), range(1, $shown)))
        ->and(RadarDelivery::query()->orderBy('listing_number')->pluck('listing_number')->all())->toBe(range(100001, 100000 + $shown));
});

it('holds the tip while a run is sending it, and sends it once that run is past the job\'s timeout', function (): void {
    starterSource(0);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();
    Cache::add('bot:wz:tip:'.$user->id, 1, 60);

    starterRun(new SendStarterList($user->id, $radar->id, [], withTip: true));

    expect($api->calls())->toBe([])
        ->and($user->refresh()->first_radar_tip_sent_at)->toBeNull();

    $this->travel(61)->seconds();
    starterRun(new SendStarterList($user->id, $radar->id, [], withTip: true));
    starterRun(new SendStarterList($user->id, $radar->id, [], withTip: true));

    expect($api->methods())->toBe(['sendMessage'])
        ->and($user->refresh()->first_radar_tip_sent_at)->not->toBeNull();
});

it('sends the tip once when a second run starts while the first is sending it', function (): void {
    starterSource(0);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();
    $nested = false;
    $api->during('sendMessage', static function () use (&$nested, $user, $radar): void {
        if (! $nested) {
            $nested = true;
            starterRun(new SendStarterList($user->id, $radar->id, [], withTip: true));
        }
    });

    starterRun(new SendStarterList($user->id, $radar->id, [], withTip: true));

    expect($api->methods())->toBe(['sendMessage'])
        ->and($user->refresh()->first_radar_tip_sent_at)->not->toBeNull();
});

it('sends no tip to a user with another radar, whatever the job says', function (): void {
    starterSource(0);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    Radar::factory()->for($user)->create();
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();

    starterRun(new SendStarterList($user->id, $radar->id, [], withTip: true));

    expect($api->calls())->toBe([])
        ->and($user->refresh()->first_radar_tip_sent_at)->toBeNull();
});

it('sends no tip after a bot save when the user\'s first radar came through the API or from legacy', function (string $entry): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    Radar::factory()->for($user)->filters(['deal' => 'sale'])->create(['entry' => $entry]);
    Queue::fake([SendStarterList::class]);

    starterSave();

    expect(Radar::query()->count())->toBe(2);
    Queue::assertPushed(SendStarterList::class, 1);
    Queue::assertPushed(SendStarterList::class, static fn (SendStarterList $job): bool => ! $job->withTip && $job->numbers === [100001, 100002]);
})->with(['filters', 'legacy']);

it('releases the claims when the chat refuses the list, and marks the chat blocked', function (): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    FakeBotApi::install()->answer('sendMessage', FakeBotApi::blocked());

    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: true));

    expect(RadarDelivery::query()->count())->toBe(0)
        ->and($user->refresh()->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and($user->first_radar_tip_sent_at)->toBeNull();
});

it('releases the claims and throws when the list fails otherwise, so a retry sends it', function (): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install()->answer('sendMessage', FakeBotApi::serverError());

    expect(fn () => starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: false)))->toThrow(TelegramException::class)
        ->and(RadarDelivery::query()->count())->toBe(0);

    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: false));

    expect(RadarDelivery::query()->whereNotNull('message_id')->count())->toBe(2)
        ->and(count(array_filter($api->methods(), static fn (string $method): bool => $method === 'sendMessage')))->toBe(2);
});

it('keeps the list sent when the tip fails, and a retry sends the tip only', function (): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install()->answer('sendMessage', FakeBotApi::ok(['message_id' => 501]), FakeBotApi::serverError());

    expect(fn () => starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: true)))->toThrow(TelegramException::class)
        ->and($user->refresh()->first_radar_tip_sent_at)->toBeNull();

    starterRun(new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: true));
    $texts = array_map(static fn (array $call): string => (string) $call[1]['text'], $api->calls());

    expect(count(array_filter($texts, static fn (string $text): bool => str_contains($text, '🗂'))))->toBe(1)
        ->and(count(array_filter($texts, static fn (string $text): bool => str_contains($text, '💡'))))->toBe(2)
        ->and($user->refresh()->first_radar_tip_sent_at)->not->toBeNull()
        ->and(RadarDelivery::query()->pluck('message_id')->unique()->all())->toBe([501]);
});

it('sends the list of a radar written through the API, once and without the tip', function (): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $api = FakeBotApi::install();

    $mutation = app(RadarService::class)->create($user, app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => 'rent_long'], forRadar: true), new RadarCreateContext('filters'));

    expect($mutation->starter->numbers)->toBe([100001, 100002])
        ->and($api->methods())->toBe(['sendMessage'])
        ->and($api->calls()[0][1]['text'])->toStartWith('🗂 Уже есть за последние 3 дня: 2')
        ->and($user->refresh()->first_radar_tip_sent_at)->toBeNull();
});

it('lists a save in the bot once, after the sticker, not by the listener too', function (): void {
    starterSource(2);
    $chat = starterSave();
    $methods = array_column($chat->api()->calls(), 0);
    [$list] = starterSends($chat, '🗂');

    expect(starterSends($chat, '🗂'))->toHaveCount(1)
        ->and(array_search($list, $chat->api()->calls(), true))->toBeGreaterThan(array_search('sendSticker', $methods, true));
});

it('dispatches one starter job for a save in the bot, the one with the tip', function (): void {
    starterSource(2);
    Queue::fake([SendStarterList::class]);
    starterSave();

    Queue::assertPushed(SendStarterList::class, 1);
    Queue::assertPushed(SendStarterList::class, static fn (SendStarterList $job): bool => $job->withTip && $job->numbers === [100001, 100002]);
});

it('sends nothing to a chat that blocked the bot', function (): void {
    starterSource(2);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Blocked]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();

    starterRun(new SendStarterList($user->id, $radar->id, [100001], withTip: true));

    expect($api->calls())->toBe([])
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('makes no Bot API call inside a database transaction', function (): void {
    starterSource(3);
    $levels = [];
    $baseline = DB::transactionLevel();
    $chat = conversation();
    foreach (['sendMessage', 'editMessageText', 'sendSticker', 'answerCallbackQuery'] as $method) {
        $chat->api()->during($method, static function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });
    }
    WizardHarness::drive($chat, 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', 'до $600', '✅ Все объявления', '✅ Не важно', '✅ Не важно');
    $chat->press('bot.review.save');
    WizardHarness::skip($chat);

    expect(starterSends($chat, '🗂'))->toHaveCount(1)
        ->and(array_unique($levels))->toBe([$baseline]);
});

it('sends the tip and its answer in the user\'s language', function (string $locale): void {
    $chat = conversation('A', $locale);
    $chat->send('/new');
    WizardHarness::skip($chat);
    $radar = Radar::factory()->for(User::query()->sole())->create();

    starterRun(new SendStarterList($radar->user_id, $radar->id, [], withTip: true));
    $tip = $chat->api()->calls()[WizardHarness::skip($chat) - 1];

    expect($tip[1]['text'])->toBe(BotText::get('tip.body', [], $locale)."\n\n".BotText::get('tip.delivery', ['times' => '09:00'], $locale))
        ->and(array_column($tip[1]['reply_markup']['inline_keyboard'][0], 'text'))->toBe([BotText::plain('tip.button_instant', [], $locale), BotText::plain('tip.button_digest', [], $locale)]);

    $chat->pressData(CallbackCodec::encode('tp', $radar->id, 'dg'))->expectSilent()
        ->expectEdit(['parts' => ['bot.tip.body', ['bot.tip.digest_chosen', ['times' => '09:00']]]], []);
})->with(['uz', 'en']);

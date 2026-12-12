<?php

use App\Enums\Identity\BotChatState;
use App\Exceptions\Radar\RadarsDisabled;
use App\Jobs\Telegram\SendStarterList;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\User;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarService;
use App\Services\Search\SearchFiltersNormaliser;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\HandlerRegistry;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-54 step 15, feature test 11: the radar switch of DEC-51 over the application's own registrations (WP-51's
 * `radar` mark). With `radar.creation_enabled` off, `/new`, `k1:nw` (the welcome button, `➕ Новый радар`), a `wz`
 * press of a wizard opened before, a `tp` press and a number typed while an amount is awaited each get
 * `bot.radar.soon` (a callback silently answered first), the pressed message is not touched, no conversation is
 * opened and no radar written; `RadarService::create` itself refuses, and a starter job queued (or retried) before
 * the switch went off sends neither the list nor the tip. With the switch on, `/new` opens step 1.
 */

const SWITCH_RADAR = '01JD8Y7Q3M2N4P5R6S7T8V9W0X';

beforeEach(function (): void {
    WizardHarness::installReview();
    app()->forgetInstance(HandlerRegistry::class);
});

it('answers /new with «скоро» while radars are off, in each language, and opens nothing', function (string $locale): void {
    config(['radar.creation_enabled' => false]);
    $chat = conversation('A', $locale);

    $chat->send('/new')->expectNew('bot.radar.soon')->expectNothing();

    expect(WizardHarness::store()->current())->toBeNull()
        ->and(Radar::query()->count())->toBe(0);
})->with(['ru', 'uz', 'en']);

it('answers the radar buttons k1:nw with «скоро» and leaves the pressed message alone', function (string $locale): void {
    config(['radar.creation_enabled' => false]);
    $chat = conversation('A', $locale)->known();

    $chat->pressData(CallbackCodec::encode('nw'))->expectSilent()->expectNew('bot.radar.soon')->expectNothing();

    expect(array_column($chat->api()->calls(), 0))->not->toContain('editMessageText')->not->toContain('editMessageReplyMarkup')
        ->and(WizardHarness::store()->current())->toBeNull();
})->with(['ru', 'uz', 'en']);

it('answers a press on a wizard opened before the switch went off with «скоро» and keeps its state', function (string $locale): void {
    $chat = conversation('A', $locale);
    $chat->send('/new');
    WizardHarness::skip($chat);
    $before = WizardHarness::store()->current();
    config(['radar.creation_enabled' => false]);

    $chat->press('bot.wizard.deal.rent_long')->expectSilent()->expectNew('bot.radar.soon')->expectNothing();

    expect(WizardHarness::store()->current()?->data)->toBe($before?->data)
        ->and(Radar::query()->count())->toBe(0);
})->with(['ru', 'uz', 'en']);

it('answers a press on the first-radar tip with «скоро» and changes no mode', function (string $locale): void {
    config(['radar.creation_enabled' => false]);
    $chat = conversation('A', $locale)->known();

    $chat->pressData(CallbackCodec::encode('tp', SWITCH_RADAR, 'dg'))->expectSilent()->expectNew('bot.radar.soon')->expectNothing();
})->with(['ru', 'uz', 'en']);

it('answers a number typed while an amount is awaited with «скоро» and keeps waiting', function (string $locale): void {
    $chat = WizardHarness::drive(conversation('A', $locale), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ '.BotText::plain('wizard.rooms.any', [], $locale), ['bot.wizard.area.done', ['n' => '0']], 'bot.wizard.budget.own_amount');
    expect(WizardHarness::store()->current()?->awaiting)->toBe('amount');
    config(['radar.creation_enabled' => false]);

    $chat->send('650')->expectNew('bot.radar.soon')->expectNothing();

    expect(WizardHarness::store()->current()?->awaiting)->toBe('amount')
        ->and(WizardHarness::state()?->filters()->toArray())->not->toHaveKey('price_max', 650);
})->with(['ru', 'uz', 'en']);

it('refuses a radar written directly while the switch is off', function (): void {
    config(['radar.creation_enabled' => false]);
    $filters = app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => 'rent_long'], forRadar: true);

    expect(fn () => app(RadarService::class)->create(User::factory()->create(), $filters, new RadarCreateContext('bot_wizard', null, 'ru', 'USD')))
        ->toThrow(RadarsDisabled::class)
        ->and(Radar::query()->count())->toBe(0);
});

it('sends neither the list nor the tip from a starter job queued before the switch went off', function (): void {
    $source = FakeListingSource::bind();
    $source->withItems([100001 => [], 100002 => []]);
    $source->previewsFromItems = true;
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $radar = Radar::factory()->for($user)->create();
    $api = FakeBotApi::install();
    config(['radar.creation_enabled' => false]);

    app()->call([new SendStarterList($user->id, $radar->id, [100001, 100002], withTip: true), 'handle']);

    expect($api->calls())->toBe([])
        ->and(RadarDelivery::query()->count())->toBe(0)
        ->and($user->refresh()->first_radar_tip_sent_at)->toBeNull();
});

it('opens step 1 of the wizard from /new and from k1:nw once the switch is on', function (): void {
    $chat = conversation();

    $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']], [['bot.wizard.deal.rent_long'], ['bot.wizard.deal.rent_daily'], ['bot.wizard.deal.sale'], ['bot.wizard.cancel']]);
    $chat->pressData(CallbackCodec::encode('nw'))->expectSilent()->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']], [['bot.wizard.deal.rent_long'], ['bot.wizard.deal.rent_daily'], ['bot.wizard.deal.sale'], ['bot.wizard.cancel']]);

    expect(WizardHarness::store()->current())->not->toBeNull();
});

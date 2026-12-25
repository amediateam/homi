<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Telegram\ConversationKind;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\TelegramUpdate;
use App\Services\Radar\RadarWriteLimit;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Bot\WizardReferenceFixture;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-55 step 8, feature test 4: the edit of a saved radar (BOT-066, BOT-067, BTN-055, BTN-056, TXT-BOT-011,
 * TXT-BOT-033, BR-BOT-069). `✏️ Изменить` seeds the wizard of WP-54 in `edit_radar` mode; the card becomes the edit
 * screen; a step opened from it returns to it; `✅ Сохранить` replaces the radar's filters through `RadarService::update()`
 * (keeping `active`) and sends only the listings not sent before; keys the wizard has no step for are kept.
 */

beforeEach(function (): void {
    RadarScreens::install();
});

/** The `✏️` rows of a long rent of a flat, then save · cancel. */
const EDIT_KEYBOARD = [
    ['bot.review.edit.deal', 'bot.review.edit.object'],
    ['bot.review.edit.rooms', 'bot.review.edit.area'],
    ['bot.review.edit.budget', 'bot.review.edit.owner'],
    ['bot.review.edit.tenant', 'bot.review.edit.pets'],
    ['bot.radar.edit_save', 'bot.wizard.cancel'],
];

/**
 * The conversation with the edit screen of the user's radar open.
 *
 * @param  array<string, mixed>  $filters
 * @param  array<string, mixed>  $attributes
 */
function editScreen(array $filters = [], array $attributes = [], ?string $title = null): Conversation
{
    $radar = RadarScreens::radar(RadarScreens::user(), $filters, $attributes);
    $chat = conversation();
    $chat->send('/subs');
    WizardHarness::skip($chat);
    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'op'));
    WizardHarness::skip($chat);
    $chat->press('bot.subs.buttons.edit');
    WizardHarness::skip($chat);

    return $chat;
}

/** Presses the first preset amount of the budget step on screen. */
function pressFirstPreset(Conversation $chat): void
{
    $edit = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'editMessageText');
    $data = collect($edit[1]['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')
        ->first(fn (string $data): bool => preg_match('/:s5:[0-9a-z]+$/', $data) === 1 && ! str_ends_with($data, ':any'));
    $chat->pressData((string) $data);
}

it('turns the card into the edit screen: the title, the summary and the ✏️ buttons of the branch', function (): void {
    RadarScreens::radar(RadarScreens::user());
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));
    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()->expectEdit(RadarScreens::card());

    $chat->press('bot.subs.buttons.edit')->expectSilent()->expectEdit(['parts' => ['TXT-BOT-033', ...RadarScreens::ROWS]], EDIT_KEYBOARD)->expectNothing();

    $conversation = WizardHarness::store()->current();
    $markup = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'editMessageText')[1]['reply_markup']['inline_keyboard'];
    expect($conversation?->kind)->toBe(ConversationKind::WizardEdit)
        ->and($conversation?->editRadar)->toBe(Radar::query()->sole()->id)
        ->and(WizardHarness::state()?->mode)->toBe('edit_radar')
        ->and(WizardHarness::filters())->toBe(Radar::query()->sole()->searchFilters()->toArray())
        ->and($markup[4][0]['style'] ?? null)->toBe('primary');
});

it('opens a step with the edit header and the current value ticked, and returns to the edit screen on a choice', function (): void {
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2]);

    $chat->press('bot.review.edit.rooms')->expectSilent();
    $text = WizardHarness::lastText($chat);
    $keyboard = WizardHarness::lastKeyboard($chat);
    WizardHarness::skip($chat);

    expect($text)->toContain('Изменение радара · шаг 3 из 8')
        ->and($keyboard[0])->toBe(['1', '✅ 2', '3', '4+'])
        ->and($keyboard[array_key_last($keyboard)])->toBe(['◀️ Назад', '✖️ Отмена']);

    $chat->press('2–3')->expectSilent()->expectEdit(['parts' => ['TXT-BOT-033', '🏠 Аренда · квартира · 2–3 комн.', ...array_slice(RadarScreens::ROWS, 1)]], EDIT_KEYBOARD);

    expect(Radar::query()->sole()->filters['rooms_max'])->toBe(2);
});

it('returns to the edit screen on Back without the step\'s change', function (): void {
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2]);
    WizardHarness::then($chat, 'bot.review.edit.area', 'Юнусабад');
    expect(WizardHarness::filters()['districts'])->toBe(['yunusobod']);

    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(['parts' => ['TXT-BOT-033', '🏠 Аренда · квартира · 2 комн.', ...array_slice(RadarScreens::ROWS, 1)]], EDIT_KEYBOARD);

    expect(WizardHarness::filters()['districts'])->toBe([])
        ->and(WizardHarness::state()?->step)->toBe('edit_screen');
});

it('saves 2–3 rooms: the toast, «Радар включён», and a starter list of the listings not sent before only', function (): void {
    config(['radar.starter_enabled' => true]);
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    $source->withItems(array_fill_keys([100001, 100002, 100003], []));
    $source->previewsFromItems = true;
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2]);
    foreach ([100001, 100002] as $number) {
        RadarDelivery::factory()->create(['user_id' => RadarScreens::user()->id, 'listing_number' => $number, 'first_radar_id' => Radar::query()->sole()->id]);
    }
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');

    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075')
        ->expectEdit(['parts' => ['bot.radar.saved', '🏠 Аренда · квартира · 2–3 комн.', ...array_slice(RadarScreens::ROWS, 1), ['bot.radar.saved_matches', ['n' => '1']]]], [['bot.radar.open_list', 'bot.buttons.new_radar']]);
    $list = $chat->api()->calls()[count($chat->api()->calls()) - 1];
    WizardHarness::skip($chat);

    $radar = Radar::query()->sole();
    expect($list[0])->toBe('sendMessage')
        ->and($list[1]['text'])->toContain('🗂')
        ->and(collect($chat->api()->calls())->pluck(0)->all())->not->toContain('sendSticker')
        ->and($radar->filters['rooms_min'])->toBe(2)->and($radar->filters['rooms_max'])->toBe(3)
        ->and($radar->active)->toBeTrue()
        ->and(RadarDelivery::query()->where('origin', DeliveryOrigin::Starter)->pluck('listing_number')->all())->toBe([100003])
        ->and(WizardHarness::store()->current())->toBeNull();
});

it('keeps a paused radar paused and says so after the save', function (): void {
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2], ['active' => false, 'paused_at' => now()]);
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');

    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075')
        ->expectEdit(['parts' => ['bot.radar.updated_paused', 'bot.subs.card.status_paused', '🏠 Аренда · квартира · 2–3 комн.', ...array_slice(RadarScreens::ROWS, 1)]])
        ->expectNothing();

    expect(Radar::query()->sole())->active->toBeFalse()->and(Radar::query()->sole()->filters['rooms_max'])->toBe(3);
});

it('cancels as legacy: the new-radar text, the keyboard removed, the radar unchanged', function (): void {
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2]);
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');
    $before = Radar::query()->sole()->filters;

    $chat->press('bot.wizard.cancel')->expectSilent()->expectEdit('TXT-BOT-026', [])->expectNothing();

    expect(Radar::query()->sole()->filters)->toBe($before)
        ->and(WizardHarness::store()->current())->toBeNull();
});

it('keeps the keys the wizard cannot show after a budget edit (a Mini App radar)', function (): void {
    $polygon = [[41.30, 69.20], [41.35, 69.25], [41.32, 69.31]];
    $chat = editScreen(['price_min' => 300, 'renovation' => ['euro'], 'polygon' => $polygon, 'posted_days' => 7, 'furnished' => true, 'area_min' => 40, 'floor_not_first' => true]);
    $before = Radar::query()->sole()->filters;
    $chat->press('bot.review.edit.budget');
    WizardHarness::skip($chat);
    pressFirstPreset($chat);
    WizardHarness::skip($chat);

    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075');
    WizardHarness::skip($chat);

    $after = Radar::query()->sole()->filters;
    expect($after['price_max'])->not->toBe($before['price_max'])
        ->and(array_diff_key($after, ['price_max' => true]))->toBe(array_diff_key($before, ['price_max' => true]))
        ->and(json_encode($after['polygon']))->toBe(json_encode($before['polygon']));
});

it('drops a hidden price_min above the new maximum: the pick wins, no swap, and the message shows what is stored (D2)', function (): void {
    $chat = editScreen(['price_min' => 700, 'price_max' => 800]);
    WizardHarness::then($chat, 'bot.review.edit.budget', 'bot.wizard.budget.own_amount');
    $chat->send('300');
    WizardHarness::skip($chat);

    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075')
        ->expectEdit(['parts' => ['bot.radar.saved', '🏠 Аренда · квартира', '📍 Ташкент целиком', '💰 до $300/мес', '👤 все объявления']], [['bot.radar.open_list', 'bot.buttons.new_radar']]);

    $filters = Radar::query()->sole()->filters;
    expect($filters['price_max'])->toBe(300)
        ->and($filters['price_min'] ?? null)->toBeNull();
});

it('keeps every other hidden key byte-equal when the new maximum drops the price_min (D2)', function (): void {
    $polygon = [[41.30, 69.20], [41.35, 69.25], [41.32, 69.31]];
    $chat = editScreen(['price_min' => 700, 'renovation' => ['euro'], 'polygon' => $polygon, 'posted_days' => 7, 'furnished' => true, 'area_min' => 40, 'floor_not_first' => true]);
    $before = Radar::query()->sole()->filters;
    WizardHarness::then($chat, 'bot.review.edit.budget', 'bot.wizard.budget.own_amount');
    $chat->send('300');
    WizardHarness::skip($chat);

    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075');
    WizardHarness::skip($chat);

    $after = Radar::query()->sole()->filters;
    $other = ['price_min' => true, 'price_max' => true];
    expect($after['price_max'])->toBe(300)
        ->and($after['price_min'] ?? null)->toBeNull()
        ->and(json_encode(array_diff_key($after, $other)))->toBe(json_encode(array_diff_key($before, $other)));
});

it('keeps the tenant in the saved message and the stored filters of an edit that does not touch it', function (): void {
    $chat = editScreen(['tenant' => 'family', 'rooms_min' => 2, 'rooms_max' => 2]);
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');

    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075');
    $text = WizardHarness::lastText($chat);

    expect($text)->toContain('👥 для семьи')
        ->and(Radar::query()->sole()->filters)->toMatchArray(['tenant' => 'family', 'rooms_max' => 3]);
});

it('clears the hidden price_min with the budget when the deal changes (rent → sale)', function (): void {
    $chat = editScreen(['price_min' => 700]);
    WizardHarness::then($chat, 'bot.review.edit.deal', 'bot.wizard.deal.sale');

    expect(WizardHarness::filters())->toMatchArray(['deal' => 'sale', 'price_min' => null, 'price_max' => null]);
});

it('refuses an edit save over the radar-write limit with the slow-down toast, keeps the screen and writes nothing', function (): void {
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2]);
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');
    $key = RadarWriteLimit::key(RadarScreens::user()->id);
    foreach (range(1, 30) as $ignored) {
        RateLimiter::hit($key, 60);
    }

    $chat->press('bot.radar.edit_save')->expectToast('bot.common.slow_down')->expectNothing();

    expect(Radar::query()->sole()->filters['rooms_max'])->toBe(2)
        ->and(WizardHarness::store()->current())->not->toBeNull();

    RateLimiter::clear($key);
    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075');
    expect(Radar::query()->sole()->filters['rooms_max'])->toBe(3);
});

it('drops a stored district the reference data no longer has when the edit opens, so a press works and the save stores it dropped', function (): void {
    WizardReferenceFixture::bind()->drop = ['mirobod'];
    $chat = editScreen(['districts' => ['chilonzor', 'mirobod'], 'rooms_min' => 2, 'rooms_max' => 2]);

    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');
    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075');

    expect(Radar::query()->sole()->filters)->toMatchArray(['districts' => ['chilonzor'], 'rooms_max' => 3]);
});

it('refuses to save a radar whose sole district or zone left the reference until the area is chosen again (M1)', function (array $filters, string $code): void {
    WizardReferenceFixture::bind()->drop = [$code];
    $chat = editScreen($filters);
    $before = Radar::query()->sole()->filters;
    $notice = BotText::plain('radar.retired.area', [], 'ru');
    expect(WizardHarness::lastText($chat))->toContain($notice);

    $chat->press('bot.radar.edit_save')->expectAlert('bot.radar.retired.area')->expectNothing();
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');
    $chat->press('bot.radar.edit_save')->expectAlert('bot.radar.retired.area')->expectNothing();

    expect(Radar::query()->sole()->filters)->toBe($before)
        ->and(WizardHarness::store()->current())->not->toBeNull()
        ->and(WizardHarness::lastText($chat))->toContain($notice);

    WizardHarness::then($chat, 'bot.review.edit.area', 'Готово (0)');
    expect(WizardHarness::lastText($chat))->not->toContain($notice);
    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075');

    expect(Radar::query()->sole()->filters)->toMatchArray(['districts' => [], 'zones' => [], 'rooms_max' => 3]);
})->with([
    'district' => [['districts' => ['mirobod']], 'mirobod'],
    'zone' => [['zones' => ['center']], 'center'],
]);

it('refuses to save while a dropped area is only backed out of with Back (M1)', function (): void {
    WizardReferenceFixture::bind()->drop = ['mirobod'];
    $chat = editScreen(['districts' => ['mirobod']]);
    WizardHarness::then($chat, 'bot.review.edit.area', 'bot.buttons.back');

    $chat->press('bot.radar.edit_save')->expectAlert('bot.radar.retired.area')->expectNothing();
});

it('refuses to save a radar whose sole renovation or appliance left the reference: the bot has no step for it (M1)', function (string $key, string $code): void {
    WizardReferenceFixture::bind()->drop = [$code];
    $chat = editScreen([$key => [$code]]);
    $before = Radar::query()->sole()->filters;
    expect(WizardHarness::lastText($chat))->toContain(BotText::plain('radar.retired.'.$key, [], 'ru'));

    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');
    $chat->press('bot.radar.edit_save')->expectAlert('bot.radar.retired.'.$key)->expectNothing();

    expect(Radar::query()->sole()->filters)->toBe($before);
})->with(['renovation' => ['renovation', 'euro'], 'appliance' => ['appliances', 'washer']]);

it('refuses to save when the source returns the city without districts, until the area is answered again (M1)', function (): void {
    WizardReferenceFixture::bind()->drop = array_column(collect(json_decode((string) file_get_contents(resource_path('fixtures/v1/reference/default.ru.json')), true)['cities'])->firstWhere('code', 'tashkent')['districts'], 'code');
    $chat = editScreen(['districts' => ['chilonzor', 'mirobod']]);
    expect(WizardHarness::lastText($chat))->toContain(BotText::plain('radar.retired.area', [], 'ru'));

    $chat->press('bot.radar.edit_save')->expectAlert('bot.radar.retired.area')->expectNothing();
    expect(Radar::query()->sole()->filters['districts'])->toBe(['chilonzor', 'mirobod']);

    WizardHarness::then($chat, 'bot.review.edit.area', 'Готово (0)');
    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075');
    expect(Radar::query()->sole()->filters['districts'])->toBe([]);
});

/**
 * The conversation with the card open of the user's radar in a city the reference data does not have, its area drawn in
 * that city; `$chosen` is the city of the user's settings.
 */
function goneCityCard(?string $chosen = null, string $locale = 'ru'): Conversation
{
    $user = RadarScreens::user(locale: $locale);
    $user->settings()->update(['city' => $chosen]);
    $radar = RadarScreens::radar($user, [
        'city' => 'samarkand', 'districts' => ['samarkand_01'], 'zones' => ['samarkand_center'], 'polygon' => [[39.64, 66.94], [39.68, 66.99], [39.65, 67.02]],
        'near_metro' => true, 'below_median' => true, 'rooms_min' => 2, 'rooms_max' => 2,
    ]);
    $chat = conversation(locale: $locale);
    $chat->send('/subs');
    WizardHarness::skip($chat);
    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'op'));
    WizardHarness::skip($chat);

    return $chat;
}

/** The sentence that says why the city of the edited radar changed. */
function goneCityNotice(): string
{
    return BotText::plain('radar.retired.city', [], 'ru');
}

it('opens a radar whose city left the reference in the default city, without the old city\'s area, and stores nothing', function (?string $chosen, string $city, bool $marketAndMetro): void {
    $chat = goneCityCard($chosen);
    $before = Radar::query()->sole()->filters;

    WizardHarness::then($chat, 'bot.subs.buttons.edit');

    expect(WizardHarness::filters())->toMatchArray([
        'city' => $city, 'districts' => [], 'zones' => [], 'polygon' => null, 'near_metro' => $marketAndMetro, 'below_median' => $marketAndMetro,
        'rooms_min' => 2, 'rooms_max' => 2, 'price_max' => 800,
    ])
        ->and(WizardHarness::lastText($chat))->toContain(goneCityNotice())
        ->not->toContain(BotText::plain('radar.retired.area', [], 'ru'))
        ->and(Radar::query()->sole()->filters)->toBe($before);
})->with([
    'the city of the settings, without a metro and a market median' => ['andijan', 'andijan', false],
    'the first city when the settings name none' => [null, 'tashkent', true],
    'the first city when the settings name a city that is gone too' => ['samarkand', 'tashkent', true],
]);

it('says why the city changed in the user\'s language', function (string $locale, string $sentence): void {
    $chat = goneCityCard(locale: $locale);

    WizardHarness::then($chat, 'bot.subs.buttons.edit');

    expect(WizardHarness::lastText($chat))->toContain($sentence);
})->with([
    'ru' => ['ru', 'Город этого радара больше не поддерживается'],
    'uz' => ['uz', 'Bu radardagi shahar endi qoʻllab-quvvatlanmaydi'],
    'en' => ['en', 'This radar’s city is no longer supported'],
]);

it('stores the default city of a radar whose city is gone only on «Сохранить»', function (): void {
    $chat = goneCityCard('andijan');
    WizardHarness::then($chat, 'bot.subs.buttons.edit');

    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075');

    $radar = Radar::query()->sole();
    expect($radar->city)->toBe('andijan')
        ->and($radar->filters)->toMatchArray(['city' => 'andijan', 'districts' => [], 'zones' => [], 'polygon' => null, 'rooms_max' => 2, 'price_max' => 800]);
});

it('leaves a radar whose city is gone as it was on cancel', function (): void {
    $chat = goneCityCard('andijan');
    $before = Radar::query()->sole()->filters;
    WizardHarness::then($chat, 'bot.subs.buttons.edit');

    $chat->press('bot.wizard.cancel')->expectSilent()->expectEdit('TXT-BOT-026', [])->expectNothing();

    expect(Radar::query()->sole()->filters)->toBe($before);
});

it('keeps the sentence about the city through other steps and Back, and drops it once the area is answered', function (): void {
    $chat = goneCityCard();
    WizardHarness::then($chat, 'bot.subs.buttons.edit', 'bot.review.edit.rooms', '2–3');
    expect(WizardHarness::lastText($chat))->toContain(goneCityNotice());

    WizardHarness::then($chat, 'bot.review.edit.area', 'Юнусабад', 'bot.buttons.back');
    expect(WizardHarness::lastText($chat))->toContain(goneCityNotice());

    WizardHarness::then($chat, 'bot.review.edit.area', 'Готово (0)');
    expect(WizardHarness::lastText($chat))->toContain('Радар — что изменить?')->not->toContain(goneCityNotice());
});

it('answers a retry of the row that opened the edit in the default city with the same screen', function (): void {
    $chat = goneCityCard();
    $api = $chat->api();
    $card = collect($api->calls())->last(fn (array $call): bool => $call[0] === 'editMessageText')[1]['message_id'];
    $update = (new UpdateFactory(900_000_301))->callback(CallbackCodec::encode('sb', Radar::query()->sole()->id, 'ed'), $card);
    $row = (new TelegramUpdate)->forceFill(['id' => 9301, 'update_id' => $update['update_id']]);
    $from = count($api->calls());

    app(UpdateRouter::class)->process($update, $row);
    $first = array_slice($api->calls(), $from);
    Cache::forget('bot:replies:9301');
    app(UpdateRouter::class)->process($update, $row);
    $second = array_slice($api->calls(), $from + count($first));
    WizardHarness::skip($chat);

    $edits = static fn (array $calls): array => array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'editMessageText'));
    expect($edits($first))->toHaveCount(1)
        ->and($edits($first)[0][1]['text'])->toContain('Город этого радара больше не поддерживается')
        ->and($edits($second))->toBe($edits($first))
        ->and(array_column($second, 0))->not->toContain('sendMessage');
});

it('answers «source unavailable» and opens no edit when the reference has no city to put in place of the one that is gone', function (): void {
    WizardReferenceFixture::bind()->noCities = true;
    $chat = goneCityCard();
    $before = Radar::query()->sole()->filters;

    $chat->press('bot.subs.buttons.edit')->expectToast('bot.common.source_unavailable')->expectNothing();

    expect(WizardHarness::store()->current())->toBeNull()
        ->and(Radar::query()->sole()->filters)->toBe($before);
});

it('answers the outdated alert and shows the list when the radar was deleted during the edit', function (): void {
    $chat = editScreen();
    RadarScreens::radar(RadarScreens::user(), ['price_max' => 600], daysAgo: 0);
    Radar::query()->where('filters->price_max', 800)->delete();

    $chat->press('bot.radar.edit_save')->expectAlert('TXT-BOT-039')->expectEdit(RadarScreens::list(1))->expectNothing();

    expect(Radar::query()->count())->toBe(1)
        ->and(WizardHarness::store()->current())->toBeNull();
});

it('refuses an edit that makes the radar a twin of another: the toast, nothing changed, the screen kept', function (): void {
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2]);
    RadarScreens::radar(RadarScreens::user(), ['rooms_min' => 2, 'rooms_max' => 3], daysAgo: 0);
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');

    $chat->press('bot.radar.edit_save')->expectToast('bot.radar.twin_exists')->expectNothing();

    expect(Radar::query()->orderBy('created_at')->first()->filters['rooms_max'])->toBe(2)
        ->and(WizardHarness::store()->current()?->kind)->toBe(ConversationKind::WizardEdit);

    $chat->press('bot.wizard.cancel')->expectSilent()->expectEdit('TXT-BOT-026', []);
});

it('answers the older of two edit sessions with the outdated alert on save', function (): void {
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2]);
    $radar = Radar::query()->sole();
    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'ed'));
    WizardHarness::skip($chat);
    $sid = WizardHarness::store()->current()?->sid;

    $older = collect($chat->api()->calls())->filter(fn (array $call): bool => $call[0] === 'editMessageText')->values()[1][1]['reply_markup']['inline_keyboard'][4][0]['callback_data'];
    expect($older)->not->toContain((string) $sid);

    $chat->pressData($older)->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

    expect(WizardHarness::store()->current()?->sid)->toBe($sid)
        ->and($radar->fresh()->updated_at->equalTo($radar->updated_at))->toBeTrue();
});

it('saves once on a double tap of «Сохранить»', function (): void {
    $chat = editScreen(['rooms_min' => 2, 'rooms_max' => 2]);
    WizardHarness::then($chat, 'bot.review.edit.rooms', '2–3');
    $save = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'editMessageText')[1]['reply_markup']['inline_keyboard'][4][0]['callback_data'];
    $chat->pressData($save)->expectToast('TXT-BOT-075');
    WizardHarness::skip($chat);

    $chat->pressData($save)->expectSilent()->expectNothing();
});

it('takes a typed amount in an edit: the edit screen arrives as a new message, and its save stores the price', function (): void {
    $chat = editScreen();
    WizardHarness::then($chat, 'bot.review.edit.budget', 'bot.wizard.budget.own_amount');

    $chat->send('650');
    $calls = array_slice($chat->api()->calls(), WizardHarness::skip($chat) - 2);
    expect(array_column($calls, 0))->toBe(['editMessageReplyMarkup', 'sendMessage'])
        ->and($calls[1][1]['text'])->toContain('Радар — что изменить?')->toContain('до $650/мес');

    $chat->press('bot.radar.edit_save')->expectToast('TXT-BOT-075')->expectEdit(['parts' => ['bot.radar.saved', '🏠 Аренда · квартира', '📍 Ташкент целиком', '💰 до $650/мес', '👤 все объявления']], [['bot.radar.open_list', 'bot.buttons.new_radar']]);

    expect(Radar::query()->sole()->filters['price_max'])->toBe(650);
});

it('shows the unchanged radar card on cancel while bot.dev030 is on (LB-BOT-020)')->todo('DEV-030 is not approved; bot.dev030 stays off');

it('titles every saved edit «Радар изменён» with the real status line while bot.dev031 is on (LB-BOT-021)')->todo('DEV-031 is not approved; bot.dev031 stays off');

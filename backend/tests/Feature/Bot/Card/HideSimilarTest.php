<?php

use App\Enums\Delivery\CardOrigin;
use App\Enums\Personal\ReportReason;
use App\Models\BotListingMessage;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\Radar;
use App\Models\RadarHideRule;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Services\Radar\RadarWriteLimit;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\ListingDetails;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Database\Factories\RadarFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 11, section 8 and "Hide-rule target": `Скрыть похожие` opens the submenu on the pressed copy, a rule
 * button stores a rule in the radar `HideRuleTarget` names — the radar of the button, else the radar that delivered
 * the copy, else the user's only radar; with several the bot asks, with none it says so and stores nothing — through
 * `RadarHideRuleService::addFromListing()` of WP-45. While radars are switched off (DEC-51) nothing is stored.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/', 'radar.creation_enabled' => true]);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
    ListingRef::factory()->create(['listing_number' => 100001, 'source_channel' => 'stub_channel_a', 'district_code' => 'yunusobod']);
});

function pressHide(UpdateFactory $factory, string $op, ?string $radar = null, int $messageId = 300, int $number = 100001): void
{
    $values = $radar === null ? [] : [$radar];
    $factory->post($factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36($number), $op, ...$values), $messageId))->assertOk();
}

/** @return list<list<string>> the labels by row of the keyboard of the call */
function hideLabels(array $params): array
{
    return array_map(static fn (array $row): array => array_column($row, 'text'), $params['reply_markup']['inline_keyboard'] ?? []);
}

function radarOf(User $user, array $filters = [], array $attributes = []): Radar
{
    static $price = 1000;

    return Radar::factory()->create(['user_id' => $user->id, ...Radar::filterAttributes(SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, 'price_max' => $price++, ...$filters])), ...$attributes]);
}

/** A radar title as the choice shows it: at most 40 characters. */
function radarLabel(string $title): string
{
    return mb_strlen($title) > 40 ? mb_substr($title, 0, 39).'…' : $title;
}

/** @return list<array{string, string, string}> radar, kind, target of every rule */
function hideRules(): array
{
    return RadarHideRule::query()->orderBy('id')->get()->map(static fn (RadarHideRule $rule): array => [$rule->radar_id, $rule->kind->value, $rule->target])->all();
}

it('answers «Что скрыть?» and turns the pressed copy\'s keyboard into the submenu, with the realtor row by default', function (): void {
    pressHide($this->factory, 'hs');

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('card.hide.prompt'))
        ->and($this->api->calls()[1][1]['message_id'])->toBe(300)
        ->and(hideLabels($this->api->calls()[1][1]))->toBe([['📢 Канал @stub_channel_a'], ['📍 Район Юнусабад'], ['👤 Этого риелтора'], ['✖️ Отмена']]);
});

it('shows the realtor row only for a phone author while author rules are on', function (bool $rules, ?string $kind, bool $shown): void {
    config(['radar.author_hide_rules' => $rules]);
    $fake = FakeListingSource::bind();
    $fake->details = static fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details(['number' => $number, 'author' => ['kind' => $kind, 'label' => 'x', 'count' => 1]]));

    pressHide($this->factory, 'hs');

    expect(in_array([BotText::plain('card.hide.realtor')], hideLabels($this->api->calls()[1][1]), true))->toBe($shown);
})->with([
    'rules on, phone' => [true, 'phone', true],
    'rules off, phone' => [false, 'phone', false],
    'rules on, another kind' => [true, 'channel', false],
]);

it('leaves the district row out for a listing without a district', function (): void {
    $fake = FakeListingSource::bind();
    $fake->details = static fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details(['number' => $number, 'district' => null]));

    pressHide($this->factory, 'hs');

    expect(hideLabels($this->api->calls()[1][1]))->not->toContain(['📍 Район Юнусабад'])->toContain(['✖️ Отмена']);
});

it('restores the card keyboard on ✖️ Отмена and answers silently', function (): void {
    pressHide($this->factory, 'hx');

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and(array_keys($this->api->calls()[0][1]))->toBe(['callback_query_id'])
        ->and(json_encode($this->api->calls()[1][1]['reply_markup']))->toContain(':hs')->toContain(':fv:1');
});

it('stores the rule in the radar that delivered the pressed copy', function (): void {
    $first = radarOf($this->user);
    $delivering = radarOf($this->user);
    BotListingMessage::factory()->create(['user_id' => $this->user->id, 'chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 300, 'listing_number' => 100001, 'radar_id' => $delivering->id, 'origin' => CardOrigin::Instant]);

    pressHide($this->factory, 'hc');

    expect(hideRules())->toBe([[$delivering->id, 'channel', 'stub_channel_a']])
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('card.hide.saved'))
        ->and(json_encode($this->api->calls()[1][1]['reply_markup']))->toContain(':hs');
    expect($first->id)->not->toBe($delivering->id);
});

it('stores the rule in the user\'s only radar when the copy names none, a paused one too', function (bool $active): void {
    $radar = radarOf($this->user, attributes: ['active' => $active]);

    pressHide($this->factory, 'hd');

    expect(hideRules())->toBe([[$radar->id, 'district', 'yunusobod']]);
})->with(['active' => [true], 'paused' => [false]]);

it('refuses a hide rule as the 31st radar write of a minute: the slow-down toast, no rule, the submenu kept', function (): void {
    radarOf($this->user);
    $key = RadarWriteLimit::key($this->user->id);
    foreach (range(1, 30) as $ignored) {
        RateLimiter::hit($key, 60);
    }

    pressHide($this->factory, 'hd');

    expect(hideRules())->toBe([])
        ->and(array_column($this->api->calls(), 0))->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('common.slow_down'))
        ->and(RateLimiter::attempts($key))->toBe(30);
});

it('counts a stored hide rule, and no submenu press, against the radar-write bucket', function (): void {
    $radar = radarOf($this->user);

    pressHide($this->factory, 'hs');
    pressHide($this->factory, 'hx');
    expect(RateLimiter::attempts(RadarWriteLimit::key($this->user->id)))->toBe(0);

    pressHide($this->factory, 'hd');
    expect(hideRules())->toBe([[$radar->id, 'district', 'yunusobod']])
        ->and(RateLimiter::attempts(RadarWriteLimit::key($this->user->id)))->toBe(1);
});

it('treats a deleted radar of the log as none', function (): void {
    $gone = radarOf($this->user);
    $only = radarOf($this->user);
    BotListingMessage::factory()->create(['user_id' => $this->user->id, 'chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 300, 'listing_number' => 100001, 'radar_id' => $gone->id, 'origin' => CardOrigin::Instant]);
    $gone->delete();

    pressHide($this->factory, 'hc');

    expect(hideRules())->toBe([[$only->id, 'channel', 'stub_channel_a']]);
});

it('asks which radar when there are several, newest first, and stores the rule only in the chosen one', function (): void {
    $older = radarOf($this->user, ['districts' => ['yunusobod'], 'price_max' => 700], ['created_at' => now()->subDays(3)]);
    $newer = radarOf($this->user, ['types' => ['house'], 'price_max' => 900], ['created_at' => now()->subDay()]);

    pressHide($this->factory, 'hc');

    $choice = $this->api->calls()[1][1];
    $rows = $choice['reply_markup']['inline_keyboard'];

    expect($this->api->calls()[0][1]['text'])->toBe(BotText::plain('card.hide.which_radar'))
        ->and(hideRules())->toBe([])
        ->and(hideLabels($choice))->toBe([[radarLabel(RadarTitle::of($newer, 'ru'))], [radarLabel(RadarTitle::of($older, 'ru'))], ['✖️ Отмена']])
        ->and($rows[1][0]['callback_data'])->toEndWith(':hc:'.$older->id);

    pressHide($this->factory, 'hc', $older->id);

    expect(hideRules())->toBe([[$older->id, 'channel', 'stub_channel_a']])
        ->and($this->api->calls()[2][1]['text'])->toBe(BotText::plain('card.hide.saved'));
});

it('says the rule needs a radar, restores the keyboard and stores nothing when the user has none', function (): void {
    pressHide($this->factory, 'hc');

    expect(hideRules())->toBe([])
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('card.hide.no_radar'))
        ->and(json_encode($this->api->calls()[1][1]['reply_markup']))->toContain(':hs');
});

it('stores nothing while radars are switched off, and says so without asking for a radar', function (int $radars): void {
    config(['radar.creation_enabled' => false]);

    foreach (range(1, $radars) as $ignored) {
        radarOf($this->user);
    }

    pressHide($this->factory, 'hc');

    expect(hideRules())->toBe([])
        ->and($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('card.hide.no_radar'))
        ->and(json_encode($this->api->calls()[1][1]['reply_markup']))->toContain(':hs');
})->with(['one radar' => [1], 'two radars' => [2]]);

it('never takes another user\'s radar named by the log of the pressed copy', function (): void {
    $mine = radarOf($this->user);
    $foreign = radarOf(User::factory()->create());
    BotListingMessage::factory()->create(['user_id' => $this->user->id, 'chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 300, 'listing_number' => 100001, 'radar_id' => $foreign->id, 'origin' => CardOrigin::Instant]);

    pressHide($this->factory, 'hc');

    expect(hideRules())->toBe([[$mine->id, 'channel', 'stub_channel_a']]);
});

it('keeps the same rule once', function (): void {
    $radar = radarOf($this->user);

    pressHide($this->factory, 'hc');
    pressHide($this->factory, 'hc', messageId: 301);

    expect(hideRules())->toBe([[$radar->id, 'channel', 'stub_channel_a']]);
});

it('answers a ledger-row retry with what its first run decided, even after radars were switched off', function (): void {
    $radar = radarOf($this->user);
    $data = CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'hc');
    $payload = CallbackCodec::decode($data);
    $ctx = new BotContext($this->user, 'ru', UpdateFactory::FIRST_USER_ID, 300, 71, 'q-71', IncomingUpdate::fromArray((new UpdateFactory)->callback((string) $data, 300), 'homi_test_bot'), app(TelegramBot::class), 71);
    $run = static fn (): array => app(CardCallback::class)->handle($ctx, $payload);

    $first = $run();
    config(['radar.creation_enabled' => false]);
    $retry = $run();

    expect($first[0])->toBeInstanceOf(Toast::class)
        ->and($first[0]->text)->toBe(BotText::plain('card.hide.saved'))
        ->and($retry[0]->text)->toBe(BotText::plain('card.hide.saved'))
        ->and(hideRules())->toBe([[$radar->id, 'channel', 'stub_channel_a']]);
});

it('answers another user\'s radar and a radar deleted before the choice with the outdated alert and the card keyboard back', function (string $case): void {
    $other = radarOf(User::factory()->create());
    $mine = radarOf($this->user);
    $key = match ($case) {
        'foreign' => $other->id,
        'deleted' => tap($mine->id, static fn () => $mine->delete()),
    };

    pressHide($this->factory, 'hc', $key);

    expect(hideRules())->toBe([])
        ->and($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1])->toHaveKey('show_alert')
        ->and(hideLabels($this->api->calls()[1][1])[2])->toBe(['⭐ В избранное', 'Это риелтор']);
})->with(['foreign', 'deleted']);

it('treats a forged radar key as an outdated button', function (): void {
    radarOf($this->user);

    pressHide($this->factory, 'hc', 'not-a-ulid');

    expect(hideRules())->toBe([])
        ->and($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1])->toHaveKey('show_alert')
        ->and($this->api->calls()[1][1]['reply_markup'])->toBe(['inline_keyboard' => []]);
});

it('answers a rule button the card no longer offers with the outdated alert and the card keyboard back', function (): void {
    config(['radar.author_hide_rules' => false]);
    radarOf($this->user);

    pressHide($this->factory, 'ha');

    expect(hideRules())->toBe([])
        ->and($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1])->toHaveKey('show_alert')
        ->and(hideLabels($this->api->calls()[1][1])[2])->toBe(['⭐ В избранное', 'Это риелтор']);
});

it('accepts only the radar scope until DEV-034 is approved', function (): void {
    expect(config('bot.hide_rules.scope'))->toBe('radar');
});

it('words a radar title as TXT-BOT-059', function (): void {
    $radar = radarOf($this->user, ['types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'districts' => ['yunusobod', 'chilonzor'], 'price_max' => 800]);

    expect(RadarTitle::of($radar, 'ru'))->toBe('Аренда · квартира · 2 комн. · Ташкент · Юнусабад +1 · до $800/мес');
});

it('with scope user, stores a channel rule as a blocked source without asking for a radar')->todo();
it('with scope user, stores a realtor rule as a blocked author')->todo();
it('with scope user, stores a district rule user-wide, shown in «Скрытое»')->todo();

it('answers the outdated alert when the chosen radar is deleted between the choice and the store (F4)', function (): void {
    $radar = radarOf($this->user);
    radarOf($this->user);
    Radar::retrieved(static function (Radar $retrieved) use ($radar): void {
        static $deleted = false;

        if (! $deleted && $retrieved->id === $radar->id) {
            $deleted = true;
            Radar::query()->whereKey($radar->id)->delete();
        }
    });

    pressHide($this->factory, 'hc', $radar->id);

    expect(hideRules())->toBe([])
        ->and($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1])->toMatchArray(['text' => BotText::plain('stale.alert'), 'show_alert' => true])
        ->and(hideLabels($this->api->calls()[1][1])[2])->toBe(['⭐ В избранное', 'Это риелтор']);
});

it('answers quietly and logs one line when listing_refs files no target for the rule', function (): void {
    radarOf($this->user);
    ListingRef::query()->delete();
    Log::spy();

    pressHide($this->factory, 'hc');

    expect(hideRules())->toBe([])
        ->and($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and(array_keys($this->api->calls()[0][1]))->toBe(['callback_query_id']);
    Log::shouldHaveReceived('info')->with('bot.card.hide_rule_without_target', Mockery::on(static fn (array $context): bool => array_keys($context) === ['update_id', 'kind']))->once();
});

it('treats a hide press on a rented copy as an outdated button', function (string $op): void {
    radarOf($this->user);
    ListingVote::factory()->create(['user_id' => $this->user->id, 'listing_number' => 100001, 'reason' => ReportReason::Rented]);

    pressHide($this->factory, $op);

    expect(hideRules())->toBe([])
        ->and($this->api->calls()[0][1])->toHaveKey('show_alert')
        ->and(hideLabels($this->api->calls()[1][1])[2])->toBe(['⭐ В избранное', '↩️ Не сдано']);
})->with(['hs', 'hc', 'hx']);

it('stores no rule for a withdrawn listing and re-renders the copy silently', function (): void {
    radarOf($this->user);
    ListingRef::factory()->create(['listing_number' => 100015, 'source_channel' => 'stub_channel_a', 'district_code' => 'yunusobod']);

    pressHide($this->factory, 'hc', number: 100015);

    expect(hideRules())->toBe([])
        ->and($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(array_keys($this->api->calls()[1][1]))->toBe(['callback_query_id']);
});

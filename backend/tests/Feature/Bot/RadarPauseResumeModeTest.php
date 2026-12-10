<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Identity\BotChatState;
use App\Enums\Radar\HideRuleKind;
use App\Enums\RadarMode;
use App\Models\FoundAnswer;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\TelegramUpdate;
use App\Services\Radar\FoundAskPolicy;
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
use Tests\Support\FakeListingSource;
use Tests\Support\RadarApi;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-55 step 5, feature test 2: pause, resume and the delivery mode on the radar card (BTN-050 … BTN-053, TXT-BOT-062
 * … TXT-BOT-065, BR-BOT-066, BR-BOT-067). Every write goes through `RadarService` inside `BotRadarWrite::run()`; a press
 * is decided once per ledger row; a mode change never changes `active` and a pause never changes the mode.
 */

beforeEach(function (): void {
    RadarScreens::install();
});

/** The conversation with the card of the user's radar open. */
function openCard(array $attributes = [], string $title = RadarScreens::TITLE): Conversation
{
    RadarScreens::radar(RadarScreens::user(), [], $attributes);
    $chat = conversation();
    $chat->send('/subs');
    WizardHarness::skip($chat);
    $chat->press([($attributes['active'] ?? true) ? 'bot.subs.row_active' : 'bot.subs.row_paused', ['title' => $title]]);
    WizardHarness::skip($chat);

    return $chat;
}

const PAUSED_KEYBOARD = [
    ['bot.subs.buttons.resume', 'bot.subs.buttons.edit'],
    ['bot.subs.buttons.mode_digest'],
    ['bot.subs.buttons.delete', 'bot.subs.buttons.to_list'],
];

/** Runs one update through the router as the ledger job would for the row. */
function radarRow(array $update, int $row): void
{
    app(UpdateRouter::class)->process($update, (new TelegramUpdate)->forceFill(['id' => $row, 'update_id' => $update['update_id']]));
}

it('pauses: the toast, the paused card, then the poll as a new message', function (): void {
    $chat = openCard();

    $chat->press('bot.subs.buttons.pause')
        ->expectToast('TXT-BOT-062')
        ->expectEdit(RadarScreens::card('bot.subs.card.status_paused'), PAUSED_KEYBOARD)
        ->expectNew(['parts' => ['bot.found.question', 'bot.found.question_hint']]);

    expect(Radar::query()->sole())->active->toBeFalse()->mode->toBe(RadarMode::Instant)->paused_at->not->toBeNull();
});

it('resumes with nothing unseen: TXT-BOT-063 and the active card', function (): void {
    $chat = openCard(['active' => false, 'paused_at' => now()]);

    $chat->press('bot.subs.buttons.resume')->expectToast('TXT-BOT-063')->expectEdit(RadarScreens::card(), RadarScreens::CARD_KEYBOARD);

    expect(Radar::query()->sole()->active)->toBeTrue();
});

it('resumes with three unseen listings: the toast with three, then their list, recorded as delivered', function (): void {
    config(['radar.starter_enabled' => true]);
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    $source->withItems(array_fill_keys([100001, 100002, 100003], []));
    $source->previewsFromItems = true;
    $chat = openCard(['active' => false, 'paused_at' => now()]);

    $chat->press('bot.subs.buttons.resume')
        ->expectToast('Радар снова включён ▶️ 3 объявления, которые вы не видели, — ниже')
        ->expectEdit(RadarScreens::card(), RadarScreens::CARD_KEYBOARD);
    $list = $chat->api()->calls()[count($chat->api()->calls()) - 1];
    WizardHarness::skip($chat);

    expect($list[0])->toBe('sendMessage')
        ->and($list[1]['text'])->toContain('🗂')
        ->and(RadarDelivery::query()->orderBy('listing_number')->pluck('listing_number')->all())->toBe([100001, 100002, 100003])
        ->and(RadarDelivery::query()->pluck('origin')->unique()->all())->toBe([DeliveryOrigin::Starter]);
});

it('words the resumed count in ru, uz and en', function (): void {
    expect(BotText::choice('subs.resumed_found', 1, [], 'ru'))->toBe('Радар снова включён ▶️ 1 объявление, которое вы не видели, — ниже')
        ->and(BotText::choice('subs.resumed_found', 5, [], 'ru'))->toBe('Радар снова включён ▶️ 5 объявлений, которые вы не видели, — ниже')
        ->and(BotText::choice('subs.resumed_found', 3, [], 'uz'))->toBe('Radar yana yoqildi ▶️ Siz koʻrmagan 3 ta eʼlon — pastda')
        ->and(BotText::choice('subs.resumed_found', 1, [], 'en'))->toBe('Radar is on again ▶️ 1 listing you haven’t seen is below')
        ->and(BotText::choice('subs.resumed_found', 3, [], 'en'))->toBe('Radar is on again ▶️ 3 listings you haven’t seen are below');
});

it('switches to the digest and back without touching active', function (): void {
    $chat = openCard();

    $chat->press('bot.subs.buttons.mode_digest')->expectToast('TXT-BOT-064')
        ->expectEdit(RadarScreens::card('bot.subs.card.status_digest'), [
            ['bot.subs.buttons.pause', 'bot.subs.buttons.edit'],
            ['bot.subs.buttons.mode_instant'],
            ['bot.subs.buttons.delete', 'bot.subs.buttons.to_list'],
        ]);
    expect(Radar::query()->sole())->mode->toBe(RadarMode::Digest)->active->toBeTrue();

    $chat->press('bot.subs.buttons.mode_instant')->expectToast('TXT-BOT-065')->expectEdit(RadarScreens::card(), RadarScreens::CARD_KEYBOARD);
    expect(Radar::query()->sole())->mode->toBe(RadarMode::Instant)->active->toBeTrue();
});

it('keeps the digest mode across a pause and shows paused over digest', function (): void {
    $chat = openCard(['mode' => RadarMode::Digest]);

    $chat->press('bot.subs.buttons.pause')->expectToast('TXT-BOT-062')->expectEdit(RadarScreens::card('bot.subs.card.status_paused'))
        ->expectNew(['parts' => ['bot.found.question', 'bot.found.question_hint']]);

    expect(Radar::query()->sole())->mode->toBe(RadarMode::Digest)->active->toBeFalse();
});

it('answers a pause on an old card of a paused radar with the toast and the card, and asks no second poll', function (): void {
    $chat = openCard();
    $chat->press('bot.subs.buttons.pause')->expectToast('TXT-BOT-062')->expectEdit(RadarScreens::card('bot.subs.card.status_paused'))
        ->expectNew(['parts' => ['bot.found.question', 'bot.found.question_hint']]);
    Cache::forget(FoundAskPolicy::key(RadarScreens::user()));
    $radar = Radar::query()->sole();

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'ps'))->expectToast('TXT-BOT-062')->expectEdit(RadarScreens::card('bot.subs.card.status_paused'))
        ->expectNothing();

    expect($radar->fresh()->paused_at?->equalTo($radar->paused_at))->toBeTrue();
});

it('answers the same toast to a mode already set, writing nothing', function (): void {
    $chat = openCard();
    $updated = Radar::query()->sole()->updated_at;

    $chat->pressData(CallbackCodec::encode('sb', Radar::query()->sole()->id, 'in'))->expectToast('TXT-BOT-065')->expectEdit(RadarScreens::card());

    expect(Radar::query()->sole()->updated_at->equalTo($updated))->toBeTrue();
});

it('answers a forged key of another user\'s radar as outdated and leaves that radar alone', function (string $op): void {
    $other = RadarScreens::radar(RadarScreens::user('B'), ['price_max' => 999]);
    RadarScreens::rule($other, HideRuleKind::Channel, 'kvartiry_tashkent');
    $chat = openCard();

    $chat->pressData(CallbackCodec::encode('sb', $other->id, $op))->expectAlert('TXT-BOT-039')->expectKeyboardRemoved()->expectNothing();

    expect($other->fresh())->active->toBeTrue()->mode->toBe(RadarMode::Instant)
        ->and($other->hideRules()->count())->toBe(1)
        ->and(FoundAnswer::query()->count())->toBe(0)
        ->and(WizardHarness::store()->current())->toBeNull();
})->with(['ps', 'on', 'dg', 'in', 'ra', 'ed', 'dl', 'dln']);

it('refuses the 31st radar write of a minute with the slow-down toast and writes nothing', function (): void {
    // The bot's own interactive limit (30 a minute, every press) would silence the presses before the radar bucket
    // fills; raised here so the test sees the radar-write bucket alone.
    config(['bot.limits.interactive_per_minute' => 1000, 'bot.limits.silent_after_per_minute' => 1000]);
    $chat = openCard();
    $radar = Radar::query()->sole();

    foreach (range(1, 30) as $i) {
        $chat->pressData(CallbackCodec::encode('sb', $radar->id, $i % 2 === 1 ? 'dg' : 'in'));
        WizardHarness::skip($chat);
    }

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'ps'))->expectToast('bot.common.slow_down')->expectNothing();

    expect($radar->fresh()->active)->toBeTrue()
        ->and(RateLimiter::attempts(RadarWriteLimit::key(RadarScreens::user()->id)))->toBe(30);
});

it('does not count the views: the card, the list and the delete question', function (): void {
    // The bot's own interactive limit (30 a minute, every press) would silence the presses before the radar bucket
    // fills; raised here so the test sees the radar-write bucket alone.
    config(['bot.limits.interactive_per_minute' => 1000, 'bot.limits.silent_after_per_minute' => 1000]);
    $chat = openCard();
    $radar = Radar::query()->sole();

    foreach (range(1, 12) as $ignored) {
        foreach (['op', 'dl', 'dln'] as $op) {
            $chat->pressData(CallbackCodec::encode('sb', $radar->id, $op));
            WizardHarness::skip($chat);
        }

        $chat->pressData(CallbackCodec::encode('sb', '0', 'ls'));
        WizardHarness::skip($chat);
    }

    expect(RateLimiter::attempts(RadarWriteLimit::key(RadarScreens::user()->id)))->toBe(0);

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'ps'))->expectToast('TXT-BOT-062');
});

it('shares the radar-write bucket with the API, both ways', function (): void {
    // The bot's own interactive limit (30 a minute, every press) would silence the presses before the radar bucket
    // fills; raised here so the test sees the radar-write bucket alone.
    config(['bot.limits.interactive_per_minute' => 1000, 'bot.limits.silent_after_per_minute' => 1000]);
    $user = RadarScreens::user();
    $user->forceFill(['bot_chat_state' => BotChatState::Active])->save();
    $chat = openCard();
    $radar = Radar::query()->sole();
    RadarApi::actAs($user);

    foreach (range(1, 30) as $i) {
        $this->patchJson("/api/v1/radars/{$radar->id}", ['mode' => $i % 2 === 1 ? 'digest' : 'instant'])->assertOk();
    }

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'ps'))->expectToast('bot.common.slow_down')->expectNothing();
    expect($radar->fresh()->active)->toBeTrue();

    RateLimiter::clear(RadarWriteLimit::key($user->id));

    foreach (range(1, 30) as $i) {
        $chat->pressData(CallbackCodec::encode('sb', $radar->id, $i % 2 === 1 ? 'dg' : 'in'));
        WizardHarness::skip($chat);
    }

    $this->patchJson("/api/v1/radars/{$radar->id}", ['active' => false])->assertStatus(429);
    expect($radar->fresh()->active)->toBeTrue();
});

it('refuses to resume beyond the limit with the alert, and the radar stays paused', function (): void {
    config(['radar.max' => 1]);
    RadarScreens::radar(RadarScreens::user(), ['price_max' => 500], daysAgo: 3);
    $chat = conversation();
    $paused = RadarScreens::radar(RadarScreens::user(), [], ['active' => false, 'paused_at' => now()]);
    $chat->send('/subs');
    WizardHarness::skip($chat);
    $chat->press(['bot.subs.row_paused', ['title' => RadarScreens::TITLE]]);
    WizardHarness::skip($chat);

    $chat->press('bot.subs.buttons.resume')->expectAlert(['bot.radar.limit_reached', ['n' => '1']]);

    expect($paused->fresh()->active)->toBeFalse();
});

it('answers a retried ledger row as its first run did: one write, the same poll, the policy asked once', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    $api = FakeBotApi::install();
    $update = (new UpdateFactory)->callback(CallbackCodec::encode('sb', $radar->id, 'ps'), 5);

    radarRow($update, 900);
    Cache::forget('bot:replies:900');
    radarRow($update, 900);

    $methods = array_column($api->calls(), 0);
    expect($methods)->toBe(['answerCallbackQuery', 'editMessageText', 'sendMessage', 'answerCallbackQuery', 'editMessageText', 'sendMessage'])
        ->and($api->calls()[5][1]['text'])->toBe($api->calls()[2][1]['text'])
        ->and($radar->fresh()->active)->toBeFalse();
});

it('does not let a retry of an older press undo a newer one', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    FakeBotApi::install();
    $factory = new UpdateFactory;
    $pause = $factory->callback(CallbackCodec::encode('sb', $radar->id, 'ps'), 5);
    $resume = $factory->callback(CallbackCodec::encode('sb', $radar->id, 'on'), 5);

    radarRow($pause, 900);
    radarRow($resume, 901);
    Cache::forget('bot:sb:row:900');
    Cache::forget('bot:replies:900');
    radarRow($pause, 900);

    expect($radar->fresh()->active)->toBeTrue();
});

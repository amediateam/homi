<?php

use App\Enums\Delivery\CardOrigin;
use App\Enums\Radar\HideRuleKind;
use App\Models\BotListingMessage;
use App\Models\FoundAnswer;
use App\Models\Radar;
use App\Models\RadarHideRule;
use App\Models\TelegramUpdate;
use App\Services\Radar\FoundAskPolicy;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-55 steps 6 and 7, feature test 3: «Показать скрытое» (BTN-054, TXT-BOT-066, BR-BOT-063) in the legacy behaviour —
 * every rule cleared at once, no question (LB-BOT-024 behind DEV-033, off) — and the delete with its confirmation
 * (BOT-068, BTN-057 … BTN-059, TXT-BOT-061, TXT-BOT-067, BR-BOT-068): the list or the empty state, the poll with the
 * trigger `delete`, a second confirm deleting nothing.
 */

beforeEach(function (): void {
    RadarScreens::install();
});

const CONFIRM_KEYBOARD = [['bot.subs.buttons.delete_yes', 'bot.subs.buttons.delete_cancel']];

const POLL_PARTS = ['parts' => ['bot.found.question', 'bot.found.question_hint']];

/** The conversation with the card of the radar open (the user's radars are stored by the caller). */
function radarCardOf(string $title = RadarScreens::TITLE, int $active = 1): Conversation
{
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list($active));
    $chat->press(['bot.subs.row_active', ['title' => $title]])->expectSilent();
    WizardHarness::skip($chat);

    return $chat;
}

it('clears every hide rule at once with the toast, and the card loses the 🙈 line and the button', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    RadarScreens::rule($radar, HideRuleKind::Channel, 'kvartiry_tashkent');
    RadarScreens::rule($radar, HideRuleKind::District, 'yunusobod');
    $radar->forceFill(['hidden_count' => 7])->save();
    $chat = radarCardOf();

    $chat->press('bot.subs.buttons.show_hidden')->expectToast('TXT-BOT-066')->expectEdit(RadarScreens::card(), RadarScreens::CARD_KEYBOARD)
        ->expectNothing();

    expect(RadarHideRule::query()->count())->toBe(0)
        ->and($radar->fresh()->hidden_count)->toBe(0);
});

it('answers an old «Показать скрытое» the same once nothing is hidden', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    RadarScreens::rule($radar, HideRuleKind::Channel, 'kvartiry_tashkent');
    $chat = radarCardOf();
    $chat->press('bot.subs.buttons.show_hidden')->expectToast('TXT-BOT-066')->expectEdit(RadarScreens::card());

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'ra'))->expectToast('TXT-BOT-066')->expectEdit(RadarScreens::card(), RadarScreens::CARD_KEYBOARD);
});

it('leaves the rules of the user\'s other radars alone', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    $other = RadarScreens::radar(RadarScreens::user(), ['price_max' => 600], daysAgo: 0);
    RadarScreens::rule($radar, HideRuleKind::Channel, 'kvartiry_tashkent');
    RadarScreens::rule($other, HideRuleKind::Channel, 'kvartiry_tashkent');
    $chat = radarCardOf(active: 2);

    $chat->press('bot.subs.buttons.show_hidden')->expectToast('TXT-BOT-066')->expectEdit(RadarScreens::card());

    expect(RadarHideRule::query()->pluck('radar_id')->all())->toBe([$other->id]);
});

it('does not open the DEV-033 rule list while the flag is off', function (string $op): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    RadarScreens::rule($radar, HideRuleKind::Channel, 'kvartiry_tashkent');
    $rule = RadarHideRule::query()->sole();
    $chat = radarCardOf();

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, ...explode(':', str_replace('<rule>', CallbackCodec::toBase36($rule->id), $op))))
        ->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

    expect(RadarHideRule::query()->count())->toBe(1);
})->with(['hr', 'ray', 'rr:<rule>']);

it('asks before a delete, naming the radar, with the danger style on «Да, удалить»', function (): void {
    RadarScreens::radar(RadarScreens::user());
    $chat = radarCardOf();

    $chat->press('bot.subs.buttons.delete')->expectSilent()->expectEdit(['bot.subs.delete_confirm', ['title' => RadarScreens::TITLE]], CONFIRM_KEYBOARD);

    $markup = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'editMessageText')[1]['reply_markup']['inline_keyboard'];
    expect($markup[0][0]['style'] ?? null)->toBe('danger')
        ->and($markup[0][1])->not->toHaveKey('style')
        ->and(Radar::query()->count())->toBe(1);
});

it('returns to the card on «Отмена», the radar intact', function (): void {
    RadarScreens::radar(RadarScreens::user());
    $chat = radarCardOf();
    $chat->press('bot.subs.buttons.delete')->expectSilent()->expectEdit(['bot.subs.delete_confirm', ['title' => RadarScreens::TITLE]]);

    $chat->press('bot.subs.buttons.delete_cancel')->expectSilent()->expectEdit(RadarScreens::card(), RadarScreens::CARD_KEYBOARD)->expectNothing();

    expect(Radar::query()->count())->toBe(1);
});

it('deletes with the toast and shows the list of the radars left, then the poll', function (): void {
    RadarScreens::radar(RadarScreens::user());
    RadarScreens::radar(RadarScreens::user(), ['price_max' => 600], ['active' => false], daysAgo: 0);
    $chat = radarCardOf();
    $chat->press('bot.subs.buttons.delete')->expectSilent()->expectEdit(['bot.subs.delete_confirm', ['title' => RadarScreens::TITLE]]);

    $chat->press('bot.subs.buttons.delete_yes')->expectToast('TXT-BOT-067')
        ->expectEdit(RadarScreens::list(0), [[['bot.subs.row_paused', ['title' => 'Аренда · квартира · Ташкент · до $600/мес']]], ['bot.buttons.new_radar']])
        ->expectNew(POLL_PARTS)->expectNothing();

    expect(Radar::query()->sole()->filters['price_max'])->toBe(600);
});

it('shows the empty state after the last radar', function (): void {
    RadarScreens::radar(RadarScreens::user());
    $chat = radarCardOf();
    $chat->press('bot.subs.buttons.delete')->expectSilent()->expectEdit(['bot.subs.delete_confirm', ['title' => RadarScreens::TITLE]]);

    $chat->press('bot.subs.buttons.delete_yes')->expectToast('TXT-BOT-067')->expectEdit('TXT-BOT-057', [['bot.buttons.new_radar']])->expectNew(POLL_PARTS);

    expect(Radar::query()->count())->toBe(0);
});

it('sends no poll when the policy says not to ask', function (): void {
    $user = RadarScreens::user();
    Cache::put(FoundAskPolicy::key($user), true, 60);
    RadarScreens::radar($user);
    $chat = radarCardOf();
    $chat->press('bot.subs.buttons.delete')->expectSilent()->expectEdit(['bot.subs.delete_confirm', ['title' => RadarScreens::TITLE]]);

    $chat->press('bot.subs.buttons.delete_yes')->expectToast('TXT-BOT-067')->expectEdit('TXT-BOT-057')->expectNothing();
});

it('deletes once on a double confirm: the second press answers the same toast and the list, and asks nothing', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    RadarScreens::radar(RadarScreens::user(), ['price_max' => 600], daysAgo: 0);
    $chat = radarCardOf(active: 2);
    $chat->press('bot.subs.buttons.delete')->expectSilent()->expectEdit(['bot.subs.delete_confirm', ['title' => RadarScreens::TITLE]]);
    $chat->press('bot.subs.buttons.delete_yes')->expectToast('TXT-BOT-067')->expectEdit(RadarScreens::list(1))->expectNew(POLL_PARTS);
    Cache::forget(FoundAskPolicy::key(RadarScreens::user()));

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'dly'))->expectToast('TXT-BOT-067')->expectEdit(RadarScreens::list(1))->expectNothing();

    expect(Radar::query()->count())->toBe(1)
        ->and(Cache::has(FoundAskPolicy::key(RadarScreens::user())))->toBeFalse();
});

it('deletes nothing for a forged confirm of another user\'s radar', function (): void {
    $other = RadarScreens::radar(RadarScreens::user('B'), ['price_max' => 999]);
    $chat = conversation();
    $chat->send('/subs')->expectNew('TXT-BOT-057');

    $chat->pressData(CallbackCodec::encode('sb', $other->id, 'dly'))->expectToast('TXT-BOT-067')->expectEdit('TXT-BOT-057')->expectNothing();

    expect($other->fresh())->not->toBeNull()
        ->and(FoundAnswer::query()->count())->toBe(0);
});

it('answers a retried deleting row as its first run did: the toast, the list and the same poll', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    $api = FakeBotApi::install();
    $update = (new UpdateFactory)->callback(CallbackCodec::encode('sb', $radar->id, 'dly'), 5);
    $row = (new TelegramUpdate)->forceFill(['id' => 900, 'update_id' => $update['update_id']]);

    app(UpdateRouter::class)->process($update, $row);
    Cache::forget('bot:replies:900');
    app(UpdateRouter::class)->process($update, $row);

    expect(array_column($api->calls(), 0))->toBe(['answerCallbackQuery', 'editMessageText', 'sendMessage', 'answerCallbackQuery', 'editMessageText', 'sendMessage'])
        ->and($api->calls()[5][1]['text'])->toBe($api->calls()[2][1]['text'])
        ->and(Radar::query()->count())->toBe(0);
});

it('keeps the number buttons of the deleted radar\'s starter list opening cards', function (): void {
    CardFixtures::media();
    $radar = RadarScreens::radar(RadarScreens::user());
    $chat = radarCardOf();
    $chat->press('bot.subs.buttons.delete')->expectSilent()->expectEdit(['bot.subs.delete_confirm', ['title' => RadarScreens::TITLE]]);
    $chat->press('bot.subs.buttons.delete_yes')->expectToast('TXT-BOT-067')->expectEdit('TXT-BOT-057')->expectNew(POLL_PARTS);

    $chat->pressData(CallbackCodec::encode('ln', CallbackCodec::toBase36(100001), 's', $radar->id));

    expect(collect($chat->api()->calls())->pluck(0)->all())->toContain('sendPhoto')
        ->and(BotListingMessage::query()->sole()->only(['origin', 'listing_number']))->toBe(['origin' => CardOrigin::Starter, 'listing_number' => 100001]);
});

it('removes one rule at a time with bot.dev033 on in the test, and resets hidden_count with the last rule', function (): void {
    config(['bot.dev033' => true]);
    $radar = RadarScreens::radar(RadarScreens::user());
    RadarScreens::rule($radar, HideRuleKind::Channel, 'kvartiry_tashkent');
    RadarScreens::rule($radar, HideRuleKind::District, 'yunusobod');
    $radar->forceFill(['hidden_count' => 7])->save();
    [$first, $second] = $radar->hideRules()->orderBy('id')->pluck('id')->all();
    $chat = radarCardOf();

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'rr', CallbackCodec::toBase36($first)))->expectToast('bot.subs.rule_removed');
    WizardHarness::skip($chat);
    expect($radar->hideRules()->pluck('id')->all())->toBe([$second])
        ->and($radar->fresh()->hidden_count)->toBe(7);

    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'rr', CallbackCodec::toBase36($second)))->expectToast('bot.subs.rule_removed')
        ->expectEdit(RadarScreens::card(), RadarScreens::CARD_KEYBOARD);
    expect($radar->hideRules()->count())->toBe(0)
        ->and($radar->fresh()->hidden_count)->toBe(0);
});

it('removes nothing for a rule id of another radar or another user (bot.dev033 on in the test)', function (): void {
    config(['bot.dev033' => true]);
    $radar = RadarScreens::radar(RadarScreens::user());
    RadarScreens::rule($radar, HideRuleKind::Channel, 'kvartiry_tashkent');
    $mine = RadarScreens::radar(RadarScreens::user(), ['price_max' => 600], daysAgo: 0);
    RadarScreens::rule($mine, HideRuleKind::Channel, 'arenda_uz');
    $foreign = RadarScreens::radar(RadarScreens::user('B'), ['price_max' => 999]);
    RadarScreens::rule($foreign, HideRuleKind::Channel, 'kvartiry_tashkent');
    $chat = radarCardOf(active: 2);

    foreach ([$mine, $foreign] as $owner) {
        $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'rr', CallbackCodec::toBase36((int) $owner->hideRules()->value('id'))));
        WizardHarness::skip($chat);
    }

    expect(RadarHideRule::query()->count())->toBe(3);
});

it('lists the rules with ✖ buttons and removes one at a time (DEV-033)')->todo('DEV-033 is not approved; bot.dev033 stays off');

it('asks before «Показать всё скрытое» and clears every rule on yes (DEV-033)')->todo('DEV-033 is not approved; bot.dev033 stays off');

it('shows the card once the last rule is removed (DEV-033)')->todo('DEV-033 is not approved; bot.dev033 stays off');

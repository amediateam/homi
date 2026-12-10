<?php

use App\Enums\Radar\HideRuleKind;
use App\Enums\RadarMode;
use App\Models\Radar;
use App\Telegram\Callbacks\CallbackCodec;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardHarness;

/*
 * WP-55 step 3, feature test 1: `/subs` (BOT-015, BOT-063, BOT-064) and the radar card (BOT-065, TXT-BOT-057 …
 * TXT-BOT-060). Every case but the first runs with radars switched on (the `phpunit.xml` value of WP-11).
 */

beforeEach(function (): void {
    RadarScreens::install();
});

it('answers «скоро» to /subs and to a radar button while radars are off, and renders nothing', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    config(['radar.creation_enabled' => false]);
    $chat = conversation();

    $chat->send('/subs')->expectNew('bot.radar.soon');
    $chat->pressData(CallbackCodec::encode('sb', $radar->id, 'op'))->expectSilent()->expectNew('bot.radar.soon');
    $chat->pressData(CallbackCodec::encode('sb', '0', 'ls'))->expectSilent()->expectNew('bot.radar.soon');
});

it('shows the empty state with the new-radar button', function (): void {
    conversation()->send('/subs')->expectNew('TXT-BOT-057', [['bot.buttons.new_radar']]);
});

it('lists one radar: the count of active radars, the hint and the titled button', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    $chat = conversation();

    $chat->send('/subs')->expectNew(RadarScreens::list(1), [[['bot.subs.row_active', ['title' => RadarScreens::TITLE]]], ['bot.buttons.new_radar']]);

    expect($chat->api()->calls()[0][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe('k1:sb:'.$radar->id.':op')
        ->and($chat->api()->calls()[0][1]['reply_markup']['inline_keyboard'][1][0]['callback_data'])->toBe('k1:nw');
});

it('opens the card of an active instant radar in the same message, silently', function (): void {
    RadarScreens::radar(RadarScreens::user());
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));

    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])
        ->expectSilent()
        ->expectEdit(RadarScreens::card(), RadarScreens::CARD_KEYBOARD);
});

it('shows a paused digest radar as paused, with «Включить» and «Присылать сразу»', function (): void {
    RadarScreens::radar(RadarScreens::user(), [], ['active' => false, 'paused_at' => now(), 'mode' => RadarMode::Digest]);
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(0), [[['bot.subs.row_paused', ['title' => RadarScreens::TITLE]]], ['bot.buttons.new_radar']]);

    $chat->press(['bot.subs.row_paused', ['title' => RadarScreens::TITLE]])->expectSilent()
        ->expectEdit(RadarScreens::card('bot.subs.card.status_paused'), [
            ['bot.subs.buttons.resume', 'bot.subs.buttons.edit'],
            ['bot.subs.buttons.mode_instant'],
            ['bot.subs.buttons.delete', 'bot.subs.buttons.to_list'],
        ]);
});

it('shows an active digest radar with the digest status line', function (): void {
    RadarScreens::radar(RadarScreens::user(), [], ['mode' => RadarMode::Digest]);
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));

    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()
        ->expectEdit(RadarScreens::card('bot.subs.card.status_digest'), [
            ['bot.subs.buttons.pause', 'bot.subs.buttons.edit'],
            ['bot.subs.buttons.mode_instant'],
            ['bot.subs.buttons.delete', 'bot.subs.buttons.to_list'],
        ]);
});

it('shows the hide rules of a radar on the 🙈 line, with «Показать скрытое»', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    RadarScreens::rule($radar, HideRuleKind::Channel, 'kvartiry_tashkent');
    RadarScreens::rule($radar, HideRuleKind::District, 'yunusobod');
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));

    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()
        ->expectEdit(['parts' => [RadarScreens::TITLE, 'bot.subs.card.status_active', ...RadarScreens::ROWS, ['bot.subs.card.hidden', ['rules' => '@kvartiry_tashkent · Юнусабад']]]], [
            ['bot.subs.buttons.pause', 'bot.subs.buttons.edit'],
            ['bot.subs.buttons.mode_digest'],
            ['bot.subs.buttons.show_hidden'],
            ['bot.subs.buttons.delete', 'bot.subs.buttons.to_list'],
        ]);
});

it('never shows the target of an author rule', function (): void {
    config(['radar.author_hide_rules' => true]);
    $radar = RadarScreens::radar(RadarScreens::user());
    RadarScreens::rule($radar, HideRuleKind::Author, 'author-key-secret');
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));

    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()
        ->expectEdit(['parts' => [RadarScreens::TITLE, 'bot.subs.card.status_active', ...RadarScreens::ROWS, ['bot.subs.card.hidden', ['rules' => ['key' => 'bot.subs.card.hidden_author']]]]]);

    expect(json_encode($chat->api()->calls()))->not->toContain('author-key-secret');
});

it('returns from the card to the list in the same message', function (): void {
    RadarScreens::radar(RadarScreens::user());
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));
    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()->expectEdit(RadarScreens::card());

    $chat->press('bot.subs.buttons.to_list')->expectSilent()
        ->expectEdit(RadarScreens::list(1), [[['bot.subs.row_active', ['title' => RadarScreens::TITLE]]], ['bot.buttons.new_radar']]);
});

it('answers the outdated alert to a radar deleted elsewhere, and the next /subs shows the current list', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));
    Radar::query()->whereKey($radar->id)->delete();

    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();
    $chat->send('/subs')->expectNew('TXT-BOT-057', [['bot.buttons.new_radar']]);
});

it('answers the outdated alert to a radar of another user, and shows nothing of it', function (): void {
    $other = RadarScreens::radar(RadarScreens::user('B'), ['price_max' => 999]);
    $chat = conversation();
    $chat->send('/subs')->expectNew('TXT-BOT-057');

    $chat->pressData(CallbackCodec::encode('sb', $other->id, 'op'))->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();
});

it('adds the extra-filters line for a radar made in the Mini App', function (): void {
    RadarScreens::radar(RadarScreens::user(), ['price_min' => 300]);
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));

    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()
        ->expectEdit(RadarScreens::card(rows: [...RadarScreens::ROWS, 'bot.summary.extra_filters']));
});

it('speaks English', function (): void {
    RadarScreens::radar(RadarScreens::user('A', 'en'));
    $chat = conversation('A', 'en');
    $title = 'Rent · flat · Tashkent · up to $800/month';

    $chat->send('/subs')->expectNew(RadarScreens::list(1), [[['bot.subs.row_active', ['title' => $title]]], ['bot.buttons.new_radar']]);
    $chat->press(['bot.subs.row_active', ['title' => $title]])->expectSilent()
        ->expectEdit(['parts' => [$title, 'bot.subs.card.status_active', '🏠 Rent · flat', '📍 All of Tashkent', '💰 up to $800/month', '👤 all listings']], RadarScreens::CARD_KEYBOARD);
});

it('lists ten radars in creation order, paused ones too, counting the active ones', function (): void {
    $user = RadarScreens::user();

    foreach (range(1, 10) as $i) {
        RadarScreens::radar($user, ['price_max' => 100 * $i], $i % 4 === 0 ? ['active' => false, 'paused_at' => now()] : [], daysAgo: 20 - $i);
    }

    $chat = conversation();
    $chat->send('/subs');
    $params = $chat->api()->calls()[0][1];
    $labels = array_map(static fn (array $row): string => $row[0]['text'], $params['reply_markup']['inline_keyboard']);
    $chat->expectNew(RadarScreens::list(8));

    expect($labels)->toHaveCount(11)
        ->and($labels[0])->toBe('▶️ Аренда · квартира · Ташкент · до $100/мес')
        ->and($labels[3])->toBe('⏸ Аренда · квартира · Ташкент · до $400/мес')
        ->and($labels[9])->toBe('▶️ Аренда · квартира · Ташкент · до $1 000/мес')
        ->and($labels[10])->toBe('➕ Новый радар');
});

it('cuts a long title on its list button to 60 characters', function (): void {
    RadarScreens::radar(RadarScreens::user(), ['types' => ['apartment', 'house'], 'rooms_min' => 2, 'rooms_max' => 3, 'districts' => ['yunusobod', 'chilonzor', 'mirzo_ulugbek']]);
    $chat = conversation();
    $chat->send('/subs');
    $label = $chat->api()->calls()[0][1]['reply_markup']['inline_keyboard'][0][0]['text'];
    $chat->expectNew(RadarScreens::list(1));

    expect(mb_strlen($label))->toBe(mb_strlen('▶️ ') + 60)
        ->and($label)->toEndWith('…');
});

it('keeps a wizard open across /subs', function (): void {
    $chat = conversation();
    $chat->send('/new');
    WizardHarness::skip($chat);
    $sid = WizardHarness::store()->current()?->sid;

    $chat->send('/subs')->expectNew('TXT-BOT-057');

    expect(WizardHarness::store()->current()?->sid)->toBe($sid);
});

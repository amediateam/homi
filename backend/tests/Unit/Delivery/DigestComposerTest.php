<?php

use App\Enums\Delivery\OutboxKind;
use App\Services\Delivery\DigestComposer;
use App\Services\Delivery\OutboxItem;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingSummary;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use Tests\Support\Bot\RadarSending;
use Tests\Support\ListingArrays;
use Tests\TestCase;

uses(TestCase::class);

const DIGEST_RADAR_A = '01JF0000000000000000000001';
const DIGEST_RADAR_B = '01JF0000000000000000000002';

function digestItem(int $number, string $radar = DIGEST_RADAR_A, OutboxKind $kind = OutboxKind::Digest): OutboxItem
{
    $time = RadarSending::at('17:00:00');

    return new OutboxItem($number, 1, $radar, new ListingPointer($number, null, null), $kind, $time->addSeconds($number), $time->addHours(2));
}

it('renders escaped grouped rows, numbered shortcuts, and a morning header', function (): void {
    $previews = [
        1 => ListingSummary::fromArray(ListingArrays::preview(['number' => 1])),
        2 => ListingSummary::fromArray(ListingArrays::preview([
            'number' => 2,
            'title' => 'X<&> apartment, 54 m²',
            'district' => ['code' => 'test', 'name' => 'Test & Co'],
            'price' => ['display' => '7 700 000 soʻm', 'period' => null, 'alt' => null, 'notes' => [], 'usd' => 600, 'kind' => null],
        ])),
    ];
    $result = (new DigestComposer)->compose(
        [digestItem(1), digestItem(2, DIGEST_RADAR_B, OutboxKind::QuietHold)],
        $previews,
        [DIGEST_RADAR_A => 'First radar', DIGEST_RADAR_B => '<Other radar>'],
        'uz',
        false,
    );

    expect($result['text'])->toContain(
        BotText::get('digest.header_morning', ['n' => 2], 'uz'),
        '<b>&lt;Other radar&gt;</b>',
        '1. X&lt;&amp;&gt; apartment · Test &amp; Co · 7 700 000 soʻm · @stub_channel_a · 13.11 13:10',
        '<b>First radar</b>',
    )->and($result['keyboard']['inline_keyboard'][0])->toBe([
        ['text' => '1', 'callback_data' => 'k1:ln:2:n'],
        ['text' => '2', 'callback_data' => 'k1:ln:1:n'],
    ]);
});

it('caps 30 rows, makes five buttons per row, and links the overflow to the right destination', function (bool $single): void {
    $items = $previews = [];

    foreach (range(1, 40) as $number) {
        $items[] = digestItem($number, $single || $number % 2 === 0 ? DIGEST_RADAR_A : DIGEST_RADAR_B);
        $previews[$number] = ListingSummary::fromArray(ListingArrays::preview(['number' => $number]));
    }

    $result = (new DigestComposer)->compose($items, $previews, [], 'ru', true);
    $keyboard = $result['keyboard']['inline_keyboard'];

    expect($result['listed'])->toHaveCount(30)
        ->and($result['text'])->toContain(BotText::get('digest.header', ['n' => 40]), BotText::get('digest.more', ['n' => 10]))
        ->and(Html::length($result['text']))->toBeLessThan(4096)
        ->and(array_map(count(...), $keyboard))->toBe([5, 5, 5, 5, 5, 5, 1])
        ->and($keyboard[0][0]['callback_data'])->toBe('k1:ln:'.CallbackCodec::toBase36(40).':n')
        ->and($keyboard[6][0]['web_app']['url'])->toBe('https://app.homi.test/'.($single ? '?radar='.DIGEST_RADAR_A : ''));
})->with([true, false]);

it('cuts the digest at the text limit even when the row cap has room', function (): void {
    $items = $previews = $titles = [];

    foreach (range(1, 30) as $number) {
        $radar = str_pad((string) $number, 26, '0', STR_PAD_LEFT);
        $items[] = digestItem($number, $radar);
        $previews[$number] = ListingSummary::fromArray(ListingArrays::preview([
            'number' => $number,
            'title' => str_repeat('&', 80),
        ]));
        $titles[$radar] = str_repeat('&', 80);
    }

    $result = (new DigestComposer)->compose($items, $previews, $titles, 'ru', false);
    $count = count($result['listed']);

    expect($count)->toBeGreaterThan(0)->toBeLessThan(30)
        ->and(Html::length($result['text']))->toBeLessThan(Html::TEXT_LIMIT)
        ->and($result['text'])->toContain(BotText::get('digest.header', ['n' => 30]), BotText::get('digest.more', ['n' => 30 - $count]));
});

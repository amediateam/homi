<?php

use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\NamedCode;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\Legacy\Translators\LandingLiveTranslator;
use App\Services\Sources\Legacy\Translators\LandingPinsTranslator;
use App\Services\Sources\Legacy\Translators\ReferenceTranslator;
use Illuminate\Support\Facades\Config;
use Tests\Support\LegacyFixtures;
use Tests\TestCase;

uses(TestCase::class);

/*
 * SEC-REQ-018, SEC-REQ-019: one set of hostile strings through the legacy translators of the previews, the card, the
 * reference data and the landing. What the API promises of them:
 *
 * - a text stays the text legacy sent, markup and bidirectional marks included: the answer is JSON, and whoever shows
 *   it escapes it (React, `Html::escape()` in the bot). A translator that stripped or escaped here would escape twice.
 *   The landing's texts lose control characters and the bidirectional embeddings, overrides and isolates;
 * - an address is never such a string: `LinkGuard` and `PhotoUrlRewriter` drop it, the landing builds its links itself
 *   and takes only the file name of a snapshot;
 * - a value of a closed list (a deal, a price kind, a contact mode, a landing tone, a feature, a language) and a
 *   district code of the landing are never such a string either.
 *
 * The map's labels, which do lose `<` and `&`, are in `MapPointsTranslatorTest`.
 */

/** Each string as legacy sends it, and as a text of the landing. */
dataset('hostile strings', [
    'a script element' => ['<script>alert(1)</script>', '<script>alert(1)</script>'],
    'an element behind a closed attribute' => ['"><img src=x onerror=alert(1)>', '"><img src=x onerror=alert(1)>'],
    'an attribute in single quotes' => ["' onmouseover='alert(1)", "' onmouseover='alert(1)"],
    'an element without spaces' => ['<svg/onload=alert(1)>', '<svg/onload=alert(1)>'],
    'markup as entities' => ['&lt;b&gt; &#60;b&#62;', '&lt;b&gt; &#60;b&#62;'],
    'a javascript: address' => ['javascript:alert(1)', 'javascript:alert(1)'],
    'a javascript: address in mixed case' => ['JaVaScRiPt:alert(1)//', 'JaVaScRiPt:alert(1)//'],
    'a data: address' => ['data:text/html,<script>alert(1)</script>', 'data:text/html,<script>alert(1)</script>'],
    'a data: address in base64' => ['data:text/html;base64,PHNjcmlwdD4=', 'data:text/html;base64,PHNjcmlwdD4='],
    'a Markdown link' => ['[x](javascript:alert(1))', '[x](javascript:alert(1))'],
    'a right-to-left override' => ["Уй \u{202E}gpj.exe\u{202C} x", 'Уй gpj.exe x'],
    'isolates' => ["a\u{2066}b\u{2067}c\u{2068}d\u{2069}e", 'abcde'],
    'directional marks' => ["a\u{200E}b\u{200F}c", "a\u{200E}b\u{200F}c"],
    'a control character in an address' => ["java\u{0001}script:alert(1)", 'javascript:alert(1)'],
]);

it('keeps the texts of a preview as sent and lets no hostile string be an address or a value of a list', function (string $sent): void {
    $item = LegacyFixtures::golden('feed.default')['items'][0];
    $photo = $item['photos_preview'][0];
    $preview = LegacyFixtures::summaryTranslator()->translate([
        ...$item,
        'short_title' => $sent, 'price' => '$400 · '.$sent, 'price_kind' => $sent, 'district_name' => $sent, 'place' => $sent, 'landmark' => $sent,
        'metro' => $sent, 'status_text' => $sent, 'market' => $sent, 'median_tone' => $sent, 'age' => 'Опубликовано · '.$sent,
        'posted_at' => $sent, 'deal_type' => $sent, 'photos_preview' => [$sent, $photo], 'cover' => $sent,
        'original_url' => $sent, 'sources' => [['handle' => 'stub_channel_a', 'url' => $sent]],
    ], 'tashkent');

    expect([$preview['title'], $preview['price']['notes'], $preview['district'], $preview['place'], $preview['landmark'], $preview['metro']['name']])
        ->toBe([$sent, [$sent], ['code' => null, 'name' => $sent], $sent, $sent, $sent])
        ->and([$preview['status_text'], $preview['market']['label'], $preview['market']['tone'], $preview['posted']['when']])->toBe([$sent, $sent, $sent, $sent])
        ->and([$preview['deal'], $preview['price']['kind'], $preview['posted']['at'], $preview['source_ref'], $preview['photos']['cover']])->toBe([null, null, null, null, null])
        ->and($preview['photos']['preview'])->toHaveCount(1)->each->toStartWith(LegacyFixtures::MEDIA.'/')
        ->and(ListingSummary::fromArray($preview)->title)->toBe($sent);
})->with('hostile strings');

it('keeps the texts of a card as sent and drops every hostile address', function (string $sent): void {
    $golden = LegacyFixtures::golden('listing.rent_apartment');
    $card = LegacyFixtures::detailsTranslator()->translate([
        ...$golden,
        'facts' => [['key' => 'type', 'label' => $sent, 'value' => $sent]],
        'nearby' => [['kind' => 'park', 'name' => $sent, 'km' => 0.4, 'note' => $sent], ['kind' => $sent, 'name' => 'Парк', 'km' => 0.4, 'note' => null]],
        'history' => [[...$golden['history'][0], 'channel' => $sent, 'url' => $sent, 'text' => $sent]],
        'author' => ['kind' => 'phone', 'label' => $sent, 'count' => 1],
        'offers' => [['text' => $sent, 'url' => $sent]],
        'sources' => [['handle' => $sent, 'url' => $sent]],
        'photos' => [$sent, $golden['photos'][0]],
        'owner' => $sent, 'owner_description' => $sent, 'summary' => $sent, 'original_text' => $sent, 'original_url' => $sent,
        'contact_url' => $sent, 'contact_mode' => $sent, 'call_url' => $sent, 'median_note' => $sent, 'median_district' => $sent,
    ]);

    expect($card['facts'])->toBe([['key' => 'type', 'label' => $sent, 'value' => $sent]])
        ->and($card['nearby'])->toBe([['kind' => 'park', 'name' => $sent, 'km' => 0.4, 'note' => $sent]])
        ->and([$card['price_history'][0]['channel'], $card['price_history'][0]['text'], $card['price_history'][0]['url']])->toBe([$sent, $sent, null])
        ->and($card['author']['label'])->toBe($sent)
        ->and($card['offers'])->toBe([['text' => $sent, 'url' => null]])
        ->and($card['sources'])->toBe([])
        ->and($card['photos']['items'])->toHaveCount(1)->each->toStartWith(LegacyFixtures::MEDIA.'/')
        ->and([$card['owner_label'], $card['owner']['description'], $card['summary'], $card['original']['text']])->toBe([$sent, $sent, $sent, $sent])
        ->and([$card['comparison']['note'], $card['comparison']['district']])->toBe([$sent, $sent])
        ->and([$card['original']['url'], $card['source_ref']])->toBe([null, null])
        ->and([$card['contact']['contact_url'], $card['contact']['mode']])->toBe([null, null])
        ->and($card)->not->toHaveKey('call_url')
        ->and(ListingDetails::fromArray($card)->originalText)->toBe($sent);
})->with('hostile strings');

it('keeps the names of the reference data as sent, and takes no hostile tile address, feature or language', function (string $sent): void {
    $named = [['code' => 'x', 'name' => $sent]];
    $data = ReferenceTranslator::translate([
        ...LegacyFixtures::golden('meta.ru'),
        'tiles' => $sent,
        'new_features' => [$sent, 'pets'],
        'locales' => [['code' => 'ru', 'name' => $sent], ['code' => $sent, 'name' => 'Русский']],
        'cities' => [['code' => 'tashkent', 'name' => $sent, 'center' => [41.3, 69.2], 'districts' => $named, 'zones' => $named]],
        'appliances' => $named,
        'renovations' => ['rent_long' => $named, $sent => $named],
    ], 'ru');
    $reference = ReferenceData::fromArray($data);

    expect([$data['map']['tiles_url'], $data['features'], $data['locales']])->toBe([null, ['pets'], [['code' => 'ru', 'name' => $sent]]])
        ->and(array_keys($data['renovations']))->toBe(['rent_long', 'rent_daily', 'sale'])
        ->and([$reference->cities[0]->name, ...array_map(fn (NamedCode $code): string => $code->name, [
            $reference->cities[0]->districts[0], $reference->cities[0]->zones[0], $reference->appliances[0], $reference->renovations['rent_long'][0],
        ])])->toBe([$sent, $sent, $sent, $sent, $sent]);
})->with('hostile strings');

it('cleans the texts of the landing and gives no hostile string as its link, photo, tone or district code', function (string $sent, string $shown): void {
    Config::set(['brand.bot_username' => 'homi_fixture_bot', 'legacy.landing.media_public_url' => 'https://media.example/ls']);
    $live = LegacyFixtures::golden('landing/live');
    $pins = LegacyFixtures::golden('landing/pins-rent');
    $latest = [...$live['latest'][0], 'district' => $sent, 'tone' => $sent, 'link' => $sent];
    $pin = [...$pins['pins'][0], 'district' => $sent, 'point' => $sent, 'tone' => $sent, 'link' => $sent, 'photo' => $sent];
    $link = 'https://t.me/homi_fixture_bot?startapp=l_920001-web';

    $liveData = LandingLiveTranslator::translate([
        ...$live,
        'latest' => [$latest, [...$latest, 'district_code' => $sent]],
        'showcase' => ['rent' => ['districts' => [$sent => 4]], 'sale' => ['districts' => []]],
    ], '2026-12-14T10:00:00+00:00');
    $pinsData = LandingPinsTranslator::translate([
        ...$pins,
        'pins' => [$pin, [...$pin, 'district_code' => $sent]],
        'medians' => [[...$pins['medians'][0], 'district_code' => $sent]],
    ], 'rent', '2026-12-14T10:00:00+00:00');

    expect($liveData->latest)->toHaveCount(1)
        ->and([$liveData->latest[0]->district?->name, $liveData->latest[0]->tone, $liveData->latest[0]->link])->toBe([$shown, null, $link])
        ->and($liveData->showcaseRent)->toBe([])
        ->and($pinsData->pins)->toHaveCount(1)
        ->and([$pinsData->pins[0]->district?->name, $pinsData->pins[0]->point])->toBe([$shown, $shown])
        ->and([$pinsData->pins[0]->tone, $pinsData->pins[0]->photoUrl, $pinsData->pins[0]->link])->toBe([null, null, $link])
        ->and($pinsData->medians)->toBe([]);
})->with('hostile strings');

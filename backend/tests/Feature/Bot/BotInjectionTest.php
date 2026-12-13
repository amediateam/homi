<?php

use App\Enums\Delivery\OutboxKind;
use App\Enums\Radar\HideRuleKind;
use App\Services\Delivery\DigestComposer;
use App\Services\Delivery\OutboxItem;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\WizardReference;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\ListingCardKeyboard;
use App\Telegram\Keyboards\RadarCardKeyboard;
use App\Telegram\Keyboards\RadarListKeyboard;
use App\Telegram\Rendering\ListingCardRenderer;
use App\Telegram\Rendering\RadarCardRenderer;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Rendering\StarterListRenderer;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Bot\WizardReferenceFixture;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;

/**
 * Checks every keyboard URL and web_app URL against V13 invariants.
 *
 * @param  array<string, mixed>|null  $markup
 */
function assertInjectionKeyboard(?array $markup, string $miniAppUrl, string $context, bool $expectPostUrl = false): void
{
    $rows = is_array($markup['inline_keyboard'] ?? null) ? $markup['inline_keyboard'] : [];
    $foundUrl = false;

    foreach ($rows as $row) {
        foreach ($row as $button) {
            if (isset($button['url'])) {
                $foundUrl = true;
                Assert::assertMatchesRegularExpression(
                    '#^https://t\.me/[A-Za-z0-9_]{4,32}/\d+$#D',
                    (string) $button['url'],
                    "{$context}: unexpected button url",
                );
            }

            if (isset($button['web_app'])) {
                Assert::assertStringStartsWith(
                    $miniAppUrl,
                    (string) ($button['web_app']['url'] ?? ''),
                    "{$context}: unexpected web_app.url",
                );
            }
        }
    }

    Assert::assertSame($expectPostUrl, $foundUrl, "{$context}: unexpected presence of post url button");
}

/**
 * Flattens all button labels of an inline keyboard markup.
 *
 * @param  array<string, mixed>|null  $markup
 * @return list<string>
 */
function injectionKeyboardLabels(?array $markup): array
{
    $labels = [];

    foreach ($markup['inline_keyboard'] ?? [] as $row) {
        foreach ($row as $button) {
            $labels[] = (string) ($button['text'] ?? '');
        }
    }

    return $labels;
}

/**
 * Asserts that each plain value is properly HTML-escaped in `$html` and appears literally in visible text.
 *
 * @param  list<string>  $values
 */
function assertEscapedHtml(string $html, array $values, string $renderer): void
{
    $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML401, 'UTF-8');

    foreach ($values as $text) {
        $escaped = htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML401, 'UTF-8');
        Assert::assertStringContainsString($escaped, $html, "{$renderer}: missing escaped value");
        Assert::assertStringContainsString($text, $visible, "{$renderer}: missing literal visible text");

        if ($escaped !== $text) {
            Assert::assertStringNotContainsString($text, $html, "{$renderer}: unescaped text leaked into HTML");
        }
    }
}

/** Matches `StarterListRenderer::cut()` for expected truncated strings. */
function injectionStarterCut(string $text, int $limit): string
{
    return mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, $limit - 1)).'…';
}

it('renders corpus data literally in text, photo, withdrawn cards, starter, digest, radar card and keyboards', function (string $value): void {
    $miniAppUrl = 'https://app.homi.test/';
    config(['brand.miniapp_url' => $miniAppUrl]);

    $title = 'title '.$value;
    $district = 'district '.$value;
    $channel = $value;
    $radarTitle = 'radar '.$value;
    $summary = 'summary '.$value;
    $longQuote = str_repeat($value.' ', 20);

    $cardData = CardFixtures::data([
        'title' => $title,
        'districtName' => $district,
        'sourceChannel' => $channel,
        'summary' => $summary,
        'originalText' => $longQuote,
    ]);

    $renderer = app(ListingCardRenderer::class);
    $textCard = $renderer->renderAs($cardData, false, $radarTitle);
    $photoCard = $renderer->renderAs($cardData, true, $radarTitle);
    $withdrawnText = $renderer->renderAs($cardData->with(['withdrawn' => true]), false, $radarTitle);
    $withdrawnPhoto = $renderer->renderAs($cardData->with(['withdrawn' => true]), true, $radarTitle);

    $preview = ListingSummary::fromArray(ListingArrays::preview([
        'title' => $title,
        'district' => ['code' => 'yunusobod', 'name' => $district],
        'source_ref' => ['channel' => $channel, 'post_id' => 4812],
    ]));
    $starter = StarterListRenderer::render([$preview], 'ru')->toHtml();

    $reference = WizardReferenceFixture::bind();
    $reference->extra['tashkent'] = [['code' => 'injection_fixture', 'name' => $district]];
    $user = RadarScreens::user();
    $radar = RadarScreens::radar($user, ['districts' => ['injection_fixture']]);
    RadarScreens::rule($radar, HideRuleKind::Channel, $channel);
    $rules = $radar->hideRules()->get();
    $radarCard = RadarCardRenderer::text($radar, $rules, 'ru', WizardReference::for(SourceContext::system()))->toHtml();
    $radarCardKeyboard = RadarCardKeyboard::for($radar, $rules->count(), 'ru')->toArray();

    $otherRadar = RadarScreens::radar($user, ['price_max' => 900]);
    $second = ListingSummary::fromArray(ListingArrays::preview(['number' => 100013]));
    $third = ListingSummary::fromArray(ListingArrays::preview(['number' => 100014]));
    $now = now()->toImmutable();
    config(['delivery.digest_max_rows' => 2]);
    $items = [
        new OutboxItem(3, $user->id, $radar->id, new ListingPointer($preview->number, null, null), OutboxKind::Digest, $now, $now),
        new OutboxItem(2, $user->id, $otherRadar->id, new ListingPointer($second->number, null, null), OutboxKind::Digest, $now, $now),
        new OutboxItem(1, $user->id, $otherRadar->id, new ListingPointer($third->number, null, null), OutboxKind::Digest, $now, $now),
    ];
    $digest = app(DigestComposer::class)->compose(
        $items,
        [$preview->number => $preview, $second->number => $second, $third->number => $third],
        [$radar->id => $radarTitle],
        'ru',
        false,
    );

    expect($digest)->not->toBeNull();
    expect($withdrawnText->keyboard)->toBeNull()
        ->and($withdrawnPhoto->keyboard)->toBeNull();

    // Validate Telegram HTML and keyboard rules across every rendered output.
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => $textCard->html, 'parse_mode' => 'HTML', 'reply_markup' => $textCard->keyboard?->toArray()]), 'text card');
    Assert::assertSame([], FakeBotApi::violationsOf('sendPhoto', ['photo' => $photoCard->photo, 'caption' => $photoCard->html, 'parse_mode' => 'HTML', 'reply_markup' => $photoCard->keyboard?->toArray()]), 'photo card');
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => $withdrawnText->html, 'parse_mode' => 'HTML']), 'withdrawn text');
    Assert::assertSame([], FakeBotApi::violationsOf('sendPhoto', ['photo' => $photoCard->photo, 'caption' => $withdrawnPhoto->html, 'parse_mode' => 'HTML']), 'withdrawn photo');
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => $starter, 'parse_mode' => 'HTML']), 'starter');
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => $digest['text'], 'parse_mode' => 'HTML', 'reply_markup' => $digest['keyboard']]), 'digest');
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => $radarCard, 'parse_mode' => 'HTML', 'reply_markup' => $radarCardKeyboard]), 'radar card');

    assertInjectionKeyboard($textCard->keyboard?->toArray(), $miniAppUrl, 'text card', expectPostUrl: false);
    assertInjectionKeyboard($photoCard->keyboard?->toArray(), $miniAppUrl, 'photo card', expectPostUrl: false);
    assertInjectionKeyboard($digest['keyboard'], $miniAppUrl, 'digest', expectPostUrl: false);
    assertInjectionKeyboard($radarCardKeyboard, $miniAppUrl, 'radar card', expectPostUrl: false);

    // Every corpus value is malformed as a Telegram channel handle, so postUrl() is null and sourceRow() is omitted on cards.
    assertEscapedHtml($textCard->html, [$title, $district, $radarTitle, $summary], 'text card');
    assertEscapedHtml($photoCard->html, [$title, $district, $radarTitle], 'photo card');
    assertEscapedHtml($withdrawnText->html, [$title], 'withdrawn text');
    assertEscapedHtml($withdrawnPhoto->html, [$title], 'withdrawn photo');
    assertEscapedHtml($starter, [injectionStarterCut($title, 80), injectionStarterCut($district, 32), '@'.injectionStarterCut($channel, 32)], 'starter');
    assertEscapedHtml($digest['text'], [injectionStarterCut($title, 80), injectionStarterCut($district, 32), '@'.injectionStarterCut($channel, 32), mb_substr($radarTitle, 0, 80)], 'digest');
    assertEscapedHtml($radarCard, [$district, '@'.$channel], 'radar card');

    // Button labels carry the raw plain text, never HTML-escaped.
    $hideMarkup = ListingCardKeyboard::hideSubmenu($cardData, false)->toArray();
    $hideLabels = injectionKeyboardLabels($hideMarkup);
    assertInjectionKeyboard($hideMarkup, $miniAppUrl, 'hide submenu', expectPostUrl: false);
    Assert::assertContains('📢 Канал @'.$channel, $hideLabels, 'hide submenu channel button label must stay raw');
    Assert::assertContains('📍 Район '.$district, $hideLabels, 'hide submenu district button label must stay raw');

    $choiceMarkup = ListingCardKeyboard::radarChoice($cardData, 'hc', [$radar->id => $radarTitle])->toArray();
    $choiceLabels = injectionKeyboardLabels($choiceMarkup);
    assertInjectionKeyboard($choiceMarkup, $miniAppUrl, 'radar choice', expectPostUrl: false);
    $expectedChoice = mb_strlen($radarTitle) > 40 ? mb_substr($radarTitle, 0, 39).'…' : $radarTitle;
    Assert::assertContains($expectedChoice, $choiceLabels, 'radar choice button label must stay raw');

    $listMarkup = RadarListKeyboard::for([$radar], [$radar->id => $radarTitle], 'ru')->toArray();
    $listLabels = injectionKeyboardLabels($listMarkup);
    assertInjectionKeyboard($listMarkup, $miniAppUrl, 'radar list', expectPostUrl: false);
    Assert::assertContains('▶️ '.RadarTitle::button($radarTitle), $listLabels, 'radar list button label must stay raw');
})->with(json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Bot/injection-corpus.json'), true, flags: JSON_THROW_ON_ERROR));

it('emits a validated t.me post url button when the channel handle is valid', function (): void {
    $miniAppUrl = 'https://app.homi.test/';
    config(['brand.miniapp_url' => $miniAppUrl]);

    $card = app(ListingCardRenderer::class)->renderAs(CardFixtures::data([
        'sourceChannel' => 'kanal_test',
        'sourcePostId' => 4001,
    ]), false);

    assertInjectionKeyboard($card->keyboard?->toArray(), $miniAppUrl, 'valid handle card', expectPostUrl: true);
});

it('delivers a corpus-bearing stub listing end-to-end through conversation() with escaped caption and raw submenu labels', function (): void {
    Http::preventStrayRequests();
    CardFixtures::media();
    $miniAppUrl = 'https://app.homi.test/';
    config(['brand.miniapp_url' => $miniAppUrl]);

    $corpus = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Bot/injection-corpus.json'), true, flags: JSON_THROW_ON_ERROR);
    $titleValue = '2-комн '.$corpus['bold tag'].' '.$corpus['ampersand'];
    $districtValue = 'Район '.$corpus['closing quote tag'];
    $channelValue = $corpus['slash'];
    $summaryValue = 'Выжимка '.$corpus['long trailing ampersand'];
    $originalValue = 'Текст '.$corpus['Telegram link'].' '.$corpus['unclosed tag'];

    $fake = FakeListingSource::bind();
    $fake->details = static fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
        'number' => $number,
        'title' => $titleValue,
        'district' => ['code' => 'yunusobod', 'name' => $districtValue],
        'source_ref' => ['channel' => $channelValue, 'post_id' => 4001],
        'sources' => [['handle' => $channelValue, 'url' => 'https://t.me/'.$channelValue.'/4001']],
        'summary' => $summaryValue,
        'original' => ['text' => $originalValue, 'url' => null, 'deleted' => false],
        'photos' => ['preview' => [], 'count' => 1, 'cover' => null, 'items' => [CardFixtures::MEDIA.'/stub/'.$number.'/1.jpg']],
    ]));

    $chat = conversation()->known();
    $chat->pressData(CallbackCodec::encode('ln', CallbackCodec::toBase36(100001), 'n'));

    $sentCalls = array_values(array_filter($chat->api()->calls(), static fn (array $call): bool => in_array($call[0], ['sendPhoto', 'sendMessage'], true)));
    expect($sentCalls)->toHaveCount(1);
    [$method, $params] = $sentCalls[0];
    $sentHtml = (string) ($method === 'sendPhoto' ? ($params['caption'] ?? '') : ($params['text'] ?? ''));

    assertEscapedHtml($sentHtml, [$titleValue, $districtValue, $summaryValue], 'e2e '.$method);
    assertInjectionKeyboard($params['reply_markup'] ?? null, $miniAppUrl, 'e2e card keyboard', expectPostUrl: false);
    WizardHarness::skip($chat);

    // Open the hide submenu on the delivered card and confirm raw (unescaped) button labels.
    $offset = count($chat->api()->calls());
    $chat->pressData(CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'hs'));
    $editCalls = array_values(array_filter(array_slice($chat->api()->calls(), $offset), static fn (array $call): bool => $call[0] === 'editMessageReplyMarkup'));
    expect($editCalls)->toHaveCount(1);
    $submenuMarkup = $editCalls[0][1]['reply_markup'] ?? null;
    assertInjectionKeyboard($submenuMarkup, $miniAppUrl, 'e2e hide submenu', expectPostUrl: false);
    Assert::assertContains('📍 Район '.$districtValue, injectionKeyboardLabels($submenuMarkup), 'e2e hide submenu label must stay raw');
    WizardHarness::skip($chat);
});

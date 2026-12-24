<?php

use App\Enums\ContactRequestStatus;
use App\Enums\Delivery\OutboxKind;
use App\Enums\NoticeKind;
use App\Enums\Radar\HideRuleKind;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Services\Delivery\DigestComposer;
use App\Services\Delivery\OutboxItem;
use App\Services\Listings\ListingPointer;
use App\Services\Notices\NoticeRenderer;
use App\Services\Parsing\PiiMasker;
use App\Services\Sources\Data\CityData;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\NamedCode;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\WizardReference;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Owner\CabinetContactReply;
use App\Telegram\Keyboards\AreaKeyboard;
use App\Telegram\Keyboards\FavListKeyboard;
use App\Telegram\Keyboards\HiddenRulesKeyboard;
use App\Telegram\Keyboards\ListingCardKeyboard;
use App\Telegram\Keyboards\RadarCardKeyboard;
use App\Telegram\Keyboards\RadarListKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\ListingCardRenderer;
use App\Telegram\Rendering\ListingTitleLine;
use App\Telegram\Rendering\RadarCardRenderer;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Rendering\StarterListRenderer;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Bot\WizardReferenceFixture;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/**
 * Checks every keyboard URL and web_app URL against V13 + W8 invariants.
 *
 * @param  array<string, mixed>|null  $markup
 */
function assertInjectionKeyboard(
    ?array $markup,
    string $miniAppUrl,
    string $context,
    bool $expectUrl = false,
    bool $expectWebApp = false,
    string $botUsername = 'homi_test_bot',
): void {
    $rows = is_array($markup['inline_keyboard'] ?? null) ? $markup['inline_keyboard'] : [];
    $foundUrl = false;
    $foundWebApp = false;
    $urlPattern = '#^https://t\.me/(?:[A-Za-z][A-Za-z0-9_]{3,31}/\d+|'.preg_quote($botUsername, '#').'\?startapp=[A-Za-z0-9_-]{1,64})$#D';

    foreach ($rows as $row) {
        foreach ($row as $button) {
            if (isset($button['url'])) {
                $foundUrl = true;
                Assert::assertMatchesRegularExpression(
                    $urlPattern,
                    (string) $button['url'],
                    "{$context}: unexpected button url",
                );
            }

            if (isset($button['web_app'])) {
                $foundWebApp = true;
                Assert::assertStringStartsWith(
                    $miniAppUrl,
                    (string) ($button['web_app']['url'] ?? ''),
                    "{$context}: unexpected web_app.url",
                );
            }
        }
    }

    Assert::assertSame($expectUrl, $foundUrl, "{$context}: unexpected presence of url button");
    Assert::assertSame($expectWebApp, $foundWebApp, "{$context}: unexpected presence of web_app button");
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
 * Asserts that no real HTML tag in `$html` carries a `tg:` href attribute (W7).
 * Escaped literal text such as `&lt;a href="tg://x"&gt;` is not an HTML tag (Html::escape uses ENT_NOQUOTES).
 */
function assertNoTgHref(string $html, string $renderer): void
{
    preg_match_all('/<[^>]+>/', $html, $tags);

    foreach ($tags[0] as $tag) {
        Assert::assertDoesNotMatchRegularExpression(
            '/\bhref\s*=\s*["\']?tg:/i',
            $tag,
            "{$renderer}: rendered HTML tag contains a tg: href: {$tag}",
        );
    }
}

/**
 * Asserts that each plain value is properly HTML-escaped in `$html` and appears literally in visible text.
 *
 * @param  list<string>  $values
 */
function assertEscapedHtml(string $html, array $values, string $renderer): void
{
    assertNoTgHref($html, $renderer);
    $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML401, 'UTF-8');

    foreach ($values as $text) {
        $escaped = Html::escape($text);
        Assert::assertStringContainsString($escaped, $html, "{$renderer}: missing escaped value");
        Assert::assertStringContainsString($text, $visible, "{$renderer}: missing literal visible text");

        if ($escaped !== $text) {
            Assert::assertStringNotContainsString($text, $html, "{$renderer}: unescaped text leaked into HTML");
        }
    }
}

/** Matches `StarterListRenderer::cut()` for expected truncated strings: the limit counts UTF-16 code units. */
function injectionStarterCut(string $text, int $limit): string
{
    $units = static fn (string $part): int => intdiv(strlen(mb_convert_encoding($part, 'UTF-16LE', 'UTF-8')), 2);

    if ($units($text) <= $limit) {
        return $text;
    }

    $kept = mb_strlen($text);

    while ($units(mb_substr($text, 0, $kept)) > $limit - 1) {
        $kept--;
    }

    return rtrim(mb_substr($text, 0, $kept)).'…';
}

it('renders corpus data literally in text, photo, withdrawn cards, starter, digest, radar card and keyboards', function (string $value): void {
    $miniAppUrl = 'https://app.homi.test/';
    $botUsername = 'homi_test_bot';
    config([
        'brand.miniapp_url' => $miniAppUrl,
        'brand.bot_username' => $botUsername,
    ]);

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
    $seeker = RadarScreens::user('B');
    $radar = RadarScreens::radar($user, ['districts' => ['injection_fixture']]);
    /** A stored hide rule's target is at most 96 characters (`radar_hide_rules.target`), so the rule keeps that much. */
    $ruleChannel = mb_substr($channel, 0, 96);
    RadarScreens::rule($radar, HideRuleKind::Channel, $ruleChannel);
    RadarScreens::rule($radar, HideRuleKind::District, 'injection_fixture');
    $rules = $radar->hideRules()->orderBy('id')->get();
    $wizardRef = WizardReference::for(SourceContext::system());
    $radarCard = RadarCardRenderer::text($radar, $rules, 'ru', $wizardRef)->toHtml();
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

    // Non-vacuous web_app checks on cards and truncated digest (W8).
    assertInjectionKeyboard($textCard->keyboard?->toArray(), $miniAppUrl, 'text card', expectUrl: false, expectWebApp: true, botUsername: $botUsername);
    assertInjectionKeyboard($photoCard->keyboard?->toArray(), $miniAppUrl, 'photo card', expectUrl: false, expectWebApp: true, botUsername: $botUsername);
    assertInjectionKeyboard($digest['keyboard'], $miniAppUrl, 'digest', expectUrl: false, expectWebApp: true, botUsername: $botUsername);
    assertInjectionKeyboard($radarCardKeyboard, $miniAppUrl, 'radar card', expectUrl: false, expectWebApp: false, botUsername: $botUsername);

    // Every corpus value is malformed as a Telegram channel handle, so postUrl() is null and sourceRow() is omitted on cards.
    // W7: escaped originalText (`$longQuote`) is asserted in the text card and no rendered HTML carries a tg: anchor tag.
    assertEscapedHtml($textCard->html, [$title, $district, $radarTitle, $summary, $longQuote], 'text card');
    assertEscapedHtml($photoCard->html, [$title, $district, $radarTitle], 'photo card');
    assertEscapedHtml($withdrawnText->html, [$title], 'withdrawn text');
    assertEscapedHtml($withdrawnPhoto->html, [$title], 'withdrawn photo');
    assertEscapedHtml($starter, [injectionStarterCut($title, 80), injectionStarterCut($district, 32), '@'.injectionStarterCut($channel, 32)], 'starter');
    assertEscapedHtml($digest['text'], [injectionStarterCut($title, 80), injectionStarterCut($district, 32), '@'.injectionStarterCut($channel, 32), mb_substr($radarTitle, 0, 80)], 'digest');
    assertEscapedHtml($radarCard, [$district, '@'.$ruleChannel], 'radar card');

    // Button labels carry the raw plain text, never HTML-escaped.
    $hideMarkup = ListingCardKeyboard::hideSubmenu($cardData, false)->toArray();
    $hideLabels = injectionKeyboardLabels($hideMarkup);
    assertInjectionKeyboard($hideMarkup, $miniAppUrl, 'hide submenu', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    Assert::assertContains('📢 Канал @'.$channel, $hideLabels, 'hide submenu channel button label must stay raw');
    Assert::assertContains('📍 Район '.$district, $hideLabels, 'hide submenu district button label must stay raw');

    $choiceMarkup = ListingCardKeyboard::radarChoice($cardData, 'hc', [$radar->id => $radarTitle])->toArray();
    $choiceLabels = injectionKeyboardLabels($choiceMarkup);
    assertInjectionKeyboard($choiceMarkup, $miniAppUrl, 'radar choice', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    $expectedChoice = mb_strlen($radarTitle) > 40 ? mb_substr($radarTitle, 0, 39).'…' : $radarTitle;
    Assert::assertContains($expectedChoice, $choiceLabels, 'radar choice button label must stay raw');

    $listMarkup = RadarListKeyboard::for([$radar], [$radar->id => $radarTitle], 'ru')->toArray();
    $listLabels = injectionKeyboardLabels($listMarkup);
    assertInjectionKeyboard($listMarkup, $miniAppUrl, 'radar list', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    Assert::assertContains('▶️ '.RadarTitle::button($radarTitle), $listLabels, 'radar list button label must stay raw');

    // W8: HiddenRulesKeyboard with corpus channel and district rules.
    $ruleNames = [];

    foreach ($rules as $rule) {
        $ruleNames[(int) $rule->id] = RadarCardRenderer::ruleName($radar, $rule, 'ru', $wizardRef);
    }

    $hiddenRulesMarkup = HiddenRulesKeyboard::for($radar, $ruleNames, 'ru')->toArray();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => 'x', 'reply_markup' => $hiddenRulesMarkup]), 'hidden rules keyboard');
    assertInjectionKeyboard($hiddenRulesMarkup, $miniAppUrl, 'hidden rules keyboard', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    $hiddenRulesLabels = injectionKeyboardLabels($hiddenRulesMarkup);
    Assert::assertContains(BotText::plain('subs.buttons.remove_rule', ['rule' => '@'.$ruleChannel], 'ru'), $hiddenRulesLabels, 'hidden rules channel label must stay raw');
    Assert::assertContains(BotText::plain('subs.buttons.remove_rule', ['rule' => $district], 'ru'), $hiddenRulesLabels, 'hidden rules district label must stay raw');

    // W8: FavListKeyboard with corpus title and district.
    $favMarkup = FavListKeyboard::for([$preview], 1, 1, false, 'ru')->toArray();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => 'x', 'reply_markup' => $favMarkup]), 'fav list keyboard');
    assertInjectionKeyboard($favMarkup, $miniAppUrl, 'fav list keyboard', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    $rawFavLabel = '1. '.ListingTitleLine::plain($preview);
    $expectedFavLabel = mb_strlen($rawFavLabel) > FavListKeyboard::LABEL_LIMIT
        ? rtrim(mb_substr($rawFavLabel, 0, FavListKeyboard::LABEL_LIMIT - 1)).'…'
        : $rawFavLabel;
    Assert::assertContains($expectedFavLabel, injectionKeyboardLabels($favMarkup), 'fav list button label must stay raw');

    // W8: AreaKeyboard with corpus city and district names.
    $areaCityName = 'city '.$value;
    $areaDistrict = new NamedCode('injection_fixture', $district);
    $areaCity = new CityData('custom_city', $areaCityName, new GeoPoint(41.3, 69.2), 12, false, false, false, [$areaDistrict], []);
    $areaMarkup = AreaKeyboard::for(
        [$areaCity],
        $areaCity,
        [$areaDistrict],
        [],
        [],
        false,
        'ru',
        static fn (string $op, ?string $arg): string => CallbackCodec::encode('wz', 'abc123', $op, ...($arg === null ? [] : [$arg])),
    )->toArray();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => 'x', 'reply_markup' => $areaMarkup]), 'area keyboard');
    assertInjectionKeyboard($areaMarkup, $miniAppUrl, 'area keyboard', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    $areaLabels = injectionKeyboardLabels($areaMarkup);
    Assert::assertContains('✅ '.$areaCityName, $areaLabels, 'area keyboard city label must stay raw');
    Assert::assertContains($district, $areaLabels, 'area keyboard district label must stay raw');
    Assert::assertContains('✅ '.AreaKeyboard::wholeCity($areaCity, 'ru'), $areaLabels, 'area keyboard whole city label must stay raw');

    // W8: NoticeRenderer keyboards (owner new request, seeker given with web_app, seeker expired with startapp URL).
    $ownerListing = OwnerListing::factory()->for($user)->active()->create([
        'city' => 'tashkent',
        'district_code' => 'injection_fixture',
    ]);
    $noticeRenderer = app(NoticeRenderer::class);

    /** `contact_requests.move_in` holds at most 32 characters, so a stored value keeps that much. */
    $moveIn = mb_substr('move '.$value, 0, 32);
    $newRequest = ContactRequest::factory()->on($ownerListing)->create([
        'seeker_id' => $seeker->id,
        'move_in' => $moveIn,
        'message' => 'msg '.$value,
    ])->refresh()->load('ownerListing');
    $newNotice = $noticeRenderer->forSend(NoticeKind::RequestNew, $newRequest, '1', $user);
    expect($newNotice)->not->toBeNull();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', $newNotice), 'notice request new');
    assertInjectionKeyboard($newNotice['reply_markup'] ?? null, $miniAppUrl, 'notice request new', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    assertEscapedHtml((string) $newNotice['text'], [$district, PiiMasker::forReader($moveIn), PiiMasker::forReader('msg '.$value)], 'notice request new'); // the seeker's words: links hidden
    Assert::assertStringNotContainsString('tg://', str_replace(Html::escape($district), '', (string) $newNotice['text']), 'notice request new: a link in the seeker\'s words');

    $givenSeeker = RadarScreens::user('C');
    $givenRequest = ContactRequest::factory()->on($ownerListing)->status(ContactRequestStatus::Given)->create([
        'seeker_id' => $givenSeeker->id,
        'answered_at' => now(),
    ])->refresh()->load('ownerListing');
    $givenNotice = $noticeRenderer->forSend(NoticeKind::RequestGiven, $givenRequest, (string) NoticeRenderer::givenOccasion($givenRequest), $givenSeeker);
    expect($givenNotice)->not->toBeNull();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', $givenNotice), 'notice request given');
    assertInjectionKeyboard($givenNotice['reply_markup'] ?? null, $miniAppUrl, 'notice request given', expectUrl: false, expectWebApp: true, botUsername: $botUsername);
    assertEscapedHtml((string) $givenNotice['text'], [$district], 'notice request given');

    $expiredSeeker = RadarScreens::user('D');
    $expiredRequest = ContactRequest::factory()->on($ownerListing)->status(ContactRequestStatus::Expired)->create([
        'seeker_id' => $expiredSeeker->id,
    ])->refresh()->load('ownerListing');
    $expiredNotice = $noticeRenderer->forSend(NoticeKind::RequestExpired, $expiredRequest, '1', $expiredSeeker);
    expect($expiredNotice)->not->toBeNull();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', $expiredNotice), 'notice request expired');
    assertInjectionKeyboard($expiredNotice['reply_markup'] ?? null, $miniAppUrl, 'notice request expired', expectUrl: true, expectWebApp: false, botUsername: $botUsername);
    assertEscapedHtml((string) $expiredNotice['text'], [$district], 'notice request expired');

    // W8: CabinetContactReply keyboards (valid startapp URL, corpus listing_id rejected, windowClosed web_app).
    $ctx = new BotContext(
        $user,
        'ru',
        (int) $user->telegram_user_id,
        1,
        1,
        null,
        IncomingUpdate::fromArray((new UpdateFactory)->command('/start'), $botUsername),
        app(TelegramBot::class),
    );
    $cabinetReply = app(CabinetContactReply::class);

    $returnReplies = $cabinetReply->for($ctx, ['listing_id' => $ownerListing->id, 'result' => 'set']);
    expect($returnReplies)->toHaveCount(1);
    $returnMarkup = $returnReplies[0]->keyboard?->toArray();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => (string) $returnReplies[0]->text, 'parse_mode' => 'HTML', 'reply_markup' => $returnMarkup]), 'cabinet contact return');
    assertInjectionKeyboard($returnMarkup, $miniAppUrl, 'cabinet contact return', expectUrl: true, expectWebApp: false, botUsername: $botUsername);
    assertNoTgHref((string) $returnReplies[0]->text, 'cabinet contact return');

    $malformedCabinetReplies = $cabinetReply->for($ctx, ['listing_id' => $value, 'result' => 'set']);
    expect($malformedCabinetReplies)->toHaveCount(1);
    $malformedCabinetMarkup = $malformedCabinetReplies[0]->keyboard?->toArray();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => (string) $malformedCabinetReplies[0]->text, 'parse_mode' => 'HTML', 'reply_markup' => $malformedCabinetMarkup]), 'cabinet contact corpus listing_id');
    assertInjectionKeyboard($malformedCabinetMarkup, $miniAppUrl, 'cabinet contact corpus listing_id', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    assertNoTgHref((string) $malformedCabinetReplies[0]->text, 'cabinet contact corpus listing_id');

    $closedReplies = $cabinetReply->windowClosed($ctx);
    expect($closedReplies)->toHaveCount(2);
    $closedMarkup = $closedReplies[1]->keyboard?->toArray();
    Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => (string) $closedReplies[1]->text, 'parse_mode' => 'HTML', 'reply_markup' => $closedMarkup]), 'cabinet contact windowClosed');
    assertInjectionKeyboard($closedMarkup, $miniAppUrl, 'cabinet contact windowClosed', expectUrl: false, expectWebApp: true, botUsername: $botUsername);
    assertNoTgHref((string) $closedReplies[1]->text, 'cabinet contact windowClosed');
})->with(json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Bot/injection-corpus.json'), true, flags: JSON_THROW_ON_ERROR));

it('emits a validated t.me post url button when the channel handle is valid', function (): void {
    $miniAppUrl = 'https://app.homi.test/';
    $botUsername = 'homi_test_bot';
    config([
        'brand.miniapp_url' => $miniAppUrl,
        'brand.bot_username' => $botUsername,
    ]);

    $card = app(ListingCardRenderer::class)->renderAs(CardFixtures::data([
        'sourceChannel' => 'kanal_test',
        'sourcePostId' => 4001,
    ]), false);

    assertInjectionKeyboard($card->keyboard?->toArray(), $miniAppUrl, 'valid handle card', expectUrl: true, expectWebApp: true, botUsername: $botUsername);
});

it('delivers a corpus-bearing stub listing end-to-end through conversation() with escaped caption, text quote and raw submenu labels', function (): void {
    Http::preventStrayRequests();
    CardFixtures::media();
    $miniAppUrl = 'https://app.homi.test/';
    $botUsername = 'homi_test_bot';
    config([
        'brand.miniapp_url' => $miniAppUrl,
        'brand.bot_username' => $botUsername,
    ]);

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
        'photos' => $number === 100001
            ? ['preview' => [], 'count' => 1, 'cover' => null, 'items' => [CardFixtures::MEDIA.'/stub/'.$number.'/1.jpg']]
            : ['preview' => [], 'count' => 0, 'cover' => null, 'items' => []],
    ]));

    $chat = conversation()->known();
    $chat->pressData(CallbackCodec::encode('ln', CallbackCodec::toBase36(100001), 'n'));

    $sentCalls = array_values(array_filter($chat->api()->calls(), static fn (array $call): bool => in_array($call[0], ['sendPhoto', 'sendMessage'], true)));
    expect($sentCalls)->toHaveCount(1);
    [$method, $params] = $sentCalls[0];
    expect($method)->toBe('sendPhoto');
    $sentHtml = (string) ($params['caption'] ?? '');

    assertEscapedHtml($sentHtml, [$titleValue, $districtValue, $summaryValue, $originalValue], 'e2e '.$method);
    assertInjectionKeyboard($params['reply_markup'] ?? null, $miniAppUrl, 'e2e card keyboard', expectUrl: false, expectWebApp: true, botUsername: $botUsername);
    WizardHarness::skip($chat);

    // Open the hide submenu on the delivered card and confirm raw (unescaped) button labels.
    $offset = count($chat->api()->calls());
    $chat->pressData(CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'hs'));
    $editCalls = array_values(array_filter(array_slice($chat->api()->calls(), $offset), static fn (array $call): bool => $call[0] === 'editMessageReplyMarkup'));
    expect($editCalls)->toHaveCount(1);
    $submenuMarkup = $editCalls[0][1]['reply_markup'] ?? null;
    assertInjectionKeyboard($submenuMarkup, $miniAppUrl, 'e2e hide submenu', expectUrl: false, expectWebApp: false, botUsername: $botUsername);
    Assert::assertContains('📍 Район '.$districtValue, injectionKeyboardLabels($submenuMarkup), 'e2e hide submenu label must stay raw');
    WizardHarness::skip($chat);

    // Deliver a photo-less stub listing end-to-end as text and assert the escaped originalText quote (W7).
    $textOffset = count($chat->api()->calls());
    $chat->pressData(CallbackCodec::encode('ln', CallbackCodec::toBase36(100002), 'n'));
    $textCalls = array_values(array_filter(array_slice($chat->api()->calls(), $textOffset), static fn (array $call): bool => $call[0] === 'sendMessage'));
    expect($textCalls)->toHaveCount(1);
    $sentTextHtml = (string) ($textCalls[0][1]['text'] ?? '');
    assertEscapedHtml($sentTextHtml, [$titleValue, $districtValue, $summaryValue, $originalValue], 'e2e sendMessage');
    assertInjectionKeyboard($textCalls[0][1]['reply_markup'] ?? null, $miniAppUrl, 'e2e text card keyboard', expectUrl: false, expectWebApp: true, botUsername: $botUsername);
    WizardHarness::skip($chat);
});

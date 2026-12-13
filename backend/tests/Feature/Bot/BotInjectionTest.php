<?php

use App\Enums\Delivery\OutboxKind;
use App\Enums\Radar\HideRuleKind;
use App\Services\Delivery\DigestComposer;
use App\Services\Delivery\OutboxItem;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\WizardReference;
use App\Telegram\Rendering\ListingCardRenderer;
use App\Telegram\Rendering\RadarCardRenderer;
use App\Telegram\Rendering\StarterListRenderer;
use PHPUnit\Framework\Assert;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardReferenceFixture;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;

it('renders corpus data literally in the listing card, starter, digest and radar card', function (string $value): void {
    $title = 'title '.$value;
    $district = 'district '.$value;
    $channel = 'channel_'.$value;
    $radarTitle = 'radar '.$value;

    $card = app(ListingCardRenderer::class)->renderAs(CardFixtures::data([
        'title' => $title, 'districtName' => $district, 'sourceChannel' => $channel,
    ]), false, $radarTitle);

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
    $radarCard = RadarCardRenderer::text($radar, $radar->hideRules()->get(), 'ru', WizardReference::for(SourceContext::system()))->toHtml();

    $otherRadar = RadarScreens::radar($user, ['price_max' => 900]);
    $second = ListingSummary::fromArray(ListingArrays::preview(['number' => 100013]));
    $now = now()->toImmutable();
    $items = [
        new OutboxItem(1, $user->id, $radar->id, new ListingPointer($preview->number, null, null), OutboxKind::Digest, $now, $now),
        new OutboxItem(2, $user->id, $otherRadar->id, new ListingPointer($second->number, null, null), OutboxKind::Digest, $now, $now),
    ];
    $digest = app(DigestComposer::class)->compose($items, [$preview->number => $preview, $second->number => $second], [$radar->id => $radarTitle], 'ru', false);

    expect($digest)->not->toBeNull();
    foreach ([
        'card' => [$card->html, [$title, $district, '@'.$channel, $radarTitle]],
        'starter' => [$starter, [$title, $district, '@'.$channel]],
        'digest' => [$digest['text'], [$title, $district, '@'.$channel, $radarTitle]],
        'radar card' => [$radarCard, [$district, '@'.$channel]],
    ] as $renderer => [$html, $values]) {
        Assert::assertSame([], FakeBotApi::violationsOf('sendMessage', ['text' => $html, 'parse_mode' => 'HTML']), $renderer);
        $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML401, 'UTF-8');

        foreach ($values as $text) {
            Assert::assertStringContainsString(htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML401, 'UTF-8'), $html, $renderer);
            Assert::assertStringContainsString($text, $visible, $renderer);
            Assert::assertStringNotContainsString($text, $html, $renderer);
        }
    }
})->with(json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/Bot/injection-corpus.json'), true, flags: JSON_THROW_ON_ERROR));

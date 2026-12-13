<?php

use App\Enums\Deal;
use App\Enums\SourceDriver;
use App\Enums\Telegram\DepositState;
use App\Services\Delivery\CardPhotoSource;
use App\Services\Sources\Data\ListingSourceLink;
use App\Services\Sources\Data\PriceInfo;
use App\Telegram\Rendering\BotFormat;
use App\Telegram\Rendering\CardMessage;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\ListingCardRenderer;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-53 step 4: the card body (TXT-BOT-044, rows of `tb:619–634`) in its three variants. The fixture is the audit's
 * card: published yesterday at 20:34 Tashkent, its post quoting a number masked by the source.
 */

beforeEach(function (): void {
    $this->travelTo(now()->parse('2026-12-05 16:40:00', 'UTC'));
    config(['filesystems.disks.public.url' => 'https://cdn.homi.test', 'media.public_url' => 'https://cdn.homi.test']);
});

function renderCard(array $with = [], ?string $heading = null): CardMessage
{
    return app(ListingCardRenderer::class)->render(CardFixtures::data($with), $heading);
}

it('renders the audit card in Russian, row by row', function (): void {
    $card = renderCard();

    expect($card->isPhoto)->toBeTrue()
        ->and($card->photo)->toBe(CardFixtures::data()->photos[0])
        ->and($card->html)->toBe(implode("\n", [
            '🏠 <b>2-комн. квартира</b> · аренда',
            '💰 <b>$500</b>/мес',
            '📊 на 20% ниже обычного у 12 ближайших в обычных домах (до ~0,3 км, ~$625/мес)',
            '',
            '📍 Юнусабад · ЖК / ориентир',
            '🚇 станция метро · ~7 км до центра',
            '',
            '🏢 30 м² · 7/9 этаж',
            '🛠 евроремонт',
            '🔐 депозит',
            '📝 Из объявления: краткая выжимка',
            '',
            '<i>🔗 <a href="https://t.me/kanal_test/4001">@kanal_test</a> · 🕐 20:34, 1 дн. назад</i>',
            '<blockquote expandable>Сдаётся квартира. Звоните: +998 ** *** ** 67</blockquote>',
        ]))
        ->and(FakeBotApi::violationsOf('sendPhoto', ['caption' => $card->html, 'parse_mode' => 'HTML']))->toBe([]);
});

it('shows the masked number of the post and no digit run of the real one', function (): void {
    $html = renderCard()->html;

    expect($html)->toContain(CardFixtures::MASKED)
        ->and(preg_match('/\d{7,}/', $html))->toBe(0)
        ->and($html)->not->toContain(substr(CardFixtures::RAW_DIGITS, 0, 7));
});

it('leaves out a row whose value is missing, never an empty row', function (): void {
    $html = renderCard(['market' => null, 'metroName' => null, 'summary' => null, 'originalText' => null, 'renovation' => null, 'deposit' => DepositState::Unknown])->html;

    expect($html)->toBe(implode("\n", [
        '🏠 <b>2-комн. квартира</b> · аренда',
        '💰 <b>$500</b>/мес',
        '',
        '📍 Юнусабад · ЖК / ориентир · ~7 км до центра',
        '',
        '🏢 30 м² · 7/9 этаж',
        '',
        '<i>🔗 <a href="https://t.me/kanal_test/4001">@kanal_test</a> · 🕐 20:34, 1 дн. назад</i>',
    ]));
});

it('prints the deposit tri-state with its own icon and never the family icon', function (DepositState $state, ?string $row): void {
    $html = renderCard(['deposit' => $state])->html;

    expect($html)->not->toContain('👨‍👩‍👧')->and($html)->not->toContain('👨');

    $row === null ? expect($html)->not->toContain('🔐') : expect($html)->toContain("\n{$row}\n");
})->with([
    'required' => [DepositState::Required, '🔐 депозит'],
    'not required' => [DepositState::NotRequired, '🔐 без депозита'],
    'unknown' => [DepositState::Unknown, null],
]);

it('counts the other channels of a merged listing', function (): void {
    $sources = [new ListingSourceLink('kanal_test', 'https://t.me/kanal_test/4001'), new ListingSourceLink('b', 'https://t.me/b/1'), new ListingSourceLink('c', 'https://t.me/c/2')];

    expect(renderCard(['sources' => $sources, 'duplicates' => 2])->html)
        ->toContain('<i>🔗 <a href="https://t.me/kanal_test/4001">@kanal_test</a> · ещё 2 · 🕐 20:34, 1 дн. назад</i>');
});

it('composes the market line from the comparison', function (array $market, ?string $line): void {
    $html = renderCard(['market' => CardFixtures::market($market)])->html;

    $line === null ? expect($html)->not->toContain('📊') : expect($html)->toContain("\n{$line}\n");
})->with([
    'near, at the level' => [['own' => 630.0], '📊 на уровне обычного (Юнусабад, ~$625/мес)'],
    'district, below' => [['scope' => 'district', 'own' => 500.0, 'value' => 640.0], '📊 на 22% ниже обычного (Юнусабад, ~$640/мес)'],
    'near, above' => [['own' => 800.0], '📊 на 28% выше обычного у 12 ближайших в обычных домах (до ~0,3 км, ~$625/мес)'],
    'per m², at the level' => [['metric' => 'm2', 'scope' => 'district', 'value' => 11.0, 'own' => 11.2, 'district' => 'Чиланзар'], '📊 на уровне обычного (Чиланзар, ~$11/м²/мес)'],
    'per m², below' => [['metric' => 'm2', 'scope' => 'district', 'value' => 11.0, 'own' => 8.0], '📊 на 27% ниже обычного (Юнусабад, ~$11/м²/мес)'],
    'per m², above' => [['metric' => 'm2', 'scope' => 'district', 'value' => 11.0, 'own' => 14.0], '📊 на 27% выше обычного (Юнусабад, ~$11/м²/мес)'],
    'per m², near, below' => [['metric' => 'm2', 'value' => 11.0, 'own' => 8.0], '📊 на 27% ниже обычного у 12 ближайших в обычных домах (до ~0,3 км, ~$11/м²/мес)'],
    'per m², own from price_per_m2' => [['metric' => 'm2', 'scope' => 'district', 'value' => 11.0, 'own' => null, 'pricePerM2' => 8.0], '📊 на 27% ниже обычного (Юнусабад, ~$11/м²/мес)'],
    'per m², no own value' => [['metric' => 'm2', 'scope' => 'district', 'value' => 11.0, 'own' => null, 'pricePerM2' => null], null],
    'month, own from price_usd' => [['own' => null, 'priceUsd' => 800], '📊 на 28% выше обычного у 12 ближайших в обычных домах (до ~0,3 км, ~$625/мес)'],
]);

it('compares a sale per m² only, without the month', function (array $market, ?string $line): void {
    $html = renderCard(['deal' => Deal::Sale, 'price' => new PriceInfo('$85 000', null, null, [], 85000, null), 'market' => CardFixtures::market($market)])->html;
    $line = $line === null ? null : str_replace('{1150}', BotFormat::money(1150, 'ru'), $line);

    $line === null ? expect($html)->not->toContain('📊') : expect($html)->toContain("\n{$line}\n");
})->with([
    'near, below' => [['metric' => 'm2', 'value' => 1150.0, 'own' => null, 'pricePerM2' => 950.0, 'n' => 15, 'radiusKm' => 0.7], '📊 на 17% ниже обычного у 15 ближайших в обычных домах (до ~0,7 км, ~{1150}/м²)'],
    'district, above' => [['metric' => 'm2', 'scope' => 'district', 'value' => 1150.0, 'own' => 1400.0], '📊 на 22% выше обычного (Юнусабад, ~{1150}/м²)'],
    'district, at the level' => [['metric' => 'm2', 'scope' => 'district', 'value' => 1150.0, 'own' => 1200.0], '📊 на уровне обычного (Юнусабад, ~{1150}/м²)'],
    'a monthly comparison' => [['metric' => 'month'], null],
]);

it('shows no market line for daily rent', function (): void {
    expect(renderCard(['deal' => Deal::RentDaily, 'price' => new PriceInfo('$45', '/сутки', null, [], 45, null), 'market' => CardFixtures::market(['metric' => 'm2', 'value' => 11.0, 'own' => 8.0])])->html)
        ->not->toContain('📊');
});

it('keeps the source row with its channel link when the publication time is unknown', function (int $duplicates, string $row): void {
    expect(renderCard(['publishedAt' => null, 'duplicates' => $duplicates])->html)->toContain("\n<i>{$row}</i>\n");
})->with([
    'one source' => [0, '🔗 <a href="https://t.me/kanal_test/4001">@kanal_test</a>'],
    'with duplicates' => [2, '🔗 <a href="https://t.me/kanal_test/4001">@kanal_test</a> · ещё 2'],
]);

it('shows no market line for a sale and the price of other deals without the month', function (): void {
    $html = renderCard(['deal' => Deal::Sale, 'price' => new PriceInfo('$85 000', null, null, [], 85000, null)])->html;

    expect($html)->toStartWith("🏠 <b>2-комн. квартира</b> · продажа\n💰 <b>\$85 000</b>\n\n📍")
        ->and(renderCard(['deal' => Deal::RentDaily, 'price' => new PriceInfo('$45', '/сутки', null, [], 45, null)])->html)
        ->toStartWith("🏠 <b>2-комн. квартира</b> · посуточно\n💰 <b>\$45/сутки</b>\n\n📍");
});

it('writes the labels and numbers of English and Uzbek', function (): void {
    $en = renderCard(['locale' => 'en', 'area' => 1234.0])->html;
    $uz = renderCard(['locale' => 'uz'])->html;

    expect($en)->toContain('🏠 <b>2-комн. квартира</b> · rent')
        ->and($en)->toContain('💰 <b>$500</b>/month')
        ->and($en)->toContain('(within ~0.3 km, ~$625/month)')
        ->and($en)->toContain('🏢 1,234 m² · floor 7/9')
        ->and($en)->toContain('🔐 deposit')
        ->and($en)->toContain('· 🕐 20:34, 1 d ago</i>')
        ->and($uz)->toContain('· ijara')
        ->and($uz)->toContain('(~0,3 km gacha, ~$625/oy)')
        ->and($uz)->toContain('🏢 30 m² · 7/9 qavat');
});

it('escapes every value of the listing', function (): void {
    $card = renderCard(['title' => '<b>x</b> & </blockquote>', 'place' => '<i>y</i>', 'originalText' => '</blockquote><a href="https://evil.test">z</a>', 'summary' => 'a < b']);

    expect($card->html)->toContain('🏠 <b>&lt;b&gt;x&lt;/b&gt; &amp; &lt;/blockquote&gt;</b> · аренда')
        ->and($card->html)->toContain('📍 Юнусабад · &lt;i&gt;y&lt;/i&gt;')
        ->and($card->html)->toContain('<blockquote expandable>&lt;/blockquote&gt;&lt;a href="https://evil.test"&gt;z&lt;/a&gt;</blockquote>')
        ->and($card->html)->toContain('📝 Из объявления: a &lt; b')
        ->and(FakeBotApi::violationsOf('sendPhoto', ['caption' => $card->html, 'parse_mode' => 'HTML']))->toBe([]);
});

it('starts a stub card with the demo marker and a legacy one without it', function (): void {
    expect(renderCard(['metaSource' => SourceDriver::Stub])->html)->toStartWith("🧪 Демо-данные\n🏠 ")
        ->and(renderCard(['metaSource' => SourceDriver::Native])->html)->toStartWith('🏠 ')
        ->and(renderCard()->html)->toStartWith('🏠 ');
});

it('puts the heading and the rented line before the title', function (): void {
    expect(renderCard(['metaSource' => SourceDriver::Stub, 'rentedByViewer' => true], '📡 Радар: <x>')->html)
        ->toStartWith("🧪 Демо-данные\n📡 Радар: &lt;x&gt;\n🚫 Сдано — по вашей отметке (для других снимем, когда подтвердят)\n🏠 ");
});

it('renders a withdrawn listing as its title and the withdrawn line, without a keyboard', function (): void {
    $card = renderCard(['withdrawn' => true, 'rentedByViewer' => true]);

    expect($card->html)->toBe("🏠 <b>2-комн. квартира</b> · аренда\n🚫 Объявление снято")
        ->and($card->isPhoto)->toBeFalse()
        ->and($card->keyboard)->toBeNull();
});

it('starts a withdrawn stub card with the demo marker', function (): void {
    expect(renderCard(['withdrawn' => true, 'metaSource' => SourceDriver::Stub])->html)->toBe("🧪 Демо-данные\n🏠 <b>2-комн. квартира</b> · аренда\n🚫 Объявление снято");
});

it('sends a text card without photos, or once the photos are gone', function (): void {
    expect(renderCard(['photos' => []])->isPhoto)->toBeFalse()
        ->and(renderCard(['photos' => []])->photo)->toBeNull();

    CardPhotoSource::markPhotosGone(100001);

    expect(renderCard()->isPhoto)->toBeFalse();
});

it('keeps a long post within the caption limit, and a text card within the text limit', function (): void {
    $long = str_repeat('Сдаётся квартира & <рядом> метро. ', 160);

    expect(Html::visibleLength(renderCard(['originalText' => $long])->html))->toBeLessThanOrEqual(Html::CAPTION_LIMIT)
        ->and(Html::visibleLength(renderCard(['originalText' => $long, 'photos' => []])->html))->toBeLessThanOrEqual(Html::TEXT_LIMIT)
        ->and(Html::visibleLength(renderCard(['originalText' => $long, 'photos' => []])->html))->toBeGreaterThan(Html::CAPTION_LIMIT);
});

it('reads the market of the audit only for monthly rent', function (): void {
    expect(renderCard(['market' => CardFixtures::market(['radiusKm' => null])])->html)
        ->toContain("\n📊 на 20% ниже обычного (Юнусабад, ~\$625/мес)\n");
});

<?php

use App\Enums\Tenant;
use App\Models\User;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\WizardReference;
use App\Telegram\Rendering\RadarSummaryRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Bot\WizardReferenceFixture;
use Tests\TestCase;

/*
 * WP-54 step 10, unit test 4: the summary rows of the review, the saved message and WP-55's radar card (`04` §3.7,
 * BR-BOT-039): `🏠`, `📍`, `💰`, `👤`, `👥` and the pets row; no `👥` and no pets row for "any"; the line for filters the
 * wizard cannot show (a radar of the Mini App, Q-BOT-026); names of the reference escaped as HTML.
 */

uses(TestCase::class, RefreshDatabase::class);

/** @param  array<string, mixed>  $raw */
function summaryRows(array $raw, string $locale = 'ru', ?Tenant $tenant = null, ?WizardReferenceFixture $fixture = null): array
{
    $fixture ??= WizardReferenceFixture::bind();
    $reference = WizardReference::for(new SourceContext($locale, 'USD', User::factory()->create()));
    $filters = app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', ...$raw], forRadar: true);

    return RadarSummaryRenderer::rows($filters, $locale, $reference, $tenant);
}

it('renders the legacy sample of a long rent', function (): void {
    expect(summaryRows([
        'deal' => 'rent_long', 'types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2,
        'districts' => ['yunusobod', 'chilonzor'], 'price_max' => 650, 'owner' => 'no_agents', 'tenant' => 'family',
    ]))->toBe([
        '🏠 Аренда · квартира · 2 комн.',
        '📍 Ташкент · Чиланзар, Юнусабад',
        '💰 до $650/мес',
        '👤 без риелторов',
        '👥 для семьи',
    ]);
});

it('renders each row variant', function (array $raw, int $row, string $line): void {
    expect(summaryRows($raw)[$row])->toBe($line);
})->with([
    'rooms range' => [['deal' => 'rent_long', 'types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 3], 0, '🏠 Аренда · квартира · 2–3 комн.'],
    'daily room' => [['deal' => 'rent_daily', 'types' => ['room']], 0, '🏠 Посуточно · комната'],
    'sale house' => [['deal' => 'sale', 'types' => ['house']], 0, '🏠 Покупка · дом'],
    'sale land' => [['deal' => 'sale', 'types' => ['land']], 0, '🏠 Покупка · участок'],
    'sale commercial' => [['deal' => 'sale', 'types' => ['commercial']], 0, '🏠 Покупка · помещение'],
    'flat or house' => [['deal' => 'rent_long', 'types' => ['apartment', 'house']], 0, '🏠 Аренда · квартира, дом'],
    'whole city' => [['deal' => 'rent_long'], 1, '📍 Ташкент целиком'],
    'one district' => [['deal' => 'rent_long', 'districts' => ['yunusobod']], 1, '📍 Ташкент · Юнусабад'],
    'zones and metro' => [['deal' => 'rent_long', 'zones' => ['center'], 'near_metro' => true], 1, '📍 Ташкент · Центр (внутри кольца), рядом с метро'],
    'metro alone' => [['deal' => 'rent_long', 'near_metro' => true], 1, '📍 Ташкент · рядом с метро'],
    'month' => [['deal' => 'rent_long', 'price_max' => 800], 2, '💰 до $800/мес'],
    'month below market' => [['deal' => 'rent_long', 'price_max' => 800, 'below_median' => true], 2, '💰 до $800/мес, не дороже рынка'],
    'day' => [['deal' => 'rent_daily', 'price_max' => 40], 2, '💰 до $40/сутки'],
    'sale below market' => [['deal' => 'sale', 'price_max' => 100000, 'below_median' => true], 2, '💰 до $100 000, не дороже рынка'],
    'sale' => [['deal' => 'sale', 'price_max' => 100000], 2, '💰 до $100 000'],
    'any budget' => [['deal' => 'sale'], 2, '💰 любой бюджет'],
    'any budget below market' => [['deal' => 'sale', 'below_median' => true], 2, '💰 любой бюджет, не дороже рынка'],
    'all listings' => [['deal' => 'sale'], 3, '👤 все объявления'],
    'owners' => [['deal' => 'sale', 'owner' => 'owners'], 3, '👤 только хозяева'],
]);

it('shows the tenant and the pets of a long rent, and leaves both out for "any"', function (): void {
    $base = ['deal' => 'rent_long', 'types' => ['apartment']];

    expect(summaryRows($base))->toHaveCount(4)
        ->and(summaryRows([...$base, 'tenant' => 'men']))->toContain('👥 для парней')
        ->and(summaryRows([...$base, 'tenant' => 'women']))->toContain('👥 для девушек')
        ->and(summaryRows([...$base, 'pets' => true]))->toContain('🐾 животные не запрещены')
        ->and(summaryRows([...$base, 'pets_only' => true]))->toContain('🐾 можно с животными');
});

it('shows the tenant of a daily rent, from the filters or from the wizard\'s answer (DEC-128, WP-64)', function (): void {
    expect(summaryRows(['deal' => 'rent_daily', 'types' => ['apartment'], 'tenant' => 'family']))->toContain('👥 для семьи')
        ->and(summaryRows(['deal' => 'rent_daily', 'types' => ['apartment']], tenant: Tenant::Family))->toContain('👥 для семьи')
        ->and(summaryRows(['deal' => 'rent_daily', 'types' => ['apartment']]))->not->toContain('👥 для семьи');
});

it('adds the line for filters the wizard cannot show', function (array $raw): void {
    expect(summaryRows(['deal' => 'rent_long', ...$raw]))->toContain('➕ и другие условия из приложения');
})->with([
    'price from' => [['price_min' => 300]],
    'furnished' => [['furnished' => true]],
    'not the first floor' => [['floor_not_first' => true]],
    'area' => [['area_min' => 40]],
]);

it('has no extra line for a wizard draft', function (): void {
    expect(implode("\n", summaryRows(['deal' => 'rent_long', 'price_max' => 650, 'districts' => ['yunusobod']])))->not->toContain('➕');
});

it('escapes the names of the reference', function (): void {
    $fixture = WizardReferenceFixture::bind();
    $fixture->extra['tashkent'] = [['code' => 'odd', 'name' => '<b>Сити & Ко</b>']];

    expect(summaryRows(['deal' => 'rent_long', 'districts' => ['odd']], fixture: $fixture)[1])
        ->toBe('📍 Ташкент · &lt;b&gt;Сити &amp; Ко&lt;/b&gt;');
});

it('writes the whole city of DEC-54 in uz and en', function (): void {
    expect(summaryRows(['deal' => 'rent_long'], 'uz')[1])->toBe('📍 Butun Toshkent')
        ->and(summaryRows(['deal' => 'rent_long'], 'en')[1])->toBe('📍 All of Tashkent')
        ->and(summaryRows(['deal' => 'rent_long', 'city' => 'fergana'])[1])->toBe('📍 Фергана целиком');
});

it('keeps a district code the reference no longer has', function (): void {
    $fixture = WizardReferenceFixture::bind();
    $filters = app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => 'rent_long', 'districts' => ['yunusobod']], forRadar: true);
    $fixture->drop = ['yunusobod'];
    $reference = WizardReference::for(new SourceContext('ru', 'USD', User::factory()->create()));

    expect(RadarSummaryRenderer::rows(SearchFilters::fromNormalised($filters->toArray()), 'ru', $reference)[1])->toBe('📍 Ташкент · yunusobod');
});

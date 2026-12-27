<?php

use App\Models\AdClick;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use Tests\Support\ContractShapes;
use Tests\Support\JsonShape;

beforeEach(function (): void {
    config([
        'telegram.bot.username' => 'homi_stub_bot',
        'telegram.support.username' => 'homi_stub_support',
        'radar.max' => 10,
        'radar.creation_enabled' => true,
    ]);
});

it('answers without a token in the shape of the contract, from the stub', function (): void {
    $response = $this->getJson('/api/v1/reference', ['Accept-Language' => 'ru'])->assertOk();

    JsonShape::assertSame(ContractShapes::REFERENCE, JsonShape::of($response->json()));
    $response->assertJsonPath('meta.source', 'stub')
        ->assertJsonPath('data.bot', ['username' => 'homi_stub_bot', 'support_username' => 'homi_stub_support'])
        ->assertJsonPath('data.limits.radars', 10)
        ->assertJsonPath('data.cities.0.code', 'tashkent')
        ->assertJsonPath('data.cities.0.name', 'Ташкент')
        ->assertHeader('Content-Language', 'ru');
    expect(array_column($response->json('data.cities'), 'code'))->toBe(['tashkent', 'tashkent_region', 'andijan']);
});

it('names everything in the language of the request', function (string $header, string $locale, string $tashkent): void {
    $this->getJson('/api/v1/reference', ['Accept-Language' => $header])
        ->assertOk()
        ->assertHeader('Content-Language', $locale)
        ->assertJsonPath('data.cities.0.name', $tashkent);
})->with([
    'Uzbek' => ['uz', 'uz', 'Toshkent'],
    'Uzbek with a script' => ['uz-Latn', 'uz', 'Toshkent'],
    'English' => ['en-GB', 'en', 'Tashkent'],
    'an unsupported language' => ['de', 'ru', 'Ташкент'],
]);

it('reports the radar switch of HOMI configuration and nothing else changes', function (): void {
    $on = $this->getJson('/api/v1/reference')->assertJsonPath('data.radars_enabled', true)->json();
    config(['radar.creation_enabled' => false]);
    $off = $this->getJson('/api/v1/reference')->assertJsonPath('data.radars_enabled', false)->json();

    unset($on['data']['radars_enabled'], $off['data']['radars_enabled']);
    expect($off)->toBe($on);
});

it('reports the switch of the rich card and nothing else changes (WP-66)', function (): void {
    config(['bot.card.rich' => true]);
    $on = $this->getJson('/api/v1/reference')->assertJsonPath('data.rich_cards_enabled', true)->json();
    config(['bot.card.rich' => false]);
    $off = $this->getJson('/api/v1/reference')->assertJsonPath('data.rich_cards_enabled', false)->json();

    unset($on['data']['rich_cards_enabled'], $off['data']['rich_cards_enabled']);
    expect($off)->toBe($on);
});

it('offers a translation only where the driver has one (WP-111)', function (): void {
    $this->getJson('/api/v1/reference')->assertJsonPath('data.translation_enabled', true);
    Feature::globally()->activate('source.listings.translation', ['everyone' => 'native']);
    $this->getJson('/api/v1/reference')->assertJsonPath('data.translation_enabled', false);
});

it('keeps only Tashkent in the single_city scenario', function (): void {
    $response = $this->getJson('/api/v1/reference', ['X-Stub-Scenario' => 'single_city', 'Accept-Language' => 'uz'])->assertOk();

    expect(array_column($response->json('data.cities'), 'code'))->toBe(['tashkent'])
        ->and($response->json('data.cities.0.name'))->toBe('Toshkent');
});

it('answers without a bot name in the no_bot scenario', function (): void {
    $this->getJson('/api/v1/reference', ['X-Stub-Scenario' => 'no_bot'])
        ->assertOk()
        ->assertJsonPath('data.bot', ['username' => null, 'support_username' => 'homi_stub_support']);
});

it('answers 503 source_unavailable when the driver of the flag has nothing to answer from', function (): void {
    // `native` (WP-96) before `reference:load` has run.
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);

    $this->getJson('/api/v1/reference')->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
});

it('may be cached per language', function (): void {
    $response = $this->getJson('/api/v1/reference')->assertOk();

    expect($response->headers->get('Vary'))->toContain('Accept-Language')
        ->and($response->headers->getCacheControlDirective('public'))->toBeTrue();
});

it('reports the Meta ads on only with the switch and both keys (WP-63)', function (array $config, bool $shown): void {
    Http::preventStrayRequests();
    config([
        'meta_ads.enabled' => true, 'meta_ads.pixel_id' => '1000000000000001', 'meta_ads.access_token' => str_repeat('synthetic', 3),
        ...$config,
    ]);

    $this->getJson('/api/v1/reference')->assertOk()->assertJsonPath('data.meta_ads', $shown);
})->with([
    'on with both keys' => [[], true],
    'the switch off' => [['meta_ads.enabled' => false], false],
    'no pixel id' => [['meta_ads.pixel_id' => null], false],
    'no access token' => [['meta_ads.access_token' => null], false],
    'a blank access token' => [['meta_ads.access_token' => ' '], false],
]);

it('keeps reporting the Meta ads after the switch is off for as long as a click is held (WP-63)', function (): void {
    Http::preventStrayRequests();
    config(['meta_ads.enabled' => false]);
    $click = AdClick::factory()->create();

    $held = $this->getJson('/api/v1/reference')->assertJsonPath('data.meta_ads', true)->json();
    $this->travelTo($click->clicked_at->addDays(7)->addMinute());
    $this->artisan('model:prune', ['--model' => [AdClick::class]])->assertSuccessful();
    $purged = $this->getJson('/api/v1/reference')->assertJsonPath('data.meta_ads', false)->json();

    unset($held['data']['meta_ads'], $purged['data']['meta_ads']);
    expect($purged)->toBe($held);
});

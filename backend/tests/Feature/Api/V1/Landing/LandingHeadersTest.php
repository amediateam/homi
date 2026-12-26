<?php

use App\Models\ListingMark;
use App\Models\ListingRef;
use Laravel\Pennant\Feature;
use Tests\Support\NativeListings;

it('serves cacheable public representations and uses a weak comparison of ETags', function (string $path, string $feature, string $driver): void {
    config(['legacy.fake' => true, 'brand.bot_username' => 'homi_fixture_bot']);
    if ($driver === 'native') {
        config(['owner.public' => true]);
        NativeListings::publish();
    }
    Feature::globally()->activate($feature, ['everyone' => $driver]);

    $response = $this->getJson($path)->assertOk()->assertJsonPath('meta.source', $driver);
    $etag = $response->headers->get('ETag');
    $date = $response->headers->get('Last-Modified');

    expect($response->headers->get('Cache-Control'))->toContain('public', 'max-age=300', 'stale-while-revalidate=1800')
        ->and($response->headers->get('Vary'))->toContain('Accept-Language')
        ->and($etag)->toBe('"'.hash('sha256', json_encode([
            'data' => $response->json('data'),
            'meta' => ['source' => $driver],
        ], JSON_THROW_ON_ERROR)).'"')
        ->and($date)->toBe(gmdate('D, d M Y H:i:s \G\M\T', strtotime($response->json('data.generated_at'))));

    $this->getJson($path, ['If-None-Match' => $etag])->assertNoContent(304)->assertHeader('ETag', $etag);
    $this->getJson($path, ['If-None-Match' => '"other", W/'.$etag])->assertNoContent(304);
    $this->getJson($path, ['If-Modified-Since' => $date])->assertOk();
})->with([
    ['/api/v1/landing/live', 'source.landing.live', 'stub'],
    ['/api/v1/landing/pins?deal=rent', 'source.landing.pins', 'stub'],
    ['/api/v1/landing/live', 'source.landing.live', 'legacy'],
    ['/api/v1/landing/pins?deal=sale', 'source.landing.pins', 'legacy'],
    ['/api/v1/landing/live', 'source.landing.live', 'native'],
    ['/api/v1/landing/pins?deal=rent', 'source.landing.pins', 'native'],
    ['/api/v1/landing/pins?deal=sale', 'source.landing.pins', 'native'],
]);

it('generates distinct legacy ETags after localization of the same file', function (): void {
    config(['legacy.fake' => true, 'brand.bot_username' => 'homi_fixture_bot']);
    Feature::globally()->activate('source.landing.live', ['everyone' => 'legacy']);

    $ru = $this->getJson('/api/v1/landing/live', ['Accept-Language' => 'ru'])->assertOk()
        ->assertJsonPath('meta.source', 'legacy')
        ->assertJsonPath('data.latest.0.district.name', 'Мирзо-Улугбек');

    $en = $this->getJson('/api/v1/landing/live', [
        'Accept-Language' => 'en',
        'If-None-Match' => $ru->headers->get('ETag'),
    ])->assertOk()
        ->assertJsonPath('meta.source', 'legacy')
        ->assertJsonPath('data.latest.0.district.name', 'Mirzo Ulugbek');

    expect($ru->headers->get('ETag'))->not->toBe($en->headers->get('ETag'))
        ->and($ru->headers->get('Last-Modified'))->toBe($en->headers->get('Last-Modified'));
});

it('returns 200 without a taken-down listing when sent the old ETag and modification date', function (string $path, string $feature, string $items, string $withdrawal): void {
    config(['legacy.fake' => true, 'brand.bot_username' => 'homi_fixture_bot']);
    Feature::globally()->activate($feature, ['everyone' => 'legacy']);

    $old = $this->getJson($path)->assertOk();
    expect(array_column($old->json("data.{$items}"), 'number'))->toContain(920001);
    match ($withdrawal) {
        'gone' => ListingRef::factory()->create(['listing_number' => 920001, 'gone_at' => now()]),
        'marked' => ListingMark::factory()->create(['listing_number' => 920001, 'taken_down_at' => now()]),
    };

    $current = $this->getJson($path, [
        'If-None-Match' => $old->headers->get('ETag'),
        'If-Modified-Since' => $old->headers->get('Last-Modified'),
    ])->assertOk();

    expect(array_column($current->json("data.{$items}"), 'number'))->not->toContain(920001)
        ->and($current->headers->get('ETag'))->not->toBe($old->headers->get('ETag'))
        ->and($current->headers->get('Last-Modified'))->toBe($old->headers->get('Last-Modified'));
})->with([
    ['/api/v1/landing/live', 'source.landing.live', 'latest'],
    ['/api/v1/landing/pins', 'source.landing.pins', 'pins'],
])->with(['gone', 'marked']);

it('uses the error envelope and no-store when the chosen source cannot answer', function (string $path, string $feature): void {
    config(['legacy.fake' => false, 'legacy.landing.base_url' => 'https://legacy-landing.invalid']);
    Feature::globally()->activate($feature, ['everyone' => 'legacy']);

    $response = $this->getJson($path)->assertServiceUnavailable()->assertJson([
        'success' => false,
        'code' => 'source_unavailable',
    ]);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->has('ETag'))->toBeFalse();
})->with([
    ['/api/v1/landing/live', 'source.landing.live'],
    ['/api/v1/landing/pins', 'source.landing.pins'],
]);

it('validates the deal and retains the shared public throttle', function (): void {
    config(['rate_limits.public.per_minute' => 2]);

    $this->getJson('/api/v1/landing/pins?deal=x')->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    $this->getJson('/api/v1/landing/live')->assertOk();
    $this->getJson('/api/v1/landing/pins')->assertTooManyRequests()->assertJsonPath('code', 'rate_limited');
});

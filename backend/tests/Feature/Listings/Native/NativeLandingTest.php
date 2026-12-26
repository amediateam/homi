<?php

use App\Enums\OwnerListingStatus;
use App\Models\HarvestedMedian;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\PublicPhotoWriter;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Native\NativeLandingSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ContractSamples;
use Tests\Support\NativeListings;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-26 12:00:00');
    config([
        'legacy.fake' => false,
        'legacy.base_url' => '',
        'legacy.service_key' => '',
        'legacy.landing.base_url' => 'https://legacy-landing.invalid',
        'owner.public' => true,
        'sources.allow_stub' => false,
        'sources.native_stubs' => false,
        'brand.bot_username' => 'homi_fixture_bot',
    ]);
    $this->artisan('reference:load')->assertSuccessful();
    NativeListings::onNative();
    ContractSamples::useDriver(['source.reference', 'source.landing.live', 'source.landing.pins'], 'native');
});

it('counts rolling days and weeks, the demo search and districts before taking the six newest flats', function (): void {
    $listings = [
        [10002001, now()->subWeek()->subSecond(), 'chilonzor', 2],
        [10002002, now()->subWeek(), 'chilonzor', 2],
        [10002003, now()->subDays(4), 'mirobod', 3],
        [10002004, now()->subDays(2), 'sergeli', 2],
        [10002005, now()->subDay()->subSecond(), 'mirobod', 2],
        [10002006, now()->subDay(), 'chilonzor', 1],
        [10002008, now()->subHour(), 'chilonzor', 2],
        [10002007, now()->subMinute(), 'chilonzor', 2],
    ];
    foreach ($listings as [$number, $published, $district, $rooms]) {
        NativeListings::publish(['number' => $number, 'published_at' => $published, 'district_code' => $district, 'rooms' => $rooms]);
    }

    $live = $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.now', now()->toIso8601String())
        ->assertJsonPath('data.generated_at', now()->toIso8601String())
        ->assertJsonPath('data.day', 3)->assertJsonPath('data.week', 7)
        ->assertJsonPath('data.sheet.all', ['count' => 8, 'per_day' => 1])
        ->assertJsonPath('data.sheet.demo', ['count' => 5, 'per_day' => 4 / 7])
        ->assertJsonPath('data.showcase.rent', [
            ['district_code' => 'chilonzor', 'count' => 5],
            ['district_code' => 'mirobod', 'count' => 2],
            ['district_code' => 'sergeli', 'count' => 1],
        ])->assertJsonPath('data.showcase.sale', [])
        ->assertJsonPath('data.latest.0.seen_at', now()->subMinute()->toIso8601String())
        ->assertJsonPath('data.latest.0.link', 'https://t.me/homi_fixture_bot?startapp=l_10002007-web');

    expect(array_column($live->json('data.latest'), 'number'))->toBe([10002007, 10002008, 10002006, 10002005, 10002004, 10002003]);
});

it('excludes other searches, incomplete flats and withdrawn numbers from every count and list', function (): void {
    foreach ([
        ['city' => 'andijan', 'district_code' => null],
        ['room' => true, 'rooms' => 1],
        ['price_usd' => null],
        ['rooms' => null],
        ['held_at' => now()],
        ['withdrawn_at' => now()],
        ['status' => OwnerListingStatus::Paused],
    ] as $overrides) {
        NativeListings::publish($overrides);
    }
    $marked = NativeListings::publish();
    ListingMark::factory()->create(['listing_number' => $marked->number, 'rented_at' => null, 'taken_down_at' => now()]);
    $gone = NativeListings::publish();
    ListingRef::factory()->gone()->create(['listing_number' => $gone->number]);
    $merged = NativeListings::publish();
    ListingRef::factory()->create(['listing_number' => $merged->number, 'merged_into' => $marked->number]);
    HarvestedMedian::factory()->create(['value_usd' => 600]);

    $this->getJson('/api/v1/landing/live')->assertOk()
        ->assertJsonPath('data.latest', [])->assertJsonPath('data.showcase.rent', [])
        ->assertJsonPath('data.day', 0)->assertJsonPath('data.week', 0)
        ->assertJsonPath('data.sheet.all.count', 0)->assertJsonPath('data.sheet.demo.count', 0);
    $this->getJson('/api/v1/landing/pins')->assertOk()
        ->assertJsonPath('data.pins', [])->assertJsonPath('data.bargains_week', 0);
});

it('localises the same flat separately in both cached answers', function (): void {
    NativeListings::publish();

    foreach (['uz' => 'Chilonzor', 'en' => 'Chilanzar'] as $locale => $name) {
        foreach (['live' => 'latest', 'pins' => 'pins'] as $method => $items) {
            $this->getJson("/api/v1/landing/{$method}", ['Accept-Language' => $locale])->assertOk()
                ->assertJsonPath("data.{$items}.0.district", ['code' => 'chilonzor', 'name' => $name]);
        }
    }
});

it('projects shown points inside the image and shows only the first public photo', function (): void {
    config(['media.public_url' => 'https://cdn.homi.test']);
    $first = NativeListings::publish([
        'number' => 10002001, 'shown_location' => new GeoPoint(41.3111, 69.2797), 'published_at' => now()->addMinutes(2),
        'landmark' => " \tMetro\u{202E} station\n ",
    ]);
    OwnerListingPhoto::factory()->for($first, 'listing')->create(['position' => 2]);
    $cover = OwnerListingPhoto::factory()->for($first, 'listing')->create(['position' => 1]);
    $first->forceFill(['photo_token' => '01234567890123456789', 'photo_set' => PublicPhotoWriter::signature($first->photos)])->save();
    NativeListings::publish(['number' => 10002002, 'shown_location' => new GeoPoint(41.28512, 69.20345), 'published_at' => now()->subSeconds(179)]);
    NativeListings::publish(['number' => 10002003, 'shown_location' => new GeoPoint(41.30, 69.420001)]);
    NativeListings::publish(['number' => 10002004, 'shown_location' => null]);

    /**
     * West to east spans 0.34 degrees. The Mercator ordinates at north and south are 0.7946762805 and 0.7909591736.
     * A gives 100 × 0.1997 / 0.34 = 58.74 and 100 × (0.7946762805 − 0.7930744832) / 0.0037171069 = 43.09.
     * B gives 100 × 0.12345 / 0.34 = 36.31 and 100 × (0.7946762805 − 0.7924709359) / 0.0037171069 = 59.33.
     */
    $this->getJson('/api/v1/landing/pins?deal=rent')->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.generated_at', now()->toIso8601String())->assertJsonCount(2, 'data.pins')
        ->assertJsonPath('data.pins.0.number', 10002001)
        ->assertJsonPath('data.pins.0.x', 58.74)->assertJsonPath('data.pins.0.y', 43.09)
        ->assertJsonPath('data.pins.0.price_usd', 450)->assertJsonPath('data.pins.0.rooms', 2)
        ->assertJsonPath('data.pins.0.area', 54.5)->assertJsonPath('data.pins.0.floor', 3)->assertJsonPath('data.pins.0.floors_total', 9)
        ->assertJsonPath('data.pins.0.age_min', 0)->assertJsonPath('data.pins.0.point', 'Metro station')
        ->assertJsonPath('data.pins.0.is_owner', true)->assertJsonPath('data.pins.0.in_all', true)->assertJsonPath('data.pins.0.in_rooms', true)
        ->assertJsonPath('data.pins.0.photo_url', "https://cdn.homi.test/owner/01234567890123456789/1.jpg?v={$cover->version}")
        ->assertJsonPath('data.pins.0.link', 'https://t.me/homi_fixture_bot?startapp=l_10002001-web')
        ->assertJsonPath('data.pins.1.number', 10002002)
        ->assertJsonPath('data.pins.1.x', 36.31)->assertJsonPath('data.pins.1.y', 59.33)
        ->assertJsonPath('data.pins.1.age_min', 2)->assertJsonPath('data.pins.1.photo_url', null)
        ->assertJsonPath('data.medians', [])->assertJsonPath('data.bargains_week', null);
    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('data.sheet.all.count', 4);
});

it('keeps the newest 300 visible pins without truncating the weekly bargain count', function (): void {
    $owner = User::factory()->create();
    HarvestedMedian::factory()->create();
    NativeListings::publish(['user_id' => $owner->id, 'number' => 10003000, 'shown_location' => new GeoPoint(41.4, 69.3)]);
    foreach (range(1, 301) as $age) {
        NativeListings::publish([
            'user_id' => $owner->id, 'number' => 10003000 + $age, 'published_at' => now()->subMinutes($age),
            'price_usd' => $age === 301 ? 350 : 450,
        ]);
    }

    $pins = $this->getJson('/api/v1/landing/pins')->assertOk()->assertJsonPath('data.bargains_week', 1);

    expect(array_column($pins->json('data.pins'), 'number'))->toBe(range(10003001, 10003300));
});

it('shows fresh district medians for one to three rooms and uses the unrounded verdict for bargains', function (): void {
    HarvestedMedian::factory()->create();
    HarvestedMedian::factory()->create(['rooms' => 1, 'value_usd' => 300]);
    HarvestedMedian::factory()->create(['rooms' => 3, 'value_usd' => 700]);
    HarvestedMedian::factory()->create(['rooms' => 4]);
    HarvestedMedian::factory()->create(['district_code' => '', 'rooms' => 3]);
    HarvestedMedian::factory()->create(['district_code' => 'mirobod', 'updated' => now()->subDays(61)]);
    HarvestedMedian::factory()->create(['city' => 'andijan']);
    NativeListings::publish(['number' => 10002001, 'price_usd' => 400, 'published_at' => now()->subWeek()]);
    NativeListings::publish(['number' => 10002002, 'price_usd' => 300, 'published_at' => now()->subWeek()->subSecond()]);
    NativeListings::publish(['number' => 10002003, 'price_usd' => 349, 'published_at' => now()->subHour()]);
    NativeListings::publish(['number' => 10002004, 'price_usd' => 401]);
    NativeListings::publish(['number' => 10002005, 'price_usd' => 250, 'district_code' => 'mirobod']);

    $pins = $this->getJson('/api/v1/landing/pins')->assertOk()->assertJsonPath('data.bargains_week', 2)
        ->assertJsonPath('data.pins.0.delta_pct', null)->assertJsonPath('data.pins.0.tone', null)
        ->assertJsonPath('data.pins.1.delta_pct', -20)->assertJsonPath('data.pins.1.tone', 'good')
        ->assertJsonPath('data.pins.2.delta_pct', -30)->assertJsonPath('data.pins.3.age_min', 10080);
    expect($pins->json('data.medians'))->toEqualCanonicalizing([
        ['district_code' => 'chilonzor', 'rooms' => 1, 'median_usd' => 300, 'n' => 40],
        ['district_code' => 'chilonzor', 'rooms' => 2, 'median_usd' => 500, 'n' => 40],
        ['district_code' => 'chilonzor', 'rooms' => 3, 'median_usd' => 700, 'n' => 40],
    ]);
    $this->getJson('/api/v1/landing/live')->assertOk()
        ->assertJsonPath('data.latest.1.delta_pct', -20)->assertJsonPath('data.latest.1.tone', 'good');
    $this->getJson('/api/v1/landing/pins?deal=sale')->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.pins', [])->assertJsonPath('data.medians', [])->assertJsonPath('data.bargains_week', null);
});

it('omits private fields and drops the whole landmark when it contains a contact', function (string $landmark): void {
    $owner = User::factory()->create(['name' => 'Private Owner']);
    OwnerListing::factory()->for($owner)->active()->withPhone('+998901234567')->create([
        'number' => 10002001, 'description' => 'Private description', 'landmark' => $landmark,
        'location' => new GeoPoint(41.2934567, 69.2456789),
    ]);

    $live = $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('data.latest.0.number', 10002001);
    $pins = $this->getJson('/api/v1/landing/pins')->assertOk()
        ->assertJsonPath('data.pins.0.number', 10002001)->assertJsonPath('data.pins.0.point', null);

    $body = json_encode([$live->json(), $pins->json()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect(preg_replace('/\D/', '', $body))->not->toContain('901234567');
    foreach (['Private Owner', 'Private description', '41.2934', '69.2456', '** *** **', 'fixture_agent', $landmark] as $private) {
        expect($body)->not->toContain($private);
    }
})->with(['Near +998 90 123 45 67', 'Near @fixture_agent', "Near ＠fix\u{202E}ture_agent", 'Metro 901 234 567', 'Metro 90•123•45•67', 'Metro ٩٠•١٢٣•٤٥•٦٧', 'Metro @ fixture_agent']);

it('keeps an ordinary landmark with house numbers', function (string $landmark): void {
    NativeListings::publish(['landmark' => $landmark]);

    $this->getJson('/api/v1/landing/pins')->assertOk()->assertJsonPath('data.pins.0.point', $landmark);
})->with(['Чиланзар 9, дом 12, кв. 45', 'Yunusobod 19-kvartal, 45-uy', '7-мавзе, 20-дом, школа №195']);

it('uses the same four bounds as the landing map renderer', function (): void {
    $path = base_path('../frontend/landing/scripts/render-map.mjs');
    if (! is_file($path)) {
        $this->markTestSkipped('The landing map renderer is absent from this checkout.');
    }

    expect(preg_match('/\bconst\s+bounds\s*=\s*\{([^}]*)\}/', file_get_contents($path), $match))->toBe(1);
    foreach ([
        'west' => NativeLandingSource::WEST, 'south' => NativeLandingSource::SOUTH,
        'east' => NativeLandingSource::EAST, 'north' => NativeLandingSource::NORTH,
    ] as $side => $bound) {
        expect(preg_match('/\b'.$side.'\s*:\s*([\d.]+)\s*(?:,|$)/', $match[1], $coordinate))->toBe(1);
        expect((float) $coordinate[1])->toBe($bound);
    }
});

it('switches off both public answers immediately even with a warm cache', function (): void {
    NativeListings::publish();
    HarvestedMedian::factory()->create();
    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonCount(1, 'data.latest');
    $this->getJson('/api/v1/landing/pins')->assertOk()->assertJsonCount(1, 'data.pins')->assertJsonCount(1, 'data.medians');

    config(['owner.public' => false]);

    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('data.latest', [])
        ->assertJsonPath('data.day', 0)->assertJsonPath('data.week', 0)
        ->assertJsonPath('data.sheet.all', ['count' => 0, 'per_day' => 0])
        ->assertJsonPath('data.sheet.demo', ['count' => 0, 'per_day' => 0])
        ->assertJsonPath('data.showcase', ['rent' => [], 'sale' => []]);
    $this->getJson('/api/v1/landing/pins')->assertOk()->assertJsonPath('data.pins', [])
        ->assertJsonPath('data.medians', [])->assertJsonPath('data.bargains_week', null);
});

it('reuses the ETag and avoids a second listing read until the minute expires', function (string $method, string $items): void {
    $listing = NativeListings::publish();
    $path = "/api/v1/landing/{$method}";
    $reads = fn (string $table): array => array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], $table));
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $first = $this->getJson($path)->assertOk()->assertJsonCount(1, "data.{$items}");
        $etag = $first->headers->get('ETag');
        expect($reads('owner_listings'))->toHaveCount(1);
        expect($reads('harvested_medians'))->toHaveCount(1);
        $listing->forceFill(['withdrawn_at' => now()])->save();
        $this->travel(59)->seconds();
        DB::flushQueryLog();

        $this->getJson($path, ['If-None-Match' => $etag])->assertNoContent(304)->assertHeader('ETag', $etag);
        expect($reads('owner_listings'))->toBeEmpty();
        expect($reads('harvested_medians'))->toBeEmpty();
    } finally {
        DB::disableQueryLog();
    }

    $this->travel(1)->second();
    $this->getJson($path, ['If-None-Match' => $etag])->assertOk()->assertJsonPath("data.{$items}", []);
})->with([['live', 'latest'], ['pins', 'pins']]);

it('answers 503 when it cannot link a public listing to the bot', function (string $method): void {
    NativeListings::publish();
    config(['brand.bot_username' => '']);

    $this->getJson("/api/v1/landing/{$method}")->assertServiceUnavailable()->assertJsonPath('code', 'source_unavailable');
})->with(['live', 'pins']);

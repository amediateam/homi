<?php

use App\Enums\ListingSort;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use App\Models\HarvestedMedian;
use App\Models\Source;
use App\Models\SourceChannel;
use App\Models\UserSetting;
use App\Services\Listings\CallLinkService;
use App\Services\Listings\Channel\ChannelGeometry;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\NativeListings;
use Tests\Support\RequestFixtures;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travelTo;
use function PHPUnit\Framework\assertDoesNotMatchRegularExpression;
use function PHPUnit\Framework\assertStringNotContainsString;

beforeEach(function (): void {
    Http::preventStrayRequests();
    travelTo('2026-12-27 12:00:00');
    config(['owner.public' => true, 'sources.native_stubs' => false]);
    expect(Artisan::call('reference:load'))->toBe(0);
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::globally()->activate('source.cities', ['everyone' => 'native']);
    NativeListings::onNative();
    Feature::flushCache();
    Sanctum::actingAs(RequestFixtures::seeker(), ['app:read', 'app:write']);
});

it('walks both streams through ties and missing keys', function (string $sort, array $expected): void {
    $near = new GeoPoint(41.32, 69.2797);
    NativeListings::publish(['number' => 10001001, 'published_at' => now()->subHour(), 'price_usd' => 500, 'shown_location' => $near]);
    NativeListings::publish(['number' => 10001002, 'published_at' => now()->subHours(2), 'price_usd' => 400, 'shown_location' => null]);
    foreach ([1000001, 1000002] as $number) {
        ChannelListing::factory()->create(['number' => $number, 'location' => $near]);
    }
    foreach ([1000003, 1000004, 1000005] as $number) {
        ChannelListing::factory()->create(['number' => $number, 'price' => null, 'price_usd' => null, 'location' => null, 'posted_at' => now()->subDays(2)]);
    }
    ChannelListing::factory()->create(['number' => 1000006, 'posted_at' => now(), 'price_usd' => 300, 'location' => new GeoPoint(41.34, 69.2797)]);
    $url = '/api/v1/listings?city=tashkent&deal=rent_long&limit=2'.$sort;
    $cursor = null;
    $numbers = [];
    do {
        $page = getJson($url.($cursor === null ? '' : '&cursor='.$cursor))->assertOk()->assertJsonPath('meta.source', 'native');
        $numbers = [...$numbers, ...array_column($page->json('data'), 'number')];
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null && count($numbers) < 10 && $page->json('data') !== []);

    expect($numbers)->toBe($expected)->and($cursor)->toBeNull();
})->with([
    'default' => ['', [1000006, 10001001, 1000002, 1000001, 10001002, 1000005, 1000004, 1000003]],
    'cheap' => ['&sort=cheap', [1000006, 10001002, 10001001, 1000002, 1000001, 1000005, 1000004, 1000003]],
    'expensive' => ['&sort=expensive', [10001001, 1000002, 1000001, 10001002, 1000006, 1000005, 1000004, 1000003]],
    'center' => ['&sort=center', [10001001, 1000002, 1000001, 1000006, 10001002, 1000005, 1000004, 1000003]],
]);

it('filters channel rows in the feed and count', function (string $query, array $numbers): void {
    ChannelListing::factory()->create(['number' => 1000001, 'pets' => true, 'renovation' => 'euro', 'author_role' => 'owner']);
    ChannelListing::factory()->create(['number' => 1000002, 'rooms' => 6, 'area_m2' => 90, 'floor' => 1, 'floors_total' => 1,
        'district_code' => null, 'price_usd' => 700, 'furniture' => false, 'author_role' => 'agency', 'location' => null, 'posted_at' => now()->subDays(4)]);
    ChannelListing::factory()->create(['number' => 1000003, 'type' => 'room', 'rooms' => null]);
    $filters = 'city=tashkent&deal=rent_long&'.$query;

    getJson('/api/v1/listings/count?'.$filters)->assertOk()->assertJsonPath('data.count', count($numbers));
    expect(getJson('/api/v1/listings?'.$filters)->assertOk()->json('data.*.number'))->toBe($numbers);
})->with([
    ['owner=owners', [1000001]], ['owner=no_agents&types[]=room&types[]=apartment', [1000003, 1000001]],
    ['rooms_min=4&rooms_max=4', [1000002]], ['types[]=room&rooms_max=1', [1000003]],
    ['districts[]=chilonzor', [1000001]], ['price_min=501&price_max=700', [1000002]],
    ['area_min=54&area_max=54', [1000001]], ['furnished=false', [1000002]], ['renovation[]=euro', [1000001]],
    ['floor_not_first=true', [1000001]], ['floor_not_last=true', [1000001]],
    ['posted_days=3', [1000001]], ['pets_only=true', [1000001]], ['pets=true', [1000001]],
    ['polygon=41,69;42,69;42,70;41,70', [1000001]], ['polygon=40,69;41,69;41,70', []],
    ['zones[]=center', []], ['near_metro=true', []], ['appliances[]=washer', []], ['tenant=family', []], ['below_median=true', []],
]);

it('counts by deal and includes covered cities, with map totals before the cut', function (): void {
    NativeListings::publish(['number' => 10001001, 'city' => 'andijan', 'published_at' => now()->subDay()]);
    $factory = ChannelListing::factory()->state(['city' => 'andijan']);
    $factory->create(['number' => 1000001]);
    $factory->create(['number' => 1000002, 'location' => null, 'posted_at' => now()->subDays(9)]);
    $factory->withdrawn()->create();
    $factory->sale()->create(['type' => 'land', 'renovation' => 'shell']);
    $factory->rentDaily()->create(['type' => 'house']);
    $query = 'city=andijan_region&deal=rent_long';
    $since = now()->subDay()->getTimestamp();
    getJson("/api/v1/listings/count?{$query}")->assertOk()->assertJsonPath('data.count', 3);
    getJson("/api/v1/listings/new?{$query}&since={$since}")->assertOk()->assertJsonPath('data.count', 1);
    getJson("/api/v1/listings/flow?{$query}")->assertOk()->assertJsonPath('data.week', 2);
    getJson("/api/v1/listings/map?{$query}")->assertOk()->assertJsonPath('data.total', 3)
        ->assertJsonPath('data.with_point', 2)->assertJsonPath('data.points.*.number', [1000001, 10001001]);
    $counts = array_column(getJson('/api/v1/cities')->assertOk()->json('data'), 'counts', 'code');
    expect($counts['andijan_region'])->toBe($counts['andijan'])->toBe(['rent_long' => 3, 'rent_daily' => 1, 'sale' => 1]);

    getJson('/api/v1/listings?city=andijan&deal=sale&types[]=land&renovation[]=shell')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.price.period', null);
    getJson('/api/v1/listings?city=andijan&deal=sale&types[]=land&market=new')->assertOk()->assertJsonPath('data', []);
    getJson('/api/v1/listings?city=andijan&deal=rent_daily&types[]=house', ['Accept-Language' => 'ru'])->assertOk()->assertJsonPath('data.0.price.period', '/сутки');
});

it('presents a harvested card with public copies and a masked original', function (string $locale, string $title, string $currency): void {
    UserSetting::factory()->state(['user_id' => auth()->id()])->create(['currency' => $currency]);
    HarvestedMedian::factory()->create(['value_usd' => 625]);
    $listing = ChannelListing::factory()->for(SourceChannel::factory()->state(['username' => 'fake_channel']), 'channel')
        ->create(['number' => 1000001, 'post_id' => 42, 'author_role' => 'owner', 'text' => 'Hello +998 00 123-45-67',
            'price_history' => [['at' => now()->toIso8601String(), 'price_usd' => 500]]]);
    $photos = ChannelListingPhoto::factory()->for($listing, 'listing');
    $photos->create();
    $second = $photos->ready()->create(['position' => 2]);
    $first = $photos->ready()->create(['position' => 1]);
    $response = getJson('/api/v1/listings/1000001', ['Accept-Language' => $locale])->assertOk()
        ->assertJsonPath('data.title', $title)->assertJsonPath('data.origin', 'legacy')
        ->assertJsonPath('data.is_owner', true)->assertJsonPath('data.owner_verified', false)->assertJsonPath('data.owner_self', false)
        ->assertJsonPath('data.price.usd', 500)->assertJsonPath('data.price.display', $currency === 'USD' ? '$500' : __('listings.uzs', ['amount' => $locale === 'en' ? '6,053,000' : '6 053 000'], $locale))
        ->assertJsonPath('data.author.kind', 'phone')->assertJsonPath('data.contact.has_phone', true)
        ->assertJsonPath('data.market.tone', 'good')->assertJsonPath('data.comparison.value', 625)
        ->assertJsonPath('data.source_ref.channel', 'fake_channel')->assertJsonPath('data.sources.0.url', 'https://t.me/fake_channel/42')
        ->assertJsonPath('data.original.url', 'https://t.me/fake_channel/42')->assertJsonPath('data.price_history.0.price_usd', 500)
        ->assertJsonPath('data.photos.items', [Storage::disk('public')->url($first->path).'?v=1', Storage::disk('public')->url($second->path).'?v=1']);
    assertDoesNotMatchRegularExpression('/\d/', $response->json('data.author.label'));
    expect($response->json('data.original.text'))->toStartWith('Hello');
    assertDoesNotMatchRegularExpression('/\d/', $response->json('data.original.text'));
    $json = json_encode($response->json(), JSON_THROW_ON_ERROR);
    foreach (['998001234567', '123-45-67', '** 67', $listing->author_key] as $private) {
        assertStringNotContainsString($private, $json);
    }
})->with([['ru', '2-комн. квартира, 54 м²'], ['uz', '2 xonali kvartira, 54 m²'], ['en', '2-room apartment, 54 m²']])->with(['USD', 'UZS']);

it('uses the disclosure service and offers a chat only without a phone', function (): void {
    ChannelListing::factory()->create(['number' => 1000001, 'contact_username' => 'fake_author']);
    ChannelListing::factory()->create(['number' => 1000002, 'phone' => null, 'contact_username' => 'fake_author']);
    getJson('/api/v1/listings/1000001')->assertOk()->assertJsonPath('data.contact.contact_url', null);
    $url = postJson('/api/v1/listings/1000001/contact')->assertOk()->assertJsonPath('data.phone', '+998001234567')
        ->assertJsonPath('data.phone_display', '+998 00 123-45-67')->json('data.call_url');
    expect(app(CallLinkService::class)->verify(basename($url))?->number)->toBe(1000001)
        ->and(NativeListings::source('card')->authorPhoneLabel(1000001, NativeListings::context()))->toBe('+998 ** *** ** 67');
    getJson('/api/v1/listings/1000002')->assertOk()->assertJsonPath('data.contact.contact_url', 'https://t.me/fake_author')
        ->assertJsonPath('data.author.kind', 'source');
    postJson('/api/v1/listings/1000002/contact')->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
});

it('limits an unlisted card, resolves a duplicate and refuses a purge', function (): void {
    $listing = ChannelListing::factory()->withdrawn()->create(['number' => 1000001]);
    ChannelListingPhoto::factory()->for($listing, 'listing')->ready()->create();
    ChannelListing::factory()->create(['number' => 1000002, 'merged_into_id' => $listing->id]);
    ChannelListing::factory()->create(['number' => 1000003, 'purged_at' => now()]);
    getJson('/api/v1/listings/1000002', ['Accept-Language' => 'ru'])->assertOk()->assertJsonPath('data.number', 1000001)
        ->assertJsonPath('data.status_text', 'Снято с публикации')->assertJsonPath('data.photos.items', [])
        ->assertJsonPath('data.contact.has_phone', false)->assertJsonPath('data.original.text', null)->assertJsonPath('data.original.url', null)
        ->assertJsonPath('data.location', null)->assertJsonPath('data.landmark', null)->assertJsonPath('data.sources', []);
    NativeListings::publish(['number' => 10001001, 'city' => 'andijan']);
    $batch = NativeListings::source('card')->previews([1000002, 10001001, 1000003, 1000001], NativeListings::context());
    expect(array_keys($batch))->toBe([1000002, 10001001, 1000001])->and($batch[1000002]->number)->toBe(1000001);
    getJson('/api/v1/listings/1000002?preview=1')->assertOk()->assertJsonPath('data.number', 1000001);
    getJson('/api/v1/listings/1000003')->assertNotFound();
    postJson('/api/v1/listings/1000001/contact')->assertNotFound();
    getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()->assertJsonPath('data', []);
});

it('localises a closed card without exposing a contact', function (string $status, string $locale, string $label): void {
    ChannelListing::factory()->create(['number' => 1000001, 'status' => $status, 'contact_username' => 'fake_author']);
    getJson('/api/v1/listings/1000001', ['Accept-Language' => $locale])->assertOk()
        ->assertJsonPath('data.status_text', $label)->assertJsonPath('data.author', null)
        ->assertJsonPath('data.contact.has_phone', false)->assertJsonPath('data.contact.contact_url', null);
})->with([['sold', 'en', 'Sold'], ['rented', 'uz', 'Ijaraga berilgan']]);

it('keeps harvested listings available when the cabinet is private', function (): void {
    config(['owner.public' => false]);
    NativeListings::publish(['number' => 10001001]);
    ChannelListing::factory()->create(['number' => 1000001, 'author_role' => 'agent', 'price' => null, 'price_usd' => null]);
    getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.number', 1000001)->assertJsonPath('data.0.is_owner', false)->assertJsonPath('data.0.price', null);
    getJson('/api/v1/cities')->assertOk()->assertJsonPath('data.0.counts.rent_long', 1);
});

it('uses only apartment medians for the deal sort and below-median filter', function (): void {
    HarvestedMedian::factory()->create();
    foreach ([1000001 => 600, 1000002 => 400, 1000003 => null] as $number => $price) {
        ChannelListing::factory()->create(['number' => $number, 'price_usd' => $price]);
    }
    ChannelListing::factory()->create(['number' => 1000004, 'type' => 'house', 'price_usd' => 300]);
    expect(NativeListings::walk(ListingSort::Deal, 1)['numbers'])->toBe([1000002, 1000001, 1000003]);
    getJson('/api/v1/listings/count?city=tashkent&deal=rent_long&types[]=apartment&types[]=house&below_median=true')
        ->assertOk()->assertJsonPath('data.count', 1);
});

it('reads one bounded page with one query each for photos and channels', function (): void {
    ChannelListing::factory()->count(25)->has(ChannelListingPhoto::factory()->ready(), 'photos')->create();
    DB::enableQueryLog();
    getJson('/api/v1/listings?city=tashkent&deal=rent_long&limit=20')->assertOk()->assertJsonCount(20, 'data');
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect(count($queries))->toBeLessThan(30);
    foreach (['channel_listings', 'source_channels', 'channel_listing_photos'] as $table) {
        $reads = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "'.$table.'"')));
        expect($reads)->toHaveCount(1);
        if ($table === 'channel_listings') {
            expect($reads[0])->toContain('limit 21');
            assertDoesNotMatchRegularExpression('/"phone"|"text"|select \*/', $reads[0]);
        }
    }
});

it('cuts the merged map at 5000 without cutting either count', function (): void {
    $source = Source::factory()->create();
    $channel = SourceChannel::factory()->create();
    NativeListings::publish(['number' => 10001001, 'published_at' => now()]);
    $time = now()->subHour();
    foreach (array_chunk(range(1000001, 1005001), 250) as $numbers) {
        $sources = $listings = [];
        foreach ($numbers as $number) {
            $id = (string) Str::ulid();
            $sources[] = ['id' => $id, 'source_id' => $source->id, 'external_id' => $id, 'first_seen_at' => $time, 'last_event_at' => $time];
            $listings[] = [
                'id' => $id, 'source_listing_id' => $id, 'source_channel_id' => $channel->id, 'post_id' => $number, 'number' => $number,
                'source_version' => 1, 'type' => 'apartment', 'deal' => 'rent_long', 'city' => 'tashkent', 'posted_at' => $time,
                'price_history' => '[]', 'location' => 'SRID=4326;POINT(69.2 41.3)',
            ];
        }
        DB::table('source_listings')->insert($sources);
        DB::table('channel_listings')->insert($listings);
    }

    getJson('/api/v1/listings/map?city=tashkent&deal=rent_long')->assertOk()
        ->assertJsonPath('data.total', 5002)->assertJsonPath('data.with_point', 5002)->assertJsonCount(5000, 'data.points')
        ->assertJsonPath('data.points.0.number', 10001001)->assertJsonPath('data.points.4999.number', 1000003);
});

it('answers extreme prices, areas across the globe and a forged price position', function (): void {
    ChannelListing::factory()->create(['number' => 1000001]);
    $url = '/api/v1/listings?city=tashkent&deal=rent_long';

    getJson($url.'&price_max=3000000000')->assertOk()->assertJsonCount(1, 'data');
    getJson($url.'&price_min=3000000000')->assertOk()->assertJsonCount(0, 'data');
    getJson($url.'&polygon=0,-179;0,1;10,10')->assertOk()->assertJsonCount(0, 'data');
    getJson($url.'&polygon=-80,-170;80,-170;80,170;-80,170')->assertOk()->assertJsonCount(1, 'data');
    foreach (['1.5', '1e30', '3000000000'] as $price) {
        $forged = 'm1.'.rtrim(strtr(base64_encode('{"s":"cheap","l":null,"n":['.$price.',1000001]}'), '+/', '-_'), '=');
        getJson($url.'&sort=cheap&cursor='.$forged)->assertOk()->assertJsonCount(0, 'data');
    }
    ChannelListing::query()->update(['price_usd' => 2_147_483_647]);
    getJson($url.'&price_min=3000000000')->assertOk()->assertJsonCount(0, 'data');
});

it('cuts an area at the borders of the box and does not bend it', function (): void {
    $points = fn (array $pairs): array => array_map(fn (array $pair): GeoPoint => new GeoPoint((float) $pair[0], (float) $pair[1]), $pairs);
    $inside = $points([[41, 69], [42, 69], [42, 70]]);

    expect(ChannelGeometry::clip($inside))->toEqual($inside)
        // West and north of the country: moving its corners to the box would cover Nukus.
        ->and(ChannelGeometry::clip($points([[36, 40], [60, 40], [60, 70]])))->toBe([])
        ->and(ChannelGeometry::clip($points([[40, 60], [40, 80], [42, 80], [42, 60]])))
        ->toEqualCanonicalizing($points([[40, 60], [40, 75], [42, 75], [42, 60]]));
});

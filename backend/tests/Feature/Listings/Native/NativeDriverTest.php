<?php

use App\Enums\ContactMode;
use App\Enums\ListingOrigin;
use App\Enums\ListingSort;
use App\Enums\SourceDriver;
use App\Events\Delivery\DeliveryDue;
use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Jobs\Radar\PollFilterSet;
use App\Models\HarvestedMedian;
use App\Models\HiddenListing;
use App\Models\ListingMark;
use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Services\Listings\CallLinkService;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\MergeCursor;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Legacy\LegacyFeedCursor;
use App\Services\Sources\Native\NativeListingDriver;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Rendering\ListingCardRenderer;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\NativeListings;
use Tests\Support\RequestFixtures;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-26 12:00:00');
    config(['owner.public' => true, 'sources.native_stubs' => false]);
    $this->artisan('reference:load')->assertSuccessful();
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::globally()->activate('source.cities', ['everyone' => 'native']);
    NativeListings::onNative();
    Feature::flushCache();
    $this->seeker = RequestFixtures::seeker();
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
});

it('walks the HTTP feed once in the effective order and ends on a full last page', function (ListingSort $sort, ListingSort $effective, array $order): void {
    NativeListings::publish(['number' => 10001001, 'published_at' => now()->subHour(), 'price' => 500, 'price_usd' => 500, 'shown_location' => new GeoPoint(41.32, 69.2797)]);
    NativeListings::publish(['number' => 10001002, 'published_at' => now()->subHours(5), 'price' => 300, 'price_usd' => 300, 'shown_location' => new GeoPoint(41.34, 69.2797)]);
    NativeListings::publish(['number' => 10001003, 'published_at' => now()->subHours(3), 'price' => 500, 'price_usd' => 500, 'shown_location' => new GeoPoint(41.33, 69.2797)]);
    NativeListings::publish(['number' => 10001004, 'published_at' => now()->subHours(3), 'price' => 600, 'price_usd' => 600, 'shown_location' => null]);
    $url = "/api/v1/listings?city=tashkent&deal=rent_long&sort={$sort->value}&limit=2";

    $first = $this->getJson($url)->assertOk()->assertJsonPath('meta.source', 'native')->assertJsonCount(2, 'data');
    $cursor = $first->json('meta.next_cursor');
    expect($cursor)->toStartWith('m1.');
    $position = MergeCursor::decode($cursor);
    expect($position?->sort)->toBe($effective)
        ->and($position->legacy)->toBeNull();

    $last = $this->getJson($url.'&cursor='.$cursor)->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('meta.next_cursor', null);

    expect(array_column([...$first->json('data'), ...$last->json('data')], 'number'))->toBe($order);
})->with([
    'new' => [ListingSort::New, ListingSort::New, [10001001, 10001004, 10001003, 10001002]],
    'cheap' => [ListingSort::Cheap, ListingSort::Cheap, [10001002, 10001003, 10001001, 10001004]],
    'expensive' => [ListingSort::Expensive, ListingSort::Expensive, [10001004, 10001003, 10001001, 10001002]],
    'center' => [ListingSort::Center, ListingSort::Center, [10001001, 10001003, 10001002, 10001004]],
    'deal without reference medians' => [ListingSort::Deal, ListingSort::New, [10001001, 10001004, 10001003, 10001002]],
    'ppm on rent' => [ListingSort::Ppm, ListingSort::New, [10001001, 10001004, 10001003, 10001002]],
]);

it('pages the sorts the HTTP normaliser replaces for native rentals', function (ListingSort $sort, array $order): void {
    HarvestedMedian::factory()->create();
    NativeListings::publish(['number' => 10001001, 'price' => 300, 'price_usd' => 300]);
    NativeListings::publish(['number' => 10001002, 'price' => 600, 'price_usd' => 600]);
    NativeListings::publish(['number' => 10001003, 'rooms' => 3, 'published_at' => now()->subHour()]);

    expect(NativeListings::walk($sort, 1)['pages'])->toBe($order);
})->with([
    'deal puts a missing median last' => [ListingSort::Deal, [[10001001], [10001002], [10001003]]],
    'ppm has no keys' => [ListingSort::Ppm, [[10001003], [10001002], [10001001]]],
]);

it('includes arrivals only when they sort after the last item delivered', function (): void {
    NativeListings::publish(['number' => 10001001, 'price' => 300, 'price_usd' => 300]);
    NativeListings::publish(['number' => 10001002, 'price' => 500, 'price_usd' => 500]);
    $first = NativeListings::page(ListingSort::Cheap, limit: 1);
    expect(NativeListings::numbers($first->items))->toBe([10001001]);

    $this->travelTo(now()->addMinute());
    NativeListings::publish(['number' => 10001003, 'price' => 400, 'price_usd' => 400]);
    NativeListings::publish(['number' => 10001004, 'price' => 200, 'price_usd' => 200]);
    $last = NativeListings::page(ListingSort::Cheap, $first->nextCursor);

    expect(NativeListings::numbers($last->items))->toBe([10001003, 10001002])
        ->and($last->nextCursor)->toBeNull();
});

it('ends quietly on a cursor that cannot resume the native stream', function (string $cursor): void {
    NativeListings::publish();

    $page = NativeListings::page(ListingSort::New, $cursor);

    expect($page->items)->toBe([])->and($page->nextCursor)->toBeNull();
})->with([
    'legacy alone' => fn (): string => (new LegacyFeedCursor(null, 1))->encode(),
    'garbage' => 'm1.!!!',
    'another sort' => fn (): string => (new MergeCursor(ListingSort::Cheap, null, []))->encode(),
    'native stream ended' => fn (): string => (new MergeCursor(ListingSort::New, new LegacyFeedCursor('p2', 0), null))->encode(),
]);

it('continues a mixed cursor at its native position and drops the legacy state', function (): void {
    foreach ([10001001, 10001002, 10001003] as $number) {
        NativeListings::publish(['number' => $number]);
    }
    $cursor = new MergeCursor(ListingSort::Cheap, new LegacyFeedCursor('p2', 3), [450.0, 10001003]);

    $page = NativeListings::page(ListingSort::Cheap, $cursor->encode(), 1);

    expect(NativeListings::numbers($page->items))->toBe([10001002])
        ->and($page->nextCursor)->toBe((new MergeCursor(ListingSort::Cheap, null, [450.0, 10001002]))->encode());
});

it('counts all matches, recent arrivals and the last week, including matches without a map pin', function (): void {
    NativeListings::publish(['number' => 10001001, 'published_at' => now()->subHour()]);
    NativeListings::publish(['number' => 10001002, 'published_at' => now()->subDays(3), 'shown_location' => null]);
    NativeListings::publish(['number' => 10001003, 'published_at' => now()->subDays(10)]);
    NativeListings::publish(['number' => 10001004, 'city' => 'samarkand']);
    $query = 'city=tashkent&deal=rent_long';
    $since = now()->subDay()->getTimestamp();

    $this->getJson("/api/v1/listings/count?{$query}")->assertOk()->assertJsonPath('meta.source', 'native')->assertJsonPath('data.count', 3);
    $this->getJson("/api/v1/listings/new?{$query}&since={$since}")->assertOk()->assertJsonPath('meta.source', 'native')->assertJsonPath('data.count', 1);
    $this->getJson("/api/v1/listings/flow?{$query}")->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.week', 2)->assertJsonPath('data.days', 7)->assertJsonPath('data.options', []);
    $map = $this->getJson("/api/v1/listings/map?{$query}")->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.total', 3)->assertJsonPath('data.with_point', 2);

    expect(array_column($map->json('data.points'), 'number'))->toEqualCanonicalizing([10001001, 10001003]);
});

it('takes a pin the viewer hid out of the map and of both its totals', function (): void {
    NativeListings::publish(['number' => 10001001]);
    NativeListings::publish(['number' => 10001002]);
    NativeListings::publish(['number' => 10001003, 'shown_location' => null]);
    HiddenListing::factory()->for($this->seeker)->create(['listing_number' => 10001001]);

    $map = $this->getJson('/api/v1/listings/map?city=tashkent&deal=rent_long')->assertOk()
        ->assertJsonPath('data.total', 2)->assertJsonPath('data.with_point', 1);

    expect(array_column($map->json('data.points'), 'number'))->toBe([10001002]);
});

it('includes Andijan city in a search of the whole region', function (): void {
    NativeListings::publish(['number' => 10001001, 'city' => 'andijan', 'district_code' => null]);
    NativeListings::publish(['number' => 10001002]);

    $this->getJson('/api/v1/listings?city=andijan_region&deal=rent_long')->assertOk()
        ->assertJsonPath('meta.source', 'native')->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', 10001001);
});

it('serves an owner card and its preview on native', function (): void {
    NativeListings::publish(['number' => 10001001, 'description' => 'Sunny apartment']);

    $this->getJson('/api/v1/listings/10001001')->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.number', 10001001)->assertJsonPath('data.owner.description', 'Sunny apartment');
    $this->getJson('/api/v1/listings/10001001?preview=1')->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.number', 10001001)->assertJsonPath('data.origin', 'native')->assertJsonMissingPath('data.owner');
});

it('answers 404 not_found below the floor even for a stored row and omits it from previews', function (): void {
    $below = ListingNumber::floor() - 1;
    NativeListings::publish(['number' => $below]);
    NativeListings::publish(['number' => ListingNumber::floor()]);
    $context = NativeListings::context(user: $this->seeker);
    $source = NativeListings::source('card', $context);

    $this->getJson("/api/v1/listings/{$below}")->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->getJson("/api/v1/listings/{$below}?preview=1")->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(array_keys($source->previews([$below, ListingNumber::floor()], $context)))->toBe([ListingNumber::floor()])
        ->and(fn () => $source->hasContact($below, $context))->toThrow(SourceNotFound::class)
        ->and(fn () => $source->authorPhoneLabel($below, $context))->toThrow(SourceNotFound::class)
        ->and(fn () => $source->contact($below, $context))->toThrow(SourceNotFound::class)
        ->and(fn () => $source->translation($below, $context))->toThrow(SourceNotFound::class);
});

it('answers 404 for both withdrawals and takedowns but only counts the withdrawal as a source call', function (): void {
    NativeListings::publish(['number' => 10001001, 'withdrawn_at' => now()]);
    NativeListings::publish(['number' => 10001002]);
    ListingMark::factory()->create(['listing_number' => 10001002, 'rented_at' => null, 'taken_down_at' => now()]);

    $this->getJson('/api/v1/listings/10001002')->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(app(BotMetrics::class)->read('source_calls_total'))->toBe([]);

    $this->getJson('/api/v1/listings/10001001')->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(app(BotMetrics::class)->read('source_calls_total'))->toBe(['feature=source.listings.card,result=not_found' => 1]);
});

it('issues the phone contact through the API while the driver discloses nothing', function (): void {
    RequestFixtures::listing(['number' => 10001001, 'contact_mode' => ContactMode::Phone]);
    $context = NativeListings::context(user: $this->seeker);
    $driver = app(NativeListingDriver::class);

    $url = $this->postJson('/api/v1/listings/10001001/contact')->assertOk()->assertJsonPath('meta.source', 'native')->json('data.call_url');

    expect($url)->toStartWith(CallLinkService::base().'/call/')
        ->and(app(CallLinkService::class)->verify(basename($url))?->number)->toBe(10001001)
        ->and($driver->hasContact(10001001, $context))->toBeFalse()
        ->and($driver->authorPhoneLabel(10001001, $context))->toBeNull()
        ->and(fn () => $driver->contact(10001001, $context))->toThrow(ContactUnavailable::class)
        ->and(fn () => $driver->translation(10001001, $context))->toThrow(SourceNotFound::class);
});

it('empties every search and answers 404 for owner listings when public access is off', function (): void {
    RequestFixtures::listing(['number' => 10001001, 'contact_mode' => ContactMode::Phone]);
    config(['owner.public' => false]);
    $query = 'city=tashkent&deal=rent_long';
    $context = NativeListings::context(user: $this->seeker);

    $this->getJson("/api/v1/listings?{$query}")->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.next_cursor', null);
    $this->getJson("/api/v1/listings/count?{$query}")->assertOk()->assertJsonPath('data.count', 0);
    $this->getJson("/api/v1/listings/new?{$query}&since=0")->assertOk()->assertJsonPath('data.count', 0);
    $this->getJson("/api/v1/listings/flow?{$query}")->assertOk()->assertJsonPath('data.week', 0)->assertJsonPath('data.options', []);
    $this->getJson("/api/v1/listings/map?{$query}")->assertOk()->assertJsonPath('data.points', [])
        ->assertJsonPath('data.total', 0)->assertJsonPath('data.with_point', 0);
    $this->getJson('/api/v1/listings/10001001')->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->getJson('/api/v1/listings/10001001?preview=1')->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->postJson('/api/v1/listings/10001001/contact')->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(NativeListings::source('card', $context)->previews([10001001], $context))->toBe([]);
});

it('plans only the owner listing published after the radar baseline', function (): void {
    Event::fake([DeliveryDue::class]);
    config(['radar.matching_enabled' => true, 'radar.require_chat' => false]);
    $radar = Radar::factory()->filters(['price_max' => 700])->create();
    $set = RadarFilterSet::factory()->filters(['price_max' => 700])->create();
    NativeListings::publish(['number' => 10001001, 'published_at' => now()->subHour()]);

    app()->call([new PollFilterSet($set->key), 'handle']);
    expect($set->fresh()->seen_numbers)->toBe([10001001])
        ->and(RadarOutboxItem::query()->count())->toBe(0);

    $this->travelTo(now()->addMinutes(5));
    NativeListings::publish(['number' => 10001002, 'published_at' => now()->subMinutes(2)]);
    app()->call([new PollFilterSet($set->key), 'handle']);

    $planned = RadarOutboxItem::query()->sole();
    expect($planned->listing_number)->toBe(10001002)->and($planned->radar_id)->toBe($radar->id);
    Event::assertDispatched(DeliveryDue::class, fn (DeliveryDue $event): bool => $event->userId === $radar->user_id);
});

it('builds the bot card from the native listing for the viewer', function (): void {
    NativeListings::publish(['number' => 10001001, 'description' => 'Sunny apartment']);

    $card = app(ListingCardDataFactory::class)->for($this->seeker, 10001001, 'ru')->card;

    expect($card?->number)->toBe(10001001)
        ->and($card->metaSource)->toBe(SourceDriver::Native)
        ->and($card->origin)->toBe(ListingOrigin::Native)
        ->and(app(ListingCardRenderer::class)->renderAs($card, false)->html)->toContain('Sunny apartment');
});

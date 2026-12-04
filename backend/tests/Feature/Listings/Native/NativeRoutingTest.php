<?php

use App\Enums\ContactMode;
use App\Events\Listings\ContactDisclosed;
use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Services\Listings\OwnerListingMerge;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\LegacyListingsHttp;
use Tests\Support\NativeListings;
use Tests\Support\RequestFixtures;

/*
 * WP-86, test 11: the per-number methods route by `ListingNumber::isNative()` alone — a native number never reaches
 * legacy, a legacy number never reads `owner_listings`; the merge refuses a native contact and translation, while
 * `POST /listings/{number}/contact` of an active native listing answers through WP-85's branch; the per-number answers
 * of a native number say `meta.source: native`; share keeps its own `native`.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    NativeListings::onLegacy();
    LegacyListingsHttp::fake();
});

/** @return list<string> the paths of the requests sent to legacy */
function routingLegacyPaths(): array
{
    return array_values(array_map(
        fn (array $pair): string => LegacyListingsHttp::path($pair[0]),
        array_filter(Http::recorded()->all(), fn (array $pair): bool => str_starts_with($pair[0]->url(), LegacyListingsHttp::BASE)),
    ));
}

/**
 * The SQL of every query `$read` runs.
 *
 * @return list<string>
 */
function routingQueries(Closure $read): array
{
    $queries = new ArrayObject;
    DB::listen(function ($query) use ($queries): void {
        $queries[] = $query->sql;
    });
    $read();

    return $queries->getArrayCopy();
}

it('never sends a native number\'s card, preview, previews, contact or translation to legacy', function (): void {
    NativeListings::publish(['number' => 10000301]);
    $context = NativeListings::context();

    NativeListings::source('card', $context)->details(10000301, $context);
    NativeListings::source('card', $context)->preview(10000301, $context);
    NativeListings::source('card', $context)->previews([10000301, 10000399], $context);
    expect(fn () => NativeListings::source('contact', $context)->contact(10000301, $context))->toThrow(ContactUnavailable::class)
        ->and(fn () => NativeListings::source('translation', $context)->translation(10000301, $context))->toThrow(SourceNotFound::class)
        ->and(NativeListings::source('contact', $context)->hasContact(10000301, $context))->toBeFalse()
        ->and(NativeListings::source('contact', $context)->authorPhoneLabel(10000301, $context))->toBeNull()
        ->and(routingLegacyPaths())->toBe([]);
});

it('never reads owner_listings for a legacy number', function (): void {
    $context = NativeListings::context();
    $source = NativeListings::source('card', $context);

    $queries = routingQueries(function () use ($source, $context): void {
        $source->details(100001, $context);
        $source->preview(100001, $context);
        $source->previews([100001, 100002], $context);
    });

    expect(implode("\n", $queries))->not->toContain('owner_listings')
        ->and(routingLegacyPaths())->not->toBe([]);
});

it('splits previews by kind and keeps the order asked', function (): void {
    NativeListings::publish(['number' => 10000301]);
    $context = NativeListings::context();

    $previews = NativeListings::source('card', $context)->previews([100002, 10000301, 100001, 10000399], $context);

    expect(array_keys($previews))->toBe([100002, 10000301, 100001]);
});

it('answers the card and the preview of a native number with meta.source native, of a legacy number with legacy', function (): void {
    NativeListings::publish(['number' => 10000301]);
    Sanctum::actingAs(RequestFixtures::seeker(), ['app:read', 'app:write']);

    $this->getJson('/api/v1/listings/10000301')->assertOk()->assertJsonPath('meta.source', 'native');
    $this->getJson('/api/v1/listings/10000301?preview=1')->assertOk()->assertJsonPath('meta.source', 'native');
    $this->getJson('/api/v1/listings/100001')->assertOk()->assertJsonPath('meta.source', 'legacy');
});

it('discloses a phone-mode native listing through WP-85\'s branch, with meta.source native', function (): void {
    Event::fake([ContactDisclosed::class]);
    RequestFixtures::listing(['number' => 10000302, 'contact_mode' => ContactMode::Phone]);
    Sanctum::actingAs(RequestFixtures::seeker(), ['app:read', 'app:write']);

    $this->postJson('/api/v1/listings/10000302/contact')->assertOk()
        ->assertJsonPath('data.phone', '+998901234567')
        ->assertJsonPath('meta.source', 'native');
    Event::assertDispatched(ContactDisclosed::class, fn (ContactDisclosed $event): bool => $event->number === 10000302 && $event->origin === 'native');
    expect(routingLegacyPaths())->toBe([]);
});

it('answers the translation of a native number with 404 not_found, without a call to legacy', function (): void {
    NativeListings::publish(['number' => 10000301]);
    Sanctum::actingAs(RequestFixtures::seeker(), ['app:read', 'app:write']);

    $this->postJson('/api/v1/listings/10000301/translation', ['lang' => 'en'])->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(routingLegacyPaths())->toBe([]);
});

it('gives driverFor() native only for a native number through the merge', function (): void {
    $context = NativeListings::context();
    $merged = app(SourceManager::class)->listings('source.listings.card', $context);

    expect(OwnerListingMerge::driverFor($merged, 10000301)->value)->toBe('native')
        ->and(OwnerListingMerge::driverFor($merged, 100001)->value)->toBe('legacy');

    Feature::globally()->activate('source.listings.card', ['everyone' => 'stub']);
    $stub = app(SourceManager::class)->listings('source.listings.card', $context);

    expect(OwnerListingMerge::driverFor($stub, 10000001)->value)->toBe('stub');
});

it('keeps share\'s own meta.source native for a native number on the legacy driver', function (): void {
    config(['telegram.bot.token' => '123456:share-test-token', 'telegram.bot.username' => 'homi_share_test_bot']);
    Http::fake(['api.telegram.org/*' => fn (Request $request): PromiseInterface => Factory::response(['ok' => true, 'result' => ['id' => 'prepared-1', 'expiration_date' => now()->addHour()->getTimestamp()]])]);
    NativeListings::publish(['number' => 10000301]);
    Sanctum::actingAs(RequestFixtures::seeker(), ['app:read', 'app:write']);

    $this->postJson('/api/v1/listings/10000301/share')->assertOk()
        ->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.prepared_message_id', 'prepared-1');
    expect(routingLegacyPaths())->toBe([]);
});

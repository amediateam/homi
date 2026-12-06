<?php

use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\ShownPoint;
use App\Services\Sources\Data\GeoPoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;

/*
 * WP-86, test 12 (SEC-REQ-052 acceptance): shrinking polygons around a native listing find it only while they hold its
 * shown point, never by its true point; the true point lies at most 491 m from the shown point, inside the card's
 * 500 m circle; the feed, the map, the card and the preview never carry the true coordinates.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
    NativeListings::legacyFeed([]);
    Sanctum::actingAs(User::factory()->create(), ['app:read']);

    $true = new GeoPoint(41.2934567, 69.2456789);
    $owner = null;
    $shown = null;

    foreach (range(1, 200) as $_) {
        $owner = User::factory()->create();
        $shown = ShownPoint::for($owner->id, $true);

        if (ShownPoint::metres($true, $shown) >= 100 && ! shownLeakSharesDigits($true, $shown)) {
            break;
        }
    }

    $this->true = $true;
    $this->shown = $shown;
    $this->listing = OwnerListing::factory()->active()->for($owner)->create([
        'number' => 10000501, 'location' => $true, 'shown_location' => $shown,
    ]);
});

/** A square of half-side `$metres` around `$centre`, as the polygon parameter (five decimals). */
function shownLeakSquare(GeoPoint $centre, float $metres): string
{
    $dLat = $metres / 111_195.0;
    $dLon = $metres / (111_195.0 * cos(deg2rad($centre->lat)));
    $corners = [[-1, -1], [-1, 1], [1, 1], [1, -1]];

    return implode(';', array_map(fn (array $c): string => sprintf('%.5f,%.5f', $centre->lat + $c[0] * $dLat, $centre->lon + $c[1] * $dLon), $corners));
}

/**
 * Whether a written form of the shown point holds a form of the true point the test looks for (the full value, five
 * or four decimals): a shown point 100 m away along one axis can keep the other axis's first decimals, and the test
 * would then see a leak that is not one.
 */
function shownLeakSharesDigits(GeoPoint $true, GeoPoint $shown): bool
{
    foreach ([[$true->lat, $shown->lat], [$true->lon, $shown->lon]] as [$t, $s]) {
        foreach ([(string) $t, sprintf('%.5f', $t), sprintf('%.4f', $t)] as $needle) {
            foreach ([(string) $s, sprintf('%.6f', $s), sprintf('%.5f', $s), sprintf('%.4f', $s)] as $hay) {
                if (str_contains($hay, $needle)) {
                    return true;
                }
            }
        }
    }

    return false;
}

/** Whether the square of `shownLeakSquare()` holds `$point`, by its own rounded corners. */
function shownLeakHolds(GeoPoint $centre, float $metres, GeoPoint $point): bool
{
    $dLat = $metres / 111_195.0;
    $dLon = $metres / (111_195.0 * cos(deg2rad($centre->lat)));

    return $point->lat >= round($centre->lat - $dLat, 5) && $point->lat <= round($centre->lat + $dLat, 5)
        && $point->lon >= round($centre->lon - $dLon, 5) && $point->lon <= round($centre->lon + $dLon, 5);
}

/** @return array{feed: bool, map: bool} whether the native number is in the feed and on the map of the polygon */
function shownLeakFound(string $polygon): array
{
    $query = 'city=tashkent&deal=rent_long&polygon='.urlencode($polygon);
    $feed = test()->getJson("/api/v1/listings?{$query}")->assertOk()->json('data');
    $map = test()->getJson("/api/v1/listings/map?{$query}")->assertOk()->json('data.points');

    return [
        'feed' => in_array(10000501, array_column($feed, 'number'), true),
        'map' => in_array(10000501, array_column($map, 'number'), true),
    ];
}

it('keeps the shown point within 491 m of the true point, inside the card\'s 500 m circle', function (): void {
    $distance = ShownPoint::metres($this->true, $this->shown);

    expect($distance)->toBeGreaterThanOrEqual(100.0)->toBeLessThanOrEqual(491.0);
    $this->getJson('/api/v1/listings/10000501')->assertOk()->assertJsonPath('data.geo_radius_m', 500);
});

it('finds the listing in a shrinking square around the shown point every time', function (float $metres): void {
    expect(shownLeakFound(shownLeakSquare($this->shown, $metres)))->toBe(['feed' => true, 'map' => true]);
})->with([2000.0, 800.0, 300.0, 100.0, 30.0, 10.0]);

it('finds the listing in a shrinking square around the true point only while the square holds the shown point', function (): void {
    $answers = [];

    foreach ([2000.0, 800.0, 491.0, 300.0, 150.0, 60.0, 20.0, 5.0] as $metres) {
        $holds = shownLeakHolds($this->true, $metres, $this->shown);
        $answers[] = $holds;

        expect(shownLeakFound(shownLeakSquare($this->true, $metres)))->toBe(['feed' => $holds, 'map' => $holds]);
    }

    expect($answers)->toContain(true)->toContain(false);
});

it('never carries the true coordinates in the feed, the map, the card or the preview', function (): void {
    $answers = implode("\n", [
        $this->getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()->getContent(),
        $this->getJson('/api/v1/listings/map?city=tashkent&deal=rent_long')->assertOk()->getContent(),
        $this->getJson('/api/v1/listings/10000501')->assertOk()->getContent(),
        $this->getJson('/api/v1/listings/10000501?preview=1')->assertOk()->getContent(),
    ]);

    foreach ([$this->true->lat, $this->true->lon] as $coordinate) {
        foreach ([(string) $coordinate, sprintf('%.5f', $coordinate), sprintf('%.4f', $coordinate)] as $form) {
            expect($answers)->not->toContain($form);
        }
    }

    expect($answers)->toContain(substr((string) $this->shown->lat, 0, 8))->toContain(substr((string) $this->shown->lon, 0, 8));
});

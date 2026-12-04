<?php

use App\Services\Listings\Native\NativeGeometry;
use App\Services\Sources\Data\GeoPoint;

/*
 * WP-86: the polygon rule the feed and WP-84's demand count share, and the distance of `center_km`.
 */

/** @return list<GeoPoint> */
function geometrySquare(): array
{
    return [new GeoPoint(41.0, 69.0), new GeoPoint(41.0, 69.2), new GeoPoint(41.2, 69.2), new GeoPoint(41.2, 69.0)];
}

/** @return list<GeoPoint> */
function geometryCircle(int $vertices = 40, float $radius = 0.01): array
{
    return array_map(
        fn (int $i): GeoPoint => new GeoPoint(41.3 + $radius * sin(2 * M_PI * $i / $vertices), 69.28 + $radius * cos(2 * M_PI * $i / $vertices)),
        range(0, $vertices - 1),
    );
}

it('holds a point inside a polygon', function (): void {
    expect(NativeGeometry::contains(new GeoPoint(41.1, 69.1), geometrySquare()))->toBeTrue()
        ->and(NativeGeometry::contains(new GeoPoint(41.19, 69.01), geometrySquare()))->toBeTrue();
});

it('does not hold a point outside a polygon', function (GeoPoint $point): void {
    expect(NativeGeometry::contains($point, geometrySquare()))->toBeFalse();
})->with([
    'north' => [new GeoPoint(41.3, 69.1)],
    'south' => [new GeoPoint(40.9, 69.1)],
    'east' => [new GeoPoint(41.1, 69.3)],
    'west' => [new GeoPoint(41.1, 68.9)],
    'far away' => [new GeoPoint(-10.0, 120.0)],
]);

it('answers for a point on a vertex or an edge without failing', function (GeoPoint $point): void {
    expect(NativeGeometry::contains($point, geometrySquare()))->toBeBool();
})->with([
    'a vertex' => [new GeoPoint(41.0, 69.0)],
    'the opposite vertex' => [new GeoPoint(41.2, 69.2)],
    'an edge' => [new GeoPoint(41.1, 69.0)],
]);

it('reads the polygon whichever way it runs', function (): void {
    $reversed = array_reverse(geometrySquare());

    expect(NativeGeometry::contains(new GeoPoint(41.1, 69.1), $reversed))->toBeTrue()
        ->and(NativeGeometry::contains(new GeoPoint(41.3, 69.1), $reversed))->toBeFalse();
});

it('reads a concave polygon', function (): void {
    $arrow = [new GeoPoint(41.0, 69.0), new GeoPoint(41.4, 69.0), new GeoPoint(41.2, 69.1), new GeoPoint(41.4, 69.2), new GeoPoint(41.0, 69.2)];

    expect(NativeGeometry::contains(new GeoPoint(41.05, 69.1), $arrow))->toBeTrue()
        ->and(NativeGeometry::contains(new GeoPoint(41.35, 69.1), $arrow))->toBeFalse();
});

it('reads a polygon of 40 vertices', function (): void {
    $circle = geometryCircle();

    expect($circle)->toHaveCount(40)
        ->and(NativeGeometry::contains(new GeoPoint(41.3, 69.28), $circle))->toBeTrue()
        ->and(NativeGeometry::contains(new GeoPoint(41.305, 69.285), $circle))->toBeTrue()
        ->and(NativeGeometry::contains(new GeoPoint(41.32, 69.28), $circle))->toBeFalse()
        ->and(NativeGeometry::contains(new GeoPoint(41.3, 69.30), $circle))->toBeFalse();
});

it('holds nothing in a polygon without vertices', function (): void {
    expect(NativeGeometry::contains(new GeoPoint(41.1, 69.1), []))->toBeFalse();
});

it('measures the great-circle distance in km', function (): void {
    // Great circle on the 6371 km sphere: about 269 km (the straight line is longer than the 266 first assumed).
    $tashkent = new GeoPoint(41.3111, 69.2797);
    $samarkand = new GeoPoint(39.6542, 66.9597);

    expect(NativeGeometry::km($tashkent, $samarkand))->toEqualWithDelta(269.1, 0.5)
        ->and(NativeGeometry::km($samarkand, $tashkent))->toEqualWithDelta(NativeGeometry::km($tashkent, $samarkand), 1e-9)
        ->and(NativeGeometry::km(new GeoPoint(41.3, 69.28), new GeoPoint(41.309, 69.28)))->toEqualWithDelta(1.0, 0.01)
        ->and(NativeGeometry::km($tashkent, $tashkent))->toBe(0.0);
});

<?php

use App\Models\OwnerListing;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Support\Facades\DB;

/*
 * WP-84, "Tables": the true and the shown point are `geography(Point,4326)` columns, written as EWKT by `GeoPointCast`
 * and read back from PostgreSQL's EWKB; the true point keeps its 5 decimals.
 */

it('round-trips a point at 5 decimals through the geography columns', function (): void {
    $listing = OwnerListing::factory()->create([
        'location' => new GeoPoint(41.31108, 69.27974),
        'shown_location' => new GeoPoint(41.312345678, 69.281234567),
    ]);

    $fresh = OwnerListing::query()->findOrFail($listing->id);
    $types = DB::selectOne('select ST_GeometryType(location::geometry) as type, ST_SRID(location::geometry) as srid, ST_Y(location::geometry) as lat, ST_X(location::geometry) as lon from owner_listings where id = ?', [$listing->id]);

    expect($fresh->location)->toEqual(new GeoPoint(41.31108, 69.27974))
        ->and($fresh->shown_location?->lat)->toEqualWithDelta(41.312345678, 1e-9)
        ->and($fresh->shown_location?->lon)->toEqualWithDelta(69.281234567, 1e-9)
        ->and($types->type)->toBe('ST_Point')
        ->and((int) $types->srid)->toBe(4326)
        ->and((float) $types->lat)->toBe(41.31108)
        ->and((float) $types->lon)->toBe(69.27974);
});

it('stores a cleared point as null', function (): void {
    $listing = OwnerListing::factory()->filled()->create();
    $listing->forceFill(['location' => null, 'shown_location' => null])->save();

    expect(OwnerListing::query()->findOrFail($listing->id)->location)->toBeNull()
        ->and(DB::table('owner_listings')->where('id', $listing->id)->value('shown_location'))->toBeNull();
});

it('indexes the shown point with GiST and the listed rows by city and status', function (): void {
    $indexes = collect(DB::select("select indexname, indexdef from pg_indexes where tablename = 'owner_listings'"))->pluck('indexdef', 'indexname');

    expect($indexes['owner_listings_shown_location_gist'] ?? '')->toContain('USING gist (shown_location)')
        ->and($indexes['owner_listings_listed_city_status_index'] ?? '')->toContain("WHERE (((status)::text = 'active'::text) AND (held_at IS NULL) AND (withdrawn_at IS NULL))");
});

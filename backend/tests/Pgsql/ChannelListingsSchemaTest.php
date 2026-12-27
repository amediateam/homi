<?php

use App\Models\ChannelListing;
use App\Services\Intake\ChannelNumbers;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

it('gives numbers from the sequence and finds a listing by its point', function (): void {
    $numbers = app(ChannelNumbers::class);
    $first = $numbers->next();
    $listing = ChannelListing::factory()->create(['number' => $numbers->next()]);

    expect($listing->number)->toBe($first + 1)
        ->and($first)->toBeGreaterThanOrEqual(Config::integer('intake.number_start'))
        ->and($listing->number)->toBeLessThan(Config::integer('owner.native_number_floor'))
        ->and($listing->fresh()?->location?->lat)->toBe(41.2856)
        ->and(ChannelListing::query()->whereRaw('ST_DWithin(location, ST_SetSRID(ST_MakePoint(69.2034, 41.2856), 4326)::geography, 10)')->count())->toBe(1);
});

it('has the partial indexes of the feed and the index of the points', function (): void {
    $indexes = DB::table('pg_indexes')->where('tablename', 'channel_listings')->pluck('indexdef', 'indexname');

    expect($indexes['channel_listings_feed_index'])->toContain('posted_at DESC', "'active'")
        ->and($indexes['channel_listings_price_index'])->toContain('price_usd')
        ->and($indexes['channel_listings_location_gist'])->toContain('gist');
});

<?php

use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use App\Services\Intake\ChannelNumbers;
use App\Services\Listings\ListingNumber;
use Illuminate\Support\Facades\DB;

it('numbers channel listings below the owners\' numbers and keeps the text and phone encrypted', function (): void {
    $numbers = app(ChannelNumbers::class);
    $first = ChannelListing::factory()->create(['number' => $numbers->next()]);

    // Not the first number itself: a sequence of PostgreSQL keeps what other tests took.
    expect($first->number)->toBeGreaterThanOrEqual(1_000_000)
        ->and($numbers->next())->toBe($first->number + 1)
        ->and(ListingNumber::isNative($first->number))->toBeFalse()
        ->and($first->fresh()->phone)->toBe('+998001234567')
        ->and(DB::table('channel_listings')->value('phone'))->not->toContain('998001234567')
        ->and(DB::table('channel_listings')->value('text'))->not->toContain('123-45-67')
        ->and($first->toArray())->not->toHaveKeys(['phone', 'text', 'author_key']);
});

it('lists only active listings that repeat no other', function (): void {
    $listed = ChannelListing::factory()->create();
    ChannelListing::factory()->withdrawn()->create();
    ChannelListing::factory()->create(['merged_into_id' => $listed->id]);
    ChannelListingPhoto::factory()->ready()->for($listed, 'listing')->create();

    expect(ChannelListing::query()->whereListed()->pluck('number')->all())->toBe([$listed->number])
        ->and($listed->photos()->count())->toBe(1);
});

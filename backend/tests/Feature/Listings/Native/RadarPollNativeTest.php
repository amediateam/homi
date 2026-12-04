<?php

use App\Enums\ListingSort;
use App\Enums\OwnerListingStatus;
use App\Events\Delivery\DeliveryDue;
use App\Jobs\Radar\PollFilterSet;
use App\Models\OwnerListing;
use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Services\Delivery\DeliveryEligibility;
use App\Services\Listings\ListingPointer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;

/*
 * WP-86, test 16: the poll of WP-46 reads the feed through the merge, so a native listing published between two polls
 * is new to the next one and is planned for the radar of the search; a paused listing and every native listing while
 * `owner.public` is off are not. The feed is on the legacy driver, answered by a synthetic page of old listings.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    Event::fake([DeliveryDue::class]);
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000, 'radar.matching_enabled' => true, 'radar.require_chat' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
    NativeListings::legacyFeed([
        NativeListings::legacyItem(100401, ListingSort::New, now()->subDays(1)->getTimestamp()),
        NativeListings::legacyItem(100402, ListingSort::New, now()->subDays(2)->getTimestamp()),
    ]);
    $this->radar = Radar::factory()->filters(['price_max' => 700, 'posted_days' => 3])->create();
    $this->set = RadarFilterSet::factory()->filters(['price_max' => 700])->create(['next_poll_at' => now()->addMinutes(5)]);
});

/** Runs the poll of the set as a worker would, after the queue handed it over. */
function pollNativeSet(RadarFilterSet $set): void
{
    app()->call([new PollFilterSet($set->key), 'handle']);
}

/** @return list<int> the listing numbers of the outbox, in the order they were planned */
function nativePlanned(): array
{
    return RadarOutboxItem::query()->orderBy('id')->pluck('listing_number')->map(fn (mixed $number): int => (int) $number)->all();
}

it('plans a native listing published between two polls for the radar on the next poll', function (): void {
    pollNativeSet($this->set);
    expect($this->set->fresh()?->seen_numbers)->toBe([100401, 100402])
        ->and(nativePlanned())->toBe([]);

    $this->travelTo(now()->addMinutes(5));
    NativeListings::publish(['number' => 10000701, 'published_at' => now()->subMinutes(2)]);
    pollNativeSet($this->set);

    expect(nativePlanned())->toBe([10000701])
        ->and(RadarOutboxItem::query()->sole()->radar_id)->toBe($this->radar->id)
        ->and($this->set->fresh()?->seen_numbers)->toBe([10000701, 100401, 100402]);

    pollNativeSet($this->set);
    expect(nativePlanned())->toBe([10000701]);
});

it('plans a native listing that does not match the radar\'s filters for nobody', function (): void {
    pollNativeSet($this->set);
    $this->travelTo(now()->addMinutes(5));
    NativeListings::publish(['number' => 10000702, 'price' => 900, 'price_usd' => 900, 'published_at' => now()->subMinutes(2)]);

    pollNativeSet($this->set);

    expect(nativePlanned())->toBe([]);
});

it('does not plan a paused native listing', function (): void {
    pollNativeSet($this->set);
    $this->travelTo(now()->addMinutes(5));
    OwnerListing::factory()->paused()->create(['number' => 10000703, 'published_at' => now()->subMinutes(2)]);

    pollNativeSet($this->set);

    expect(nativePlanned())->toBe([])
        ->and($this->set->fresh()?->seen_numbers)->toBe([100401, 100402]);
});

it('does not plan a native listing while owner.public is off, and plans it once the switch is on again', function (): void {
    pollNativeSet($this->set);
    $this->travelTo(now()->addMinutes(5));
    NativeListings::publish(['number' => 10000704, 'published_at' => now()->subMinutes(2)]);

    config(['owner.public' => false]);
    pollNativeSet($this->set);
    expect(nativePlanned())->toBe([])
        ->and($this->set->fresh()?->seen_numbers)->toBe([100401, 100402]);

    config(['owner.public' => true]);
    pollNativeSet($this->set);
    expect(nativePlanned())->toBe([10000704]);
});

it('lets a planned native item leave only while its listing is in the feed and the switch is on', function (string $change): void {
    $listing = NativeListings::publish(['number' => 10000702]);
    $user = $this->radar->user()->firstOrFail();
    $eligible = fn (): ?string => app(DeliveryEligibility::class)->check($user, $this->radar, new ListingPointer(10000702, null, null));

    expect($eligible())->toBeNull();

    match ($change) {
        'paused' => $listing->forceFill(['status' => OwnerListingStatus::Paused])->save(),
        'held' => $listing->forceFill(['held_at' => now()])->save(),
        'withdrawn' => $listing->forceFill(['withdrawn_at' => now()])->save(),
        'purged' => $listing->forceFill(['status' => OwnerListingStatus::Removed, 'purged_at' => now()])->save(),
        'switch off' => config(['owner.public' => false]),
    };

    expect($eligible())->toBe('listing_gone');
})->with(['paused', 'held', 'withdrawn', 'purged', 'switch off']);

<?php

use App\Events\Listings\ListingWithdrawn;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\BotListingMessage;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Listings\ListingNumber;
use App\Services\Sources\Legacy\LegacyListingSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeListingSource;

beforeEach(function (): void {
    Http::fake();
    Event::fake([ListingWithdrawn::class]);
    $features = config('sources.features');
    $features['source.listings.card']['default'] = ['testing' => 'legacy'];
    config(['sources.features' => $features, 'legacy.fake' => false]);
    $this->source = new FakeListingSource;
    $this->source->previewsFromItems = true;
    $this->app->instance(LegacyListingSource::class, $this->source);
});

it('dispatches exactly once for each positive signal', function (): void {
    BotListingMessage::factory()->create(['listing_number' => 100001]);
    BotListingMessage::factory()->count(2)->create(['listing_number' => 100002]);
    ListingRef::factory()->gone()->create(['listing_number' => 100002]);
    $this->source->withItems([100001 => ['status_text' => 'Withdrawn']]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 2);
    foreach ([100001, 100002] as $number) {
        Event::assertDispatched(ListingWithdrawn::class, fn (ListingWithdrawn $event): bool => $event->number === $number && $event->cause === 'source');
    }

    expect($this->source->callsOf('previews')[0][2]->user)->toBeNull();
});

it('skips an unconfirmed absence, active previews, old copies and merged numbers even if withdrawn or gone', function (): void {
    foreach (range(100001, 100004) as $number) {
        BotListingMessage::factory()->create(['listing_number' => $number]);
    }
    BotListingMessage::factory()->create(['listing_number' => 100005, 'sent_at' => now()->subDays(15)]);
    ListingRef::factory()->gone()->create(['listing_number' => 100003, 'merged_into' => 100007]);
    ListingRef::factory()->create(['listing_number' => 100004, 'merged_into' => 100008]);
    $this->source->withItems([100002 => [], 100004 => ['status_text' => 'Withdrawn'], 100005 => ['status_text' => 'Withdrawn']]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect($this->source->callsOf('previews')[0][1])->toBe(range(100001, 100004));
});

it('ignores every candidate in a batch that throws', function (): void {
    BotListingMessage::factory()->create(['listing_number' => 100001]);
    ListingRef::factory()->gone()->create(['listing_number' => 100001]);
    $this->source->failure = new SourceUnavailable;

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect(Cache::has('delivery:rechecked:100001'))->toBeFalse();
});

it('makes no preview call with the breaker open or a stub driver', function (string $mode): void {
    BotListingMessage::factory()->create(['listing_number' => 100001]);
    ListingRef::factory()->gone()->create(['listing_number' => 100001]);

    if ($mode === 'breaker') {
        Cache::put('legacy:breaker:open_until', now()->addMinute()->timestamp, 120);
    } elseif ($mode === 'legacy fixtures') {
        config(['legacy.fake' => true]);
    } else {
        $features = config('sources.features');
        $features['source.listings.card']['default'] = ['testing' => 'stub'];
        config(['sources.features' => $features, 'sources.allow_stub' => $mode === 'stub']);
        FakeListingSource::bind()->withItems([100001 => ['status_text' => 'Withdrawn']]);
    }

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect($this->source->calls)->toBe([]);
    Http::assertNothingSent();
})->with(['breaker', 'stub', 'forbidden stub', 'legacy fixtures']);

it('never checks native numbers, including paused owner listings', function (): void {
    $paused = OwnerListing::factory()->paused()->create();
    BotListingMessage::factory()->create(['listing_number' => ListingNumber::floor() + 999]);
    BotListingMessage::factory()->create(['listing_number' => $paused->number]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect($this->source->calls)->toBe([]);
});

it('stops at 200 and resumes with unchecked numbers', function (): void {
    Log::spy();
    $user = User::factory()->create();
    $numbers = range(100001, 100201);
    foreach ($numbers as $number) {
        BotListingMessage::factory()->for($user)->create(['listing_number' => $number]);
    }
    $this->source->withItems(array_fill_keys($numbers, ['status_text' => 'Withdrawn']));

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 200);
    Log::shouldHaveReceived('warning')->with('delivery.recheck.withdrawal_cap', ['count' => 200])->once();
    expect($this->source->callsOf('previews'))->toHaveCount(4)
        ->and(Cache::has('delivery:rechecked:100201'))->toBeFalse();

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 201);
});

it('checks at most the configured batches and honours the per-number cache TTL', function (): void {
    $this->freezeSecond();
    config(['delivery.recheck_max_batches' => 1]);
    $user = User::factory()->create();
    foreach (range(100001, 100051) as $number) {
        BotListingMessage::factory()->for($user)->create(['listing_number' => $number]);
    }
    Cache::put('delivery:rechecked:100001', true, now()->addHour());

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    expect($this->source->callsOf('previews'))->toHaveCount(1)
        ->and($this->source->callsOf('previews')[0][1])->toBe(range(100002, 100051))
        ->and(Cache::has('delivery:rechecked:100002'))->toBeTrue();
    $this->travel(6)->hours();
    expect(Cache::has('delivery:rechecked:100002'))->toBeFalse();
});

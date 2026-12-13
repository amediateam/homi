<?php

use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\OwnerSeekerBlock;
use App\Models\RequestBlock;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Services\Requests\RequestLimiter;
use App\Services\Requests\ResponseTime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "Erasure and retention": erasing a seeker deletes his requests and the names in them; erasing an owner deletes
 * the requests on his listings, his blocks of seekers and the blocks that name him; the cache entries of the limiter and
 * of the response time go; a listing deleted by its owner takes its requests with it. `ErasureRegistryTest` is the
 * registry's own check of the new `owner_id` and `seeker_id` columns.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    Storage::fake('tmp');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
});

/** A request of the seeker on the owner's listing, with a name and a message that can be found anywhere. */
function reqNamed(User $seeker, OwnerListing $listing, string $name): ContactRequest
{
    return ContactRequest::factory()->on($listing)->create(['seeker_id' => $seeker->id, 'seeker_first_name' => $name, 'message' => "{$name}-message", 'move_in' => "{$name}-movein"]);
}

it('deletes the requests a seeker sent with their names and messages, and keeps everyone else\'s', function (): void {
    $seeker = RequestFixtures::seeker();
    $bystander = User::factory()->telegram()->create();
    $first = RequestFixtures::listing(['number' => 10000001]);
    $second = RequestFixtures::listing(['number' => 10000002]);
    reqNamed($seeker, $first, 'Zebrafishone');
    reqNamed($seeker, $second, 'Zebrafishtwo');
    $kept = reqNamed($bystander, $first, 'Keptbystander');

    $receipt = app(ErasureService::class)->erase($seeker, 'bot');

    expect(ContactRequest::query()->count())->toBe(1)
        ->and($kept->fresh()?->seeker_first_name)->toBe('Keptbystander')
        ->and($receipt->tables['contact_requests'])->toBe(2)
        ->and($receipt->tables['bot_notices'])->toBe(0)
        ->and(DatabaseScan::find(['Zebrafish']))->toBe([])
        ->and(DatabaseScan::find([(string) $seeker->telegram_user_id, $seeker->analytics_distinct_id]))->toBe([])
        ->and(OwnerListing::query()->count())->toBe(2);
});

it('deletes the requests on the listings of an erased owner, his blocks both ways and his global block, and keeps the seekers', function (): void {
    $owner = User::factory()->telegram()->create();
    $seeker = RequestFixtures::seeker();
    $other = RequestFixtures::stranger();
    $mine = RequestFixtures::listing(['number' => 10000001], $owner);
    $theirs = RequestFixtures::listing(['number' => 10000002]);
    reqNamed($seeker, $mine, 'Walrusone');
    reqNamed($other, $mine, 'Walrustwo');
    $own = reqNamed($seeker, $theirs, 'Sealone');
    OwnerSeekerBlock::factory()->create(['owner_id' => $owner->id, 'seeker_id' => $seeker->id]);
    OwnerSeekerBlock::factory()->create(['owner_id' => $theirs->user_id, 'seeker_id' => $owner->id]);
    OwnerSeekerBlock::factory()->create(['owner_id' => $theirs->user_id, 'seeker_id' => $seeker->id]);
    RequestBlock::factory()->create(['user_id' => $owner->id]);

    $receipt = app(ErasureService::class)->erase($owner, 'bot');

    expect(ContactRequest::query()->pluck('id')->all())->toBe([$own->id])
        ->and(OwnerSeekerBlock::query()->count())->toBe(1)
        ->and(OwnerSeekerBlock::query()->sole()->seeker_id)->toBe($seeker->id)
        ->and(RequestBlock::query()->count())->toBe(0)
        ->and($receipt->tables)->toMatchArray(['bot_notices' => 0, 'contact_requests' => 2, 'owner_seeker_blocks' => 2, 'request_blocks' => 1])
        ->and(DatabaseScan::find(['Walrus']))->toBe([])
        ->and(User::query()->whereKey([$seeker->id, $other->id])->count())->toBe(2)
        ->and(OwnerListing::query()->whereKey($mine->id)->exists())->toBeFalse();
});

it('forgets the cache entries of the limiter and of the response time', function (): void {
    $user = RequestFixtures::seeker();
    Cache::put(RequestLimiter::key($user), [1, 2], 3600);
    Cache::put(ResponseTime::key($user->id), ['m' => 12], 600);
    $kept = User::factory()->telegram()->create();
    Cache::put(RequestLimiter::key($kept), [1], 3600);

    app(ErasureService::class)->erase($user, 'bot');

    expect(Cache::has('requests:'.$user->id))->toBeFalse()
        ->and(Cache::has('requests:response:'.$user->id))->toBeFalse()
        ->and(Cache::has('requests:'.$kept->id))->toBeTrue();
});

it('takes the requests of a listing with it when the listing is deleted, by the foreign key', function (): void {
    $listing = RequestFixtures::listing(['number' => 10000001]);
    $other = RequestFixtures::listing(['number' => 10000002]);
    ContactRequest::factory()->on($listing)->count(3)->create();
    ContactRequest::factory()->on($other)->create();

    $listing->delete();

    expect(ContactRequest::query()->count())->toBe(1)
        ->and(ContactRequest::query()->sole()->owner_listing_id)->toBe($other->id);
});

it('deletes the requests and blocks of a deleted user by the foreign keys too', function (): void {
    $seeker = RequestFixtures::seeker();
    ContactRequest::factory()->create(['seeker_id' => $seeker->id]);
    OwnerSeekerBlock::factory()->create(['seeker_id' => $seeker->id]);
    RequestBlock::factory()->create(['user_id' => $seeker->id]);

    $seeker->delete();

    expect(ContactRequest::query()->count())->toBe(0)->and(OwnerSeekerBlock::query()->count())->toBe(0)->and(RequestBlock::query()->count())->toBe(0);
});

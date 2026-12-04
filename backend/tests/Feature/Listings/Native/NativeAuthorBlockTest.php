<?php

use App\Enums\ListingSort;
use App\Events\Owner\OwnerListingPublished;
use App\Models\BlockedAuthor;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Listings\AuthorKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;

/*
 * WP-86, test 14: the owner of a native listing is a phone author. Publishing files the `listing_refs` row with the
 * listing's `phone_author_key`; «Скрыть автора» on the native number answers the card's «Хозяин», names the native
 * number and the legacy numbers filed under the same key, and hides all of them from that user's feed only.
 */

const NATIVE_BLOCK_SECRET = 'native-author-block-test-secret-of-32-bytes';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000, 'contacts.author_key_secret' => NATIVE_BLOCK_SECRET]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
});

/** The phone author key of the owner's number. */
function nativeOwnerKey(string $e164 = '+998901234567'): string
{
    return AuthorKey::forPhone($e164)?->key ?? throw new LogicException('No key derived.');
}

/** Publishes a native listing with a phone and files its reference, as the publish service's event does. */
function publishedNativeWithPhone(int $number, string $e164 = '+998901234567'): OwnerListing
{
    $listing = OwnerListing::factory()->active()->withPhone($e164)->create(['number' => $number]);
    OwnerListingPublished::dispatch($listing->id, $number, 'first');

    return $listing;
}

it('files the native number in listing_refs under the listing\'s phone author key, with no channel and no post', function (): void {
    $listing = publishedNativeWithPhone(10000501);

    $ref = ListingRef::query()->findOrFail(10000501);

    expect($listing->phone_author_key)->toBe(nativeOwnerKey())
        ->and([$ref->author_key, $ref->author_kind])->toBe([nativeOwnerKey(), 'phone'])
        ->and([$ref->source_channel, $ref->source_post_id, $ref->district_code])->toBe([null, null, 'chilonzor'])
        ->and([$ref->merged_into, $ref->gone_at])->toBe([null, null]);
});

it('files a listing without a phone key with no author', function (): void {
    $listing = NativeListings::publish(['number' => 10000502]);
    OwnerListingPublished::dispatch($listing->id, 10000502, 'first');

    $ref = ListingRef::query()->findOrFail(10000502);

    expect($listing->phone_author_key)->toBeNull()
        ->and([$ref->author_key, $ref->author_kind, $ref->source_channel, $ref->source_post_id])->toBe([null, null, null, null])
        ->and($ref->district_code)->toBe('chilonzor');
});

it('files a repeated event once and keeps the author', function (): void {
    $listing = publishedNativeWithPhone(10000503);
    OwnerListingPublished::dispatch($listing->id, 10000503, 'resumed');

    expect(ListingRef::query()->where('listing_number', 10000503)->count())->toBe(1)
        ->and(ListingRef::query()->findOrFail(10000503)->author_key)->toBe(nativeOwnerKey());
});

it('blocks the owner of a native listing as «Хозяин» with the native and the legacy numbers of that key', function (): void {
    publishedNativeWithPhone(10000504);
    ListingRef::factory()->ofAuthor(nativeOwnerKey())->create(['listing_number' => 100201]);
    ListingRef::factory()->ofAuthor(nativeOwnerKey())->create(['listing_number' => 100202]);
    ListingRef::factory()->ofAuthor('phone:'.str_repeat('b', 32))->create(['listing_number' => 100203]);
    $user = User::factory()->telegram()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);

    $response = $this->withHeader('Accept-Language', 'ru')->putJson('/api/v1/listings/10000504/blocked-author')->assertOk();

    $entry = BlockedAuthor::query()->sole();
    expect($response->json('data'))->toBe([
        'id' => $entry->id,
        'kind' => 'phone',
        'label' => 'Хозяин',
        'count' => 3,
        'listing_numbers' => [100201, 100202, 10000504],
    ])
        ->and([$entry->user_id, $entry->author_key, $entry->kind, $entry->label, $entry->listing_number])->toBe([$user->id, nativeOwnerKey(), 'phone', 'Хозяин', 10000504])
        ->and([$entry->source_channel, $entry->source_post_id])->toBe([null, null]);
});

it('omits every listing of the blocked owner from that user\'s feed, and not from another user\'s', function (): void {
    publishedNativeWithPhone(10000505);
    NativeListings::publish(['number' => 10000506, 'published_at' => now()->subMinutes(5)]);
    ListingRef::factory()->ofAuthor(nativeOwnerKey())->create(['listing_number' => 100201]);
    ListingRef::factory()->ofAuthor(nativeOwnerKey())->create(['listing_number' => 100202]);
    ListingRef::factory()->ofAuthor('phone:'.str_repeat('b', 32))->create(['listing_number' => 100203]);
    NativeListings::legacyFeed([
        NativeListings::legacyItem(100201, ListingSort::New, now()->subMinutes(10)->getTimestamp()),
        NativeListings::legacyItem(100203, ListingSort::New, now()->subMinutes(20)->getTimestamp()),
        NativeListings::legacyItem(100202, ListingSort::New, now()->subMinutes(30)->getTimestamp()),
    ]);
    $user = User::factory()->telegram()->create();
    $other = User::factory()->telegram()->create();

    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $before = collect($this->getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()->json('data'))->pluck('number')->all();
    $this->withHeader('Accept-Language', 'ru')->putJson('/api/v1/listings/10000505/blocked-author')->assertOk()->assertJsonPath('data.label', 'Хозяин');
    $after = collect($this->getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()->json('data'))->pluck('number')->all();

    Sanctum::actingAs($other, ['app:read', 'app:write']);
    $others = collect($this->getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()->json('data'))->pluck('number')->all();

    expect($before)->toBe([10000505, 10000506, 100201, 100203, 100202])
        ->and($after)->toBe([10000506, 100203])
        ->and($others)->toBe($before);
});

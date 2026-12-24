<?php

use App\Enums\ListingSort;
use App\Enums\OwnerListingStatus;
use App\Events\Owner\OwnerListingErased;
use App\Events\Owner\OwnerListingPublished;
use App\Models\BlockedAuthor;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Listings\AuthorKey;
use App\Services\Owner\OwnerPhone;
use App\Services\Owner\OwnerRetention;
use App\Services\Owner\PhoneWindow;
use App\Services\Privacy\ErasureService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ErasureFixtures;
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

it('retires the ref of a purged native listing: no author key, gone, and a late publish event files nothing again', function (): void {
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $listing = publishedNativeWithPhone(10000507);
    $listing->forceFill(['status' => OwnerListingStatus::Removed, 'left_feed_at' => now()])->save();

    $this->travel(91)->days();
    $this->artisan('owner:purge')->expectsOutputToContain('1 owner listings purged')->assertSuccessful();
    $ref = ListingRef::query()->findOrFail(10000507);

    expect([$ref->author_key, $ref->author_kind])->toBe([null, null])
        ->and($ref->gone_at)->not->toBeNull();

    OwnerListingPublished::dispatch($listing->id, 10000507, 'first');

    expect(ListingRef::query()->findOrFail(10000507)->author_key)->toBeNull()
        ->and(ListingRef::query()->findOrFail(10000507)->gone_at)->not->toBeNull();
});

it('retires the ref of a native listing erased with its owner', function (): void {
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $listing = publishedNativeWithPhone(10000508);

    app(ErasureService::class)->erase($listing->user()->firstOrFail(), 'bot');
    $ref = ListingRef::query()->findOrFail(10000508);

    expect(OwnerListing::query()->find($listing->id))->toBeNull()
        ->and([$ref->author_key, $ref->author_kind])->toBe([null, null])
        ->and($ref->gone_at)->not->toBeNull();
});

it('leaves a legacy number\'s ref alone on an erase event', function (): void {
    ListingRef::query()->create(['listing_number' => 100201, 'author_key' => nativeOwnerKey(), 'author_kind' => 'phone', 'first_seen_at' => now(), 'last_seen_at' => now()]);

    OwnerListingErased::dispatch('01JCK5V6Q4X3M0A7B8C9D0E1F2', 100201, 'purged');

    expect(ListingRef::query()->findOrFail(100201)->author_key)->toBe(nativeOwnerKey());
});

it('moves the filed author of a native number to the owner\'s new phone key', function (): void {
    $user = User::factory()->create(['telegram_user_id' => 7000901]);
    $listing = OwnerListing::factory()->for($user)->active()->withPhone('+998901234567')->create(['number' => 10000509]);
    OwnerListingPublished::dispatch($listing->id, 10000509, 'first');
    $listing->forceFill(['phone_window_until' => now()->addMinutes(5)])->save();

    expect(app(PhoneWindow::class)->accept(7000901, 7000901, OwnerPhone::fromContact('+998 93 846 27 15') ?? throw new LogicException)?->id)->toBe($listing->id);

    expect(ListingRef::query()->findOrFail(10000509)->author_key)->toBe(nativeOwnerKey('+998938462715'))
        ->and($listing->fresh()?->phone_author_key)->toBe(nativeOwnerKey('+998938462715'));
});

it('retires the ref of a native listing purged by a replay, which raises no event', function (): void {
    Storage::fake('public');
    $listing = publishedNativeWithPhone(10000510);

    expect(app(OwnerRetention::class)->purge($listing->id, true))->toBeTrue();
    $ref = ListingRef::query()->findOrFail(10000510);

    expect([$ref->author_key, $ref->author_kind])->toBe([null, null])
        ->and($ref->gone_at)->not->toBeNull();
});

/**
 * A caller who blocked the owner, with a legacy listing (100201) and two native ones of that owner filed under his key:
 * 10000511, paused, and 10000512, brought into the state.
 */
function blockedOwnerOf(string $state): void
{
    $caller = User::factory()->telegram()->create();
    BlockedAuthor::factory()->for($caller)->create(['author_key' => nativeOwnerKey(), 'kind' => 'phone', 'label' => 'Хозяин']);
    ListingRef::factory()->ofAuthor(nativeOwnerKey())->create(['listing_number' => 100201]);
    publishedNativeWithPhone(10000511)->forceFill(['status' => OwnerListingStatus::Paused])->save();
    $listing = publishedNativeWithPhone(10000512);

    match ($state) {
        'held' => $listing->forceFill(['held_at' => now(), 'hold_reason' => 'moderator'])->save(),
        'withdrawn' => $listing->forceFill(['withdrawn_at' => now(), 'withdraw_reason' => 'fraud', 'left_feed_at' => now()])->save(),
        'taken down' => ListingMark::query()->create(['listing_number' => 10000512, 'taken_down_at' => now()]),
        'switched off' => config(['owner.public' => false]),
        default => null,
    };
    Sanctum::actingAs($caller, ['app:read', 'app:write']);
}

it('names and counts only the numbers of a blocked owner that a stranger may know of, a paused one among them', function (string $state, array $numbers): void {
    blockedOwnerOf($state);

    $this->putJson('/api/v1/listings/100201/blocked-author')->assertOk()
        ->assertJsonPath('data.listing_numbers', $numbers)
        ->assertJsonPath('data.count', count($numbers));
    $this->getJson('/api/v1/hidden')->assertOk()->assertJsonPath('data.authors.0.count', count($numbers));
})->with([
    'listed' => ['listed', [100201, 10000511, 10000512]],
    'held' => ['held', [100201, 10000511]],
    'withdrawn' => ['withdrawn', [100201, 10000511]],
    'taken down' => ['taken down', [100201, 10000511]],
    'the switch off' => ['switched off', [100201]],
]);

it('undoes a block by a number of the owner only while a stranger may know of it, and answers alike', function (string $state, int $left): void {
    blockedOwnerOf($state);

    $this->deleteJson('/api/v1/listings/10000512/blocked-author')->assertNoContent();

    expect(BlockedAuthor::query()->count())->toBe($left);
})->with([
    'listed' => ['listed', 0],
    'held' => ['held', 1],
    'withdrawn' => ['withdrawn', 1],
    'taken down' => ['taken down', 1],
    'the switch off' => ['switched off', 1],
]);

it('undoes a block by the number it was made from, whatever became of the listing', function (string $state): void {
    blockedOwnerOf($state);
    BlockedAuthor::query()->sole()->update(['listing_number' => 10000512]);

    $this->deleteJson('/api/v1/listings/10000512/blocked-author')->assertNoContent();

    expect(BlockedAuthor::query()->count())->toBe(0);
})->with(['held', 'withdrawn', 'taken down']);

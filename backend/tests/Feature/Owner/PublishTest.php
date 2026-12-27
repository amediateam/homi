<?php

use App\Enums\AccessReason;
use App\Enums\OwnerListingStatus;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingPublished;
use App\Exceptions\AccessDenied;
use App\Models\AccessGrant;
use App\Models\AuthorMark;
use App\Models\ListingRef;
use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\OwnerPhoneDenial;
use App\Models\User;
use App\Services\Owner\OwnerPublisher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84 part B, "Publish and checks": the order of the refusals, the realtor signal that holds (DEC-77), the deny list
 * and the limits, and a clean publish into the feed with its number and public copies.
 */

const PUBLISH_PHONE = '+998905556677';

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config(['contacts.author_key_secret' => str_repeat('k', 32), 'media.disks.private' => 'local', 'media.disks.public' => 'public']);
    Event::fake([OwnerListingPublished::class, OwnerListingHeld::class]);
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
});

/** A draft that passes every check: the form, a photo with its original, the confirmed number. */
function publishableDraft(User $user, string $phone = PUBLISH_PHONE): OwnerListing
{
    $draft = OwnerListing::factory()->for($user)->filled()->withPhone($phone)->create();
    Storage::disk('local')->put('originals/'.$draft->id.'.jpg', OwnerPhotoBytes::jpeg());
    OwnerListingPhoto::factory()->for($draft, 'listing')->create(['position' => 1, 'original_path' => 'originals/'.$draft->id.'.jpg']);

    return $draft;
}

function publishOwn(OwnerListing $listing): TestResponse
{
    return test()->postJson("/api/v1/owner/listings/{$listing->id}/publish");
}

it('publishes a complete draft into the feed with a native number and public copies', function (): void {
    $draft = publishableDraft($this->user);

    $response = publishOwn($draft)->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.status', 'active')->assertJsonPath('data.held', false)->assertJsonPath('data.review_photos', false);
    $stored = $draft->fresh();

    expect($stored?->number)->toBeGreaterThanOrEqual(10000000)
        ->and($response->json('data.number'))->toBe($stored?->number)
        ->and($stored?->published_at)->not->toBeNull()
        ->and($stored?->photo_token)->toMatch('/^\d{20}$/')
        ->and(Storage::disk('public')->allFiles())->toHaveCount(2)
        ->and($response->json('data.shown_point'))->not->toBeNull();
    Event::assertDispatchedTimes(OwnerListingPublished::class, 1);
    Event::assertDispatched(OwnerListingPublished::class, fn (OwnerListingPublished $e): bool => $e->listingId === $draft->id && $e->reason === 'first' && $e->number === $stored?->number);

    publishOwn($draft)->assertOk()->assertJsonPath('data.number', $stored?->number);
    Event::assertDispatchedTimes(OwnerListingPublished::class, 1);
});

it('names every missing part, an implausible rent among them', function (): void {
    $draft = OwnerListing::factory()->for($this->user)->create(['price' => 5]);

    publishOwn($draft)->assertUnprocessable()->assertJsonValidationErrors(['city', 'place', 'rooms', 'price', 'photos']);
});

it('refuses a draft at 5 USD naming the price only, and publishes it at 30 USD (DEC-119)', function (): void {
    $cheap = publishableDraft($this->user);
    $cheap->forceFill(['price' => 5, 'price_usd' => 5])->save();
    publishOwn($cheap)->assertUnprocessable()->assertJsonValidationErrors(['price'])->assertJsonMissingValidationErrors(['city', 'rooms', 'photos']);

    $cheap->forceFill(['price' => 30, 'price_usd' => 30])->save();
    publishOwn($cheap)->assertOk()->assertJsonPath('data.status', 'active');
    expect($cheap->fresh()?->status)->toBe(OwnerListingStatus::Active);
});

it('asks for the number of a complete draft before the limits and the point are checked', function (): void {
    $draft = publishableDraft($this->user);
    $draft->forceFill(['phone' => null, 'phone_author_key' => null])->save();

    publishOwn($draft)->assertConflict()->assertJsonPath('code', 'owner_phone_required');
});

it('refuses the account limit, then the number\'s limit', function (): void {
    OwnerListing::factory()->for($this->user)->active()->count(2)->create();
    $draft = publishableDraft($this->user);
    publishOwn($draft)->assertConflict()->assertJsonPath('code', 'owner_limit')->assertJsonPath('limit', 'account');

    $other = User::factory()->create();
    OwnerListing::factory()->for($other)->active()->withPhone('+998907778899')->count(2)->create();
    Sanctum::actingAs($second = User::factory()->create(), ['app:read', 'app:write']);
    $theirs = publishableDraft($second, '+998907778899');
    publishOwn($theirs)->assertConflict()->assertJsonPath('code', 'owner_limit')->assertJsonPath('limit', 'phone');
});

it('refuses a point outside the city', function (): void {
    $draft = publishableDraft($this->user);
    $draft->forceFill(['city' => 'andijan', 'district_code' => null])->save();

    publishOwn($draft)->assertUnprocessable()->assertJsonValidationErrors(['point']);
});

it('rejects a denied number, keeps the rejection, and answers it again', function (): void {
    $draft = publishableDraft($this->user);
    OwnerPhoneDenial::factory()->create(['phone_author_key' => $draft->phone_author_key]);

    publishOwn($draft)->assertConflict()->assertJsonPath('code', 'owner_rejected')->assertJsonPath('reason', 'denied');

    expect($draft->fresh()?->status)->toBe(OwnerListingStatus::Rejected)
        ->and($draft->fresh()?->number)->toBeNull()
        ->and(OwnerPhoneDenial::query()->sole()->last_hit_at)->not->toBeNull();
    publishOwn($draft)->assertConflict()->assertJsonPath('reason', 'denied');
});

it('holds a draft whose number is on three legacy listings, with the counts and no public copies', function (): void {
    $draft = publishableDraft($this->user);
    foreach ([100001, 100002, 100003] as $number) {
        ListingRef::factory()->ofAuthor((string) $draft->phone_author_key)->create(['listing_number' => $number]);
    }

    publishOwn($draft)->assertOk()->assertJsonPath('data.held', true)->assertJsonPath('data.status', 'paused');
    $stored = $draft->fresh();

    expect($stored?->hold_reason?->value)->toBe('check_agent')
        ->and($stored?->number)->not->toBeNull()
        ->and($stored?->published_at)->toBeNull()
        ->and($stored?->photo_token)->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(OwnerCheckResult::query()->sole()->counts)->toBe(['legacy_numbers' => 3, 'marked' => 0])
        ->and(json_encode(OwnerCheckResult::query()->sole()->toArray()))->not->toContain((string) $draft->phone_author_key);
    Event::assertDispatchedTimes(OwnerListingHeld::class, 1);
    Event::assertNotDispatched(OwnerListingPublished::class);
});

it('does not hold on two legacy numbers, on native numbers or a merged one, nor with the check off', function (): void {
    $draft = publishableDraft($this->user);
    $key = (string) $draft->phone_author_key;
    ListingRef::factory()->ofAuthor($key)->create(['listing_number' => 100011]);
    ListingRef::factory()->ofAuthor($key)->create(['listing_number' => 100012]);
    ListingRef::factory()->ofAuthor($key)->create(['listing_number' => 100013, 'merged_into' => 100011]);
    ListingRef::factory()->ofAuthor($key)->create(['listing_number' => 10000501]);

    publishOwn($draft)->assertOk()->assertJsonPath('data.status', 'active');

    config(['owner.checks.agent' => false]);
    $second = publishableDraft($this->user, '+998906667788');
    ListingRef::factory()->ofAuthor((string) $second->phone_author_key)->count(3)->sequence(['listing_number' => 100021], ['listing_number' => 100022], ['listing_number' => 100023])->create();
    publishOwn($second)->assertOk()->assertJsonPath('data.status', 'active');

    expect(OwnerCheckResult::query()->count())->toBe(0);
});

it('holds a number the votes marked as a realtor\'s', function (): void {
    $draft = publishableDraft($this->user);
    AuthorMark::factory()->create(['author_key' => $draft->phone_author_key]);

    publishOwn($draft)->assertOk()->assertJsonPath('data.held', true);
    expect(OwnerCheckResult::query()->sole()->counts)->toBe(['legacy_numbers' => 0, 'marked' => 1]);
});

it('refuses a locked and a rejected listing first', function (): void {
    $held = publishableDraft($this->user);
    $held->forceFill(['status' => OwnerListingStatus::Paused, 'number' => 10000777, 'held_at' => now()])->save();
    publishOwn($held)->assertConflict()->assertJsonPath('code', 'owner_listing_locked');

    $rejected = OwnerListing::factory()->for($this->user)->create(['status' => OwnerListingStatus::Rejected, 'reject_reason' => 'limit']);
    publishOwn($rejected)->assertConflict()->assertJsonPath('code', 'owner_rejected')->assertJsonPath('reason', 'limit');
});

it('answers a paused listing unchanged', function (): void {
    $paused = OwnerListing::factory()->for($this->user)->paused()->withPhone()->create();
    OwnerListingPhoto::factory()->for($paused, 'listing')->create(['position' => 1]);

    publishOwn($paused)->assertOk()->assertJsonPath('data.status', 'paused');
    Event::assertNotDispatched(OwnerListingPublished::class);
});

it('lets only the allow-listed Telegram ids ask for the phone and publish while the allow-list is set', function (): void {
    $draft = publishableDraft($this->user);
    $this->user->forceFill(['telegram_user_id' => 700000011])->save();
    config(['owner.allowed_ids' => [700000012]]);

    test()->postJson("/api/v1/owner/listings/{$draft->id}/phone-request")->assertForbidden()->assertJsonPath('code', 'owner_disabled');
    publishOwn($draft)->assertForbidden()->assertJsonPath('code', 'owner_disabled');
    expect($draft->fresh()?->status)->toBe(OwnerListingStatus::Draft);

    config(['owner.allowed_ids' => [700000011]]);
    publishOwn($draft)->assertOk()->assertJsonPath('data.status', 'active');
});

it('refuses everybody while the allow-list holds no valid id', function (): void {
    $draft = publishableDraft($this->user);
    $this->user->forceFill(['telegram_user_id' => 700000011])->save();
    config(['owner.allowed_ids' => [0]]);

    publishOwn($draft)->assertForbidden()->assertJsonPath('code', 'owner_disabled');
});

it('publishes nothing for an owner blocked after his request passed the gate', function (): void {
    $draft = publishableDraft($this->user);
    AccessGrant::factory()->for($this->user)->blocked()->create();

    expect(fn () => app(OwnerPublisher::class)->publish($draft))
        ->toThrow(fn (AccessDenied $denied) => expect($denied->reason)->toBe(AccessReason::Blocked));

    expect($draft->fresh()?->status)->toBe(OwnerListingStatus::Draft)
        ->and($draft->fresh()?->number)->toBeNull();
    Event::assertNotDispatched(OwnerListingPublished::class);
});

<?php

use App\Enums\MediaVisibility;
use App\Models\MediaFile;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Media\HashedUploader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84, "Photos" — references (SEC-REQ-016): identical uploads share one original, so a row of
 * `owner_listing_photos` is a reference and the original goes with its last reference, an owner photo or a private
 * file of the media module.
 */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config(['media.disks.private' => 'local', 'media.disks.public' => 'public']);
});

function uploadAs(User $user, OwnerListing $listing, string $bytes): void
{
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    test()->post("/api/v1/owner/listings/{$listing->id}/photos", ['file' => UploadedFile::fake()->createWithContent('p.jpg', $bytes)], ['Accept' => 'application/json'])->assertCreated();
}

it('keeps a shared original until its last owner reference is gone', function (): void {
    $bytes = OwnerPhotoBytes::jpeg(seed: 31);
    $alice = User::factory()->create();
    $bob = User::factory()->create();
    $aliceDraft = OwnerListing::factory()->for($alice)->create();
    $bobListing = OwnerListing::factory()->for($bob)->filled()->active()->create();

    uploadAs($alice, $aliceDraft, $bytes);
    uploadAs($bob, $bobListing, $bytes);
    $key = OwnerListingPhoto::query()->first()?->original_path;
    $token = $bobListing->fresh()?->photo_token;

    expect(OwnerListingPhoto::query()->distinct()->pluck('original_path')->all())->toBe([$key]);

    Sanctum::actingAs($alice, ['app:read', 'app:write']);
    $this->deleteJson("/api/v1/owner/listings/{$aliceDraft->id}")->assertNoContent();

    expect(Storage::disk('local')->exists((string) $key))->toBeTrue()
        ->and(Storage::disk('public')->exists("owner/{$token}/1.jpg"))->toBeTrue();

    Sanctum::actingAs($bob, ['app:read', 'app:write']);
    $photo = $bobListing->photos()->sole();
    $this->deleteJson("/api/v1/owner/listings/{$bobListing->id}/photos/{$photo->id}")->assertOk();

    expect(Storage::disk('local')->exists((string) $key))->toBeFalse();
});

it('keeps an original that a private media file names', function (): void {
    $bytes = OwnerPhotoBytes::jpeg(seed: 32);
    $owner = User::factory()->create();
    $draft = OwnerListing::factory()->for($owner)->create();
    uploadAs($owner, $draft, $bytes);
    $key = (string) OwnerListingPhoto::query()->sole()->original_path;
    MediaFile::factory()->create(['disk' => MediaVisibility::Private->disk(), 'key' => $key]);

    $this->deleteJson("/api/v1/owner/listings/{$draft->id}")->assertNoContent();

    expect(Storage::disk('local')->exists($key))->toBeTrue();
});

it('keeps an owner photo\'s original when a media file with the same bytes is deleted', function (): void {
    $bytes = OwnerPhotoBytes::jpeg(seed: 33);
    $owner = User::factory()->create();
    $draft = OwnerListing::factory()->for($owner)->create();
    uploadAs($owner, $draft, $bytes);
    $key = (string) OwnerListingPhoto::query()->sole()->original_path;

    Sanctum::actingAs(User::factory()->create(), ['media:write']);
    $media = $this->post('/api/v1/media', ['file' => UploadedFile::fake()->createWithContent('m.jpg', $bytes), 'visibility' => 'private'], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    expect(MediaFile::query()->sole()->key)->toBe($key);

    $this->deleteJson("/api/v1/media/{$media}")->assertNoContent();

    expect(MediaFile::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($key))->toBeTrue();

    Sanctum::actingAs($owner, ['app:read', 'app:write']);
    $this->deleteJson("/api/v1/owner/listings/{$draft->id}")->assertNoContent();

    expect(Storage::disk('local')->exists($key))->toBeFalse();
});

it('stores a media file\'s original again when an owner release took it before the record', function (): void {
    $bytes = OwnerPhotoBytes::jpeg(seed: 34);
    $owner = User::factory()->create();
    $draft = OwnerListing::factory()->for($owner)->create();
    uploadAs($owner, $draft, $bytes);
    $key = (string) OwnerListingPhoto::query()->sole()->original_path;

    $stored = app(HashedUploader::class)->storeBytes($bytes, MediaVisibility::Private);
    Storage::disk('local')->delete($key);

    MediaFile::recordFor(User::factory()->create(), $stored, MediaVisibility::Private);

    expect(Storage::disk('local')->get($key))->toBe($stored->encoded);
});

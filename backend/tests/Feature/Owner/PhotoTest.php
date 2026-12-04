<?php

use App\Events\Owner\OwnerListingEdited;
use App\Exceptions\Owner\OwnerListingLocked;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\OwnerPhotoService;
use App\Services\Owner\PublicPhotoWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84, "Photos": uploads through `HashedUploader` (JPEG, PNG, WebP; metadata dropped), the limit, the order, and the
 * public copies of a published listing under a random token (`PublicPhotoWriter`, `WritePublicPhotos`). The queue is
 * synchronous in the tests, so the copies are written when the request's transaction commits.
 */

/** The address form from which the Mini App derives the small variant (`MEDIA_PHOTO`, features/feed/images.ts). */
const OWNER_PHOTO_ADDRESS = '~/owner/(\d{20})/(\d+)\.jpg\?v=[0-9a-f]{8}$~';

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config(['media.disks.private' => 'local', 'media.disks.public' => 'public', 'media.public_url' => 'https://cdn.homi.test']);
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
});

function uploadOwnerPhoto(OwnerListing $listing, string $bytes, string $name = 'photo.jpg'): TestResponse
{
    return test()->post("/api/v1/owner/listings/{$listing->id}/photos", [
        'file' => UploadedFile::fake()->createWithContent($name, $bytes),
    ], ['Accept' => 'application/json']);
}

it('stores a JPEG without its EXIF and GPS blocks, and addresses a draft photo by a temporary address', function (): void {
    $draft = OwnerListing::factory()->for($this->user)->create();

    $response = uploadOwnerPhoto($draft, OwnerPhotoBytes::jpegWithExif())->assertCreated()->assertJsonPath('meta.source', 'native');
    $photo = OwnerListingPhoto::query()->sole();
    $stored = (string) Storage::disk('local')->get($photo->original_path);

    expect($stored)->not->toContain("Exif\0\0")->not->toContain(OwnerPhotoBytes::EXIF_MARKER)
        ->and(getimagesizefromstring($stored)[0] ?? null)->toBe(640)
        ->and($response->json('data.photos'))->toHaveCount(1)
        ->and($response->json('data.photos.0.id'))->toBe($photo->id)
        ->and($response->json('data.photos.0.url'))->toContain($photo->original_path)->toContain('expiration=')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('accepts PNG and WebP, refuses GIF and text as unsupported_mime', function (): void {
    $draft = OwnerListing::factory()->for($this->user)->create();

    uploadOwnerPhoto($draft, OwnerPhotoBytes::png(), 'a.png')->assertCreated();
    uploadOwnerPhoto($draft, OwnerPhotoBytes::webp(), 'a.webp')->assertCreated();
    uploadOwnerPhoto($draft, OwnerPhotoBytes::gif(), 'a.gif')->assertJsonPath('code', 'unsupported_mime');
    uploadOwnerPhoto($draft, 'not an image at all', 'a.jpg')->assertJsonPath('code', 'unsupported_mime');

    expect($draft->photos()->pluck('position')->all())->toBe([1, 2]);
});

it('refuses the eleventh photo with owner_photo_limit and a photo of a locked listing', function (): void {
    $draft = OwnerListing::factory()->for($this->user)->create();
    OwnerListingPhoto::factory()->for($draft, 'listing')->count(10)->sequence(fn ($sequence): array => ['position' => $sequence->index + 1])->create();

    uploadOwnerPhoto($draft, OwnerPhotoBytes::jpeg())->assertConflict()->assertJsonPath('code', 'owner_photo_limit');

    $held = OwnerListing::factory()->for($this->user)->active()->create(['held_at' => now()]);
    uploadOwnerPhoto($held, OwnerPhotoBytes::jpeg())->assertConflict()->assertJsonPath('code', 'owner_listing_locked');

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('writes the public copies of a published listing under a random token, 2048 and 480 px, without the number', function (): void {
    Event::fake([OwnerListingEdited::class]);
    $active = OwnerListing::factory()->for($this->user)->filled()->active()->create();

    $response = uploadOwnerPhoto($active, OwnerPhotoBytes::jpeg(3000, 1500))->assertCreated();
    $token = $active->fresh()?->photo_token;
    $public = Storage::disk('public');

    expect($token)->toMatch('/^\d{20}$/')
        ->and($public->allFiles())->toEqualCanonicalizing(["owner/{$token}/1.jpg", "owner/{$token}/1.s.jpg"])
        ->and(array_slice(getimagesizefromstring((string) $public->get("owner/{$token}/1.jpg")) ?: [], 0, 2))->toBe([2048, 1024])
        ->and(array_slice(getimagesizefromstring((string) $public->get("owner/{$token}/1.s.jpg")) ?: [], 0, 2))->toBe([480, 240])
        ->and(implode(' ', $public->allFiles()))->not->toContain((string) $active->number)
        ->and(PublicPhotoWriter::url((string) $token, $active->photos()->sole()))->toMatch(OWNER_PHOTO_ADDRESS)->toStartWith("https://cdn.homi.test/owner/{$token}/1.jpg")
        ->and($response->json('data.photos.0.url'))->toContain('originals/')
        ->and($this->getJson("/api/v1/owner/listings/{$active->id}")->json('data.photos.0.url'))->toMatch(OWNER_PHOTO_ADDRESS)->toStartWith("https://cdn.homi.test/owner/{$token}/1.jpg?v=");

    $second = uploadOwnerPhoto($active, OwnerPhotoBytes::jpeg(seed: 9))->assertCreated();
    expect($second->json('data.photos.0.url'))->toContain('originals/');
    DB::table('owner_listings')->where('id', $active->id)->update(['photo_set' => 'stale']);
    expect($this->getJson("/api/v1/owner/listings/{$active->id}")->json('data.photos.1.url'))->toContain('originals/');

    Event::assertDispatched(OwnerListingEdited::class, fn (OwnerListingEdited $event): bool => $event->listingId === $active->id && $event->fields === ['photos']);
});

it('writes the copies under a new token on an order change and deletes the old ones', function (): void {
    $active = OwnerListing::factory()->for($this->user)->filled()->active()->create();
    uploadOwnerPhoto($active, OwnerPhotoBytes::jpeg(seed: 11))->assertCreated();
    uploadOwnerPhoto($active, OwnerPhotoBytes::jpeg(seed: 12))->assertCreated();
    $before = (string) $active->fresh()?->photo_token;
    $ids = $active->photos()->pluck('id')->all();

    $response = $this->putJson("/api/v1/owner/listings/{$active->id}/photos/order", ['ids' => array_reverse($ids)])->assertOk();
    $after = (string) $active->fresh()?->photo_token;

    expect($after)->not->toBe($before)
        ->and(Storage::disk('public')->directories('owner'))->toBe(["owner/{$after}"])
        ->and($response->json('data.photos.*.id'))->toBe(array_reverse($ids))
        ->and($active->photos()->pluck('id')->all())->toBe(array_reverse($ids));
});

it('refuses an order that is not the full set once with ids', function (array $ids): void {
    $draft = OwnerListing::factory()->for($this->user)->create();
    $photos = OwnerListingPhoto::factory()->for($draft, 'listing')->count(2)->sequence(['position' => 1], ['position' => 2])->create();
    $known = $photos->pluck('id')->all();
    $body = array_map(fn (string $id): string => ['first' => $known[0], 'second' => $known[1]][$id] ?? $id, $ids);

    $this->putJson("/api/v1/owner/listings/{$draft->id}/photos/order", ['ids' => $body])->assertUnprocessable()->assertJsonValidationErrors(['ids']);
})->with([
    'one missing' => [['first']],
    'a foreign id' => [['first', '01JF0000000000000000000099']],
    'a repeated id' => [['first', 'first']],
    'the set with a repeat' => [['first', 'second', 'first']],
]);

it('deletes the stored original when the listing is refused inside the transaction', function (): void {
    $draft = OwnerListing::factory()->for($this->user)->create();
    $stale = $draft->fresh() ?? $draft;
    DB::table('owner_listings')->where('id', $draft->id)->update(['status' => 'removed', 'number' => 10000991]);

    expect(fn () => app(OwnerPhotoService::class)->store($stale, UploadedFile::fake()->createWithContent('p.jpg', OwnerPhotoBytes::jpeg(seed: 41))))
        ->toThrow(OwnerListingLocked::class);

    expect(Storage::disk('local')->allFiles())->toBe([])->and(OwnerListingPhoto::query()->count())->toBe(0);
});

it('deletes a photo, renumbers from 1, and releases an original no one else names', function (): void {
    $draft = OwnerListing::factory()->for($this->user)->create();
    uploadOwnerPhoto($draft, OwnerPhotoBytes::jpeg(seed: 21))->assertCreated();
    uploadOwnerPhoto($draft, OwnerPhotoBytes::jpeg(seed: 22))->assertCreated();
    [$first, $second] = $draft->photos()->get()->all();

    $this->deleteJson("/api/v1/owner/listings/{$draft->id}/photos/{$first->id}")->assertOk()->assertJsonCount(1, 'data.photos');

    expect($second->fresh()?->position)->toBe(1)
        ->and(Storage::disk('local')->exists($first->original_path))->toBeFalse()
        ->and(Storage::disk('local')->exists($second->original_path))->toBeTrue();
});

it('deletes the copies of a held listing at once and writes them again on the release under a new token', function (): void {
    $active = OwnerListing::factory()->for($this->user)->filled()->active()->create();
    uploadOwnerPhoto($active, OwnerPhotoBytes::jpeg())->assertCreated();
    $first = (string) $active->fresh()?->photo_token;

    $active->forceFill(['held_at' => now()])->save();
    WritePublicPhotos::dispatchSync($active->id);

    expect($active->fresh()?->photo_token)->toBeNull()->and(Storage::disk('public')->allFiles())->toBe([]);

    $active->forceFill(['held_at' => null])->save();
    WritePublicPhotos::dispatchSync($active->id);
    $second = (string) $active->fresh()?->photo_token;

    expect($second)->toMatch('/^\d{20}$/')->not->toBe($first)
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing(["owner/{$second}/1.jpg", "owner/{$second}/1.s.jpg"]);
});

it('deletes the photos, the originals and the copies with a deleted draft', function (): void {
    $draft = OwnerListing::factory()->for($this->user)->create();
    uploadOwnerPhoto($draft, OwnerPhotoBytes::jpeg())->assertCreated();

    $this->deleteJson("/api/v1/owner/listings/{$draft->id}")->assertNoContent();

    expect(OwnerListingPhoto::query()->count())->toBe(0)
        ->and(array_values(array_filter(Storage::disk('local')->allFiles(), fn (string $path): bool => ! str_starts_with($path, 'erasure-ledger/'))))->toBe([])
        ->and(Storage::disk('local')->allFiles('erasure-ledger'))->toHaveCount(1);
});

it('touches the listing on an upload, an order change and a delete, so the 180-day rule sees a photo change', function (): void {
    $this->travelTo(now()->subDays(200));
    $draft = OwnerListing::factory()->for($this->user)->create();
    $this->travelBack();

    uploadOwnerPhoto($draft, OwnerPhotoBytes::jpeg(seed: 31))->assertCreated();
    expect($draft->fresh()?->updated_at?->isToday())->toBeTrue();

    uploadOwnerPhoto($draft, OwnerPhotoBytes::jpeg(seed: 32))->assertCreated();
    [$first, $second] = $draft->photos()->get()->all();
    $draft->forceFill(['updated_at' => now()->subDays(200)])->saveQuietly();
    $this->putJson("/api/v1/owner/listings/{$draft->id}/photos/order", ['ids' => [$second->id, $first->id]])->assertOk();
    expect($draft->fresh()?->updated_at?->isToday())->toBeTrue();

    $draft->forceFill(['updated_at' => now()->subDays(200)])->saveQuietly();
    $this->deleteJson("/api/v1/owner/listings/{$draft->id}/photos/{$first->id}")->assertOk();
    expect($draft->fresh()?->updated_at?->isToday())->toBeTrue();
});

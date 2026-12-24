<?php

use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Services\Owner\OwnerPhotoService;
use App\Services\Owner\PublicPhotoWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84, "Photos": the public copies never outlive the token a row names, whatever happens to the listing while
 * `PublicPhotoWriter::sync()` writes them (a hold, an erasure, a failure halfway).
 */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config(['media.disks.private' => 'local', 'media.disks.public' => 'public']);
});

/** A published listing with `$count` photos whose originals are on the private disk. */
function listingWithOriginals(int $count = 2): OwnerListing
{
    $listing = OwnerListing::factory()->active()->create();

    foreach (range(1, $count) as $position) {
        $path = "originals/{$listing->id}-{$position}.jpg";
        Storage::disk('local')->put($path, OwnerPhotoBytes::jpeg());
        OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => $position, 'original_path' => $path]);
    }

    return $listing;
}

/** Runs `$step` once, the first time the writer reads the listing's photos: in the middle of a run. */
function duringTheWrite(Closure $step): void
{
    $done = false;
    OwnerListingPhoto::retrieved(function () use (&$done, $step): void {
        if (! $done) {
            $done = true;
            $step();
        }
    });
}

it('writes the copies under a new token and deletes the previous ones', function (): void {
    $listing = listingWithOriginals();
    app(PublicPhotoWriter::class)->sync($listing);
    $first = $listing->fresh()?->photo_token;

    app(PublicPhotoWriter::class)->sync($listing);
    $second = $listing->fresh()?->photo_token;

    expect($first)->not->toBe($second)
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing(["owner/{$second}/1.jpg", "owner/{$second}/1.s.jpg", "owner/{$second}/2.jpg", "owner/{$second}/2.s.jpg"]);
});

it('drops its new copies when the listing is held while they are written', function (): void {
    $listing = listingWithOriginals();
    duringTheWrite(fn () => DB::table('owner_listings')->where('id', $listing->id)->update(['held_at' => now()]));

    app(PublicPhotoWriter::class)->sync($listing);

    expect($listing->fresh()?->photo_token)->toBeNull()->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('drops the previous copies too when the listing is held while new ones are written', function (): void {
    $listing = listingWithOriginals();
    app(PublicPhotoWriter::class)->sync($listing);
    duringTheWrite(fn () => DB::table('owner_listings')->where('id', $listing->id)->update(['held_at' => now()]));

    app(PublicPhotoWriter::class)->sync($listing);

    expect($listing->fresh()?->photo_token)->toBeNull()->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('drops its new copies when the listing is erased while they are written', function (): void {
    $listing = listingWithOriginals();
    duringTheWrite(fn () => DB::transaction(function () use ($listing): void {
        app(OwnerPhotoService::class)->forget($listing);
        $listing->delete();
    }));

    app(PublicPhotoWriter::class)->sync($listing);

    expect(OwnerListing::query()->find($listing->id))->toBeNull()->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('deletes what it wrote when a photo fails halfway, and keeps the copies the row names', function (): void {
    $listing = listingWithOriginals();
    app(PublicPhotoWriter::class)->sync($listing);
    $token = $listing->fresh()?->photo_token;
    Storage::disk('local')->put("originals/{$listing->id}-2.jpg", 'not an image');

    $thrown = null;

    try {
        app(PublicPhotoWriter::class)->sync($listing);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($listing->fresh()?->photo_token)->toBe($token)
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing(["owner/{$token}/1.jpg", "owner/{$token}/1.s.jpg", "owner/{$token}/2.jpg", "owner/{$token}/2.s.jpg"]);
});

it('deletes the copies of a listing that no longer shows photos', function (): void {
    $listing = listingWithOriginals(1);
    app(PublicPhotoWriter::class)->sync($listing);
    $listing->forceFill(['held_at' => now()])->save();

    app(PublicPhotoWriter::class)->sync($listing);

    expect($listing->fresh()?->photo_token)->toBeNull()->and(Storage::disk('public')->allFiles())->toBe([]);
});

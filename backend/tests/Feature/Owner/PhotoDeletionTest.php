<?php

use App\Enums\MediaVisibility;
use App\Jobs\Owner\DeleteOwnerPhotoFiles;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Services\Owner\OwnerOriginals;
use App\Services\Owner\OwnerPhotoService;
use App\Services\Owner\PublicPhotoWriter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-70, the review of the owner cabinet: a storage that refuses a deletion (the disks do not throw) never leaves a
 * photo online for good. The deletion is logged and tried again, and copies no listing names are swept.
 */

const LOST_TOKEN = '00000000000000000001';

const YOUNG_TOKEN = '00000000000000000002';

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config(['media.disks.private' => 'local', 'media.disks.public' => 'public']);
    Queue::fake([DeleteOwnerPhotoFiles::class]);
});

/** A published listing with one photo, its original and its public copies. */
function listingWithCopies(): OwnerListing
{
    $listing = OwnerListing::factory()->active()->create();
    $path = "originals/{$listing->id}.jpg";
    Storage::disk('local')->put($path, OwnerPhotoBytes::jpeg());
    OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 1, 'original_path' => $path]);
    app(PublicPhotoWriter::class)->sync($listing);

    return $listing->refresh();
}

/** Makes the disk refuse every deletion, as an unreachable storage does; gives the disk that works. */
function refuseDeletions(string $name): void
{
    $disk = Mockery::mock(Storage::disk($name));
    $disk->shouldReceive('deleteDirectory', 'delete')->andReturn(false);
    Storage::set($name, $disk);
}

/** Puts one copy of a token on the public disk, written `$minutes` ago. */
function copyOf(string $token, int $minutes): string
{
    $path = "owner/{$token}/1.jpg";
    Storage::disk('public')->put($path, 'x');
    touch(Storage::disk('public')->path($path), now()->subMinutes($minutes)->getTimestamp());

    return $path;
}

it('tries again to delete the public copies of a held listing, and logs the failure without the token', function (): void {
    $listing = listingWithCopies();
    $token = (string) $listing->photo_token;
    $listing->forceFill(['held_at' => now()])->save();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged): void {
        $logged[] = [$entry->level, $entry->message, $entry->context];
    });
    refuseDeletions('public');

    app(PublicPhotoWriter::class)->sync($listing);

    expect($listing->fresh()?->photo_token)->toBeNull()
        ->and($logged)->toBe([['error', 'owner.photos.delete_failed', ['files' => 'public copies']]]);
    Queue::assertPushed(DeleteOwnerPhotoFiles::class, 1);
    Queue::assertPushed(DeleteOwnerPhotoFiles::class, fn (DeleteOwnerPhotoFiles $job): bool => $job->token === $token && $job->original === null);
});

it('tries again to delete the copies and the originals of an erased listing', function (): void {
    $listing = listingWithCopies();
    [$token, $original] = [$listing->photo_token, $listing->photos()->sole()->original_path];
    refuseDeletions('public');
    refuseDeletions('local');

    DB::transaction(function () use ($listing): void {
        app(OwnerPhotoService::class)->forget($listing);
        $listing->delete();
    });

    Queue::assertPushed(DeleteOwnerPhotoFiles::class, 2);
    Queue::assertPushed(DeleteOwnerPhotoFiles::class, fn (DeleteOwnerPhotoFiles $job): bool => $job->token === $token);
    Queue::assertPushed(DeleteOwnerPhotoFiles::class, fn (DeleteOwnerPhotoFiles $job): bool => $job->original === $original);
});

it('deletes the files when it runs, and queues nothing for a deletion that worked', function (): void {
    $listing = listingWithCopies();
    [$token, $original] = [(string) $listing->photo_token, $listing->photos()->sole()->original_path];
    $listing->photos()->delete();

    DeleteOwnerPhotoFiles::copies($token)->handle(app(OwnerOriginals::class));
    DeleteOwnerPhotoFiles::original($original)->handle(app(OwnerOriginals::class));

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
});

it('fails while the storage refuses, so the queue runs it again', function (): void {
    refuseDeletions('public');

    DeleteOwnerPhotoFiles::copies(LOST_TOKEN)->handle(app(OwnerOriginals::class));
})->throws(RuntimeException::class);

it('keeps an original another photo names by the time it runs', function (): void {
    $listing = listingWithCopies();
    $original = $listing->photos()->sole()->original_path;

    DeleteOwnerPhotoFiles::original($original)->handle(app(OwnerOriginals::class));

    Storage::disk(MediaVisibility::Private->disk())->assertExists($original);
});

it('sweeps the copies no listing names, and keeps those of a listing, those just written and everything else', function (): void {
    $listing = listingWithCopies();
    $named = Storage::disk('public')->allFiles();
    array_walk($named, fn (string $path): bool => touch(Storage::disk('public')->path($path), now()->subDay()->getTimestamp()));
    copyOf(LOST_TOKEN, 61);
    $young = copyOf(YOUNG_TOKEN, 59);
    $other = copyOf('stub', 600);

    $this->artisan('owner:sweep-photos')->expectsOutputToContain('1 sets of photo copies without a listing deleted.')->assertSuccessful();

    expect($listing->photo_token)->not->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing([...$named, $young, $other]);
});

it('fails the sweep when the storage refuses', function (): void {
    copyOf(LOST_TOKEN, 61);
    refuseDeletions('public');

    $this->artisan('owner:sweep-photos')->expectsOutputToContain('1 sets could not be deleted.')->assertFailed();
});

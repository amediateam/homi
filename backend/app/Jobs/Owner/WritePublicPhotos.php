<?php

namespace App\Jobs\Owner;

use App\Models\OwnerListing;
use App\Services\Owner\PersonalWrites;
use App\Services\Owner\PublicPhotoWriter;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Brings the public copies of an owner listing's photos in line with its state (WP-84, "Photos"): written again under
 * a new token on publish, on the release of a hold and on every photo change of a published listing; deleted when it
 * is held or leaves the feed for good. Unique per listing until it is processed, so a change made while it runs gets
 * a run of its own; it reads the listing afresh, and two runs of one listing never overlap (the writer's lock). Its failures are mapped by `PersonalWrites` before the queue records
 * them; Telescope keeps no entry of it.
 */
class WritePublicPhotos implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Not above the 300 s of the writer's lock, or a second run could start beside a slow one. */
    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $listingId)
    {
        $this->onQueue((string) config('media.queue', 'media'));
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->listingId;
    }

    public function handle(PublicPhotoWriter $writer): void
    {
        PersonalWrites::run(function () use ($writer): void {
            $listing = OwnerListing::query()->find($this->listingId);

            if ($listing !== null) {
                $writer->sync($listing);
            }
        });
    }
}

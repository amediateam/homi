<?php

namespace App\Console\Commands\Owner;

use App\Models\OwnerListing;
use App\Services\Owner\PublicPhotoWriter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes the public photo copies no owner listing names (WP-70, the review of the owner cabinet): what a process that
 * died between its commit and the deletion, or a deletion that failed for good, left online. A set younger than an hour
 * stays, since `PublicPhotoWriter::sync()` writes the copies before the row names them. Prints counts only. Scheduled
 * daily at 05:10 in Tashkent on one server.
 */
#[Signature('owner:sweep-photos')]
#[Description('Delete the public photo copies that no owner listing names (WP-70).')]
class OwnerSweepPhotos extends Command
{
    private const int MIN_AGE_SECONDS = 3600;

    private const int CHUNK = 500;

    public function handle(): int
    {
        [$deleted, $failed] = [0, 0];

        foreach (array_chunk(PublicPhotoWriter::tokens(), self::CHUNK) as $tokens) {
            $named = OwnerListing::query()->whereIn('photo_token', $tokens)->pluck('photo_token')->all();

            foreach (array_diff($tokens, $named) as $token) {
                if (PublicPhotoWriter::writtenSince($token, now()->subSeconds(self::MIN_AGE_SECONDS))) {
                    continue;
                }

                PublicPhotoWriter::erase($token) ? $deleted++ : $failed++;
            }
        }

        $this->components->info("{$deleted} sets of photo copies without a listing deleted.");

        if ($failed > 0) {
            $this->components->error("{$failed} sets could not be deleted.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

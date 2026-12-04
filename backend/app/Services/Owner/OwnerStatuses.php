<?php

namespace App\Services\Owner;

use App\Enums\OwnerListingStatus;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingRented;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Exceptions\Owner\OwnerListingLocked;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerListing;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The owner's own status changes (WP-84 part B, "Statuses and their effects"): `active` ↔ `paused`, and either to
 * `rented` or `removed`. A withdrawn, let or removed listing is locked, and a held one cannot be resumed (BR-API-177);
 * the ways down stay open for a held listing. Effects, after the commit: a pause raises `OwnerListingWithdrawn`
 * (`paused`) and keeps the public copies; a resume raises `OwnerListingPublished` (`resumed`, with `paused_edits` as
 * its fields, then cleared); `rented` and `removed` set `left_feed_at`, delete the public copies and raise
 * `OwnerListingRented` or `OwnerListingWithdrawn` (`removed`).
 */
final class OwnerStatuses
{
    public function change(OwnerListing $listing, OwnerListingStatus $next): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing, $next): OwnerListing {
            $locked = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail();
            $gone = in_array($locked->status->value, OwnerListing::GONE, true);

            if ($locked->withdrawn_at !== null || $gone || ($locked->held_at !== null && $next === OwnerListingStatus::Active)) {
                throw new OwnerListingLocked;
            }

            if ($locked->held_at !== null && $next === OwnerListingStatus::Paused) {
                throw ValidationException::withMessages(['status' => 'A held listing is paused already.']);
            }

            $allowed = match ($locked->status) {
                OwnerListingStatus::Active => [OwnerListingStatus::Paused, OwnerListingStatus::Rented, OwnerListingStatus::Removed],
                OwnerListingStatus::Paused => [OwnerListingStatus::Active, OwnerListingStatus::Rented, OwnerListingStatus::Removed],
                default => [],
            };

            if (! in_array($next, $allowed, true) || $locked->number === null) {
                throw ValidationException::withMessages(['status' => 'The listing cannot take this status now.']);
            }

            [$id, $number] = [$locked->id, $locked->number];

            if ($next === OwnerListingStatus::Paused) {
                $locked->forceFill(['status' => $next])->save();
                DB::afterCommit(fn () => OwnerListingWithdrawn::dispatch($id, $number, 'paused'));

                return $locked;
            }

            if ($next === OwnerListingStatus::Active) {
                $fields = $locked->paused_edits ?? [];
                $locked->forceFill(['status' => $next, 'paused_edits' => null])->save();
                DB::afterCommit(fn () => OwnerListingPublished::dispatch($id, $number, 'resumed', $fields));

                return $locked;
            }

            $locked->forceFill(['status' => $next, 'left_feed_at' => now()])->save();
            WritePublicPhotos::dispatch($id);
            DB::afterCommit(fn () => $next === OwnerListingStatus::Rented
                ? OwnerListingRented::dispatch($id, $number)
                : OwnerListingWithdrawn::dispatch($id, $number, 'removed'));

            return $locked;
        }));
    }
}

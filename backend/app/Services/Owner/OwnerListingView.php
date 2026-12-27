<?php

namespace App\Services\Owner;

use App\Enums\MediaVisibility;
use App\Enums\OwnerHoldNotice;
use App\Enums\OwnerListingStatus;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\Data\OwnerListing as OwnerListingData;
use App\Services\Owner\Data\OwnerListingForm;
use App\Services\Owner\Data\OwnerListings;
use App\Services\Owner\Data\OwnerPhoto;
use App\Services\Owner\Data\ShownPoint as ShownPointData;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

/**
 * An owner listing in the shapes of WP-80 (`App\Services\Owner\Data`), for its owner only: the object carries the true
 * point (`form.lat`, `form.lon`); `OwnerListingItemResource` leaves it out of the list. A listing that shows photos
 * names its public copies (`PublicPhotoWriter::url()`, the media form of WP-80 from which the client derives `.s.jpg`)
 * while they show its current photos (`photo_set` equals `PublicPhotoWriter::signature()`); otherwise — a draft, a
 * held or gone listing, or the seconds after a photo change until the copies are written again after the commit — the
 * owner sees a temporary address of each original on the private disk (`media.temporary_url_minutes`). `stats` is
 * `OwnerStats`' (`null` before the first number); the phone is shown in display form only (DEC-72).
 */
final class OwnerListingView
{
    public function __construct(private readonly OwnerStats $stats) {}

    public function one(OwnerListing $listing): OwnerListingData
    {
        $shown = $listing->shown_location;

        return new OwnerListingData(
            id: $listing->id,
            number: $listing->number,
            status: self::held($listing) ? OwnerListingStatus::Paused : $listing->status,
            withdrawn: $listing->withdrawn_at !== null,
            held: self::held($listing),
            // One neutral value: the owner never learns which check, votes or operator held it (WP-86).
            holdReason: self::held($listing) ? OwnerHoldNotice::OnHold : null,
            // No check before the first publication on HOMI (DEC-73).
            review: false,
            reviewCode: null,
            refused: false,
            reviewPhotos: false,
            publishedAt: $listing->published_at?->toIso8601String(),
            photos: $this->photos($listing),
            form: self::form($listing),
            stats: $this->stats->for($listing),
            contactMode: $listing->contact_mode,
            phoneSet: $listing->hasPhone(),
            phoneDisplay: $listing->phoneForOwnerView(),
            phoneError: $listing->phone_error,
            rejectReason: $listing->reject_reason,
            shownPoint: $shown === null ? null : new ShownPointData(round($shown->lat, 5), round($shown->lon, 5), Config::integer('owner.geo_radius_m')),
        );
    }

    /** Every listing of the user, newest first, with the account's limit, whether one more counts, and the past ones. */
    public function all(User $user): OwnerListings
    {
        $listings = OwnerListing::query()->whereBelongsTo($user)->with('photos')->orderByDesc('created_at')->orderByDesc('id')->get();
        $max = Config::integer('owner.limits.listings');
        $counted = $listings->filter(fn (OwnerListing $listing): bool => in_array($listing->status->value, OwnerListing::COUNTED, true) && $listing->withdrawn_at === null)->count();
        $past = $listings->filter(fn (OwnerListing $listing): bool => in_array($listing->status->value, OwnerListing::GONE, true) || $listing->withdrawn_at !== null)->count();

        return new OwnerListings(array_values($listings->map($this->one(...))->all()), $max, $counted < $max, $past);
    }

    private static function form(OwnerListing $listing): OwnerListingForm
    {
        return new OwnerListingForm(
            city: $listing->city,
            districtCode: $listing->district_code,
            landmark: $listing->landmark,
            lat: $listing->location === null ? null : round($listing->location->lat, 5),
            lon: $listing->location === null ? null : round($listing->location->lon, 5),
            room: $listing->room,
            rooms: $listing->rooms,
            areaM2: $listing->area_m2 === null ? null : (float) $listing->area_m2,
            floor: $listing->floor,
            floorsTotal: $listing->floors_total,
            price: $listing->price,
            currency: $listing->currency,
            renovation: $listing->renovation,
            furniture: $listing->furniture,
            tenants: $listing->tenants,
            pets: $listing->pets,
            description: $listing->description,
        );
    }

    /** @return list<OwnerPhoto> */
    private function photos(OwnerListing $listing): array
    {
        $token = $listing->photo_token;

        if ($token !== null && $listing->showsPhotos() && $listing->photo_set === PublicPhotoWriter::signature($listing->photos)) {
            return array_values($listing->photos->map(fn (OwnerListingPhoto $photo): OwnerPhoto => new OwnerPhoto($photo->id, PublicPhotoWriter::url($token, $photo)))->all());
        }

        $private = Storage::disk(MediaVisibility::Private->disk());
        $until = now()->addMinutes(Config::integer('media.temporary_url_minutes'));

        return array_values($listing->photos->map(fn (OwnerListingPhoto $photo): OwnerPhoto => new OwnerPhoto(
            $photo->id,
            $private->temporaryUrl($photo->original_path, $until),
        ))->all());
    }

    /** Held and still in its listed life: a listing its owner let or removed, or one withdrawn, is no longer held. */
    private static function held(OwnerListing $listing): bool
    {
        return $listing->held_at !== null && $listing->withdrawn_at === null && in_array($listing->status->value, OwnerListing::COUNTED, true);
    }
}

<?php

namespace App\Services\Requests;

use App\Enums\ContactMode;
use App\Enums\ContactRequestStatus;
use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Listings\TakedownListingSource;
use App\Services\Sources\Data\ListingContact;
use Illuminate\Support\Facades\Config;

/**
 * The one implementation of a native number's disclosure (WP-85, DEC-52, DEC-72): `ContactService::disclose()` takes
 * its first step from here for a number from `owner.native_number_floor` on, instead of the listing source. `find()`
 * answers the owner listing a contact may be given for — in the feed, with a confirmed number — else
 * `ContactUnavailable`; an unknown number, one that is not `OwnerListing::known()` (held, withdrawn, purged, never
 * published), and every number while `owner.public` is off (WP-86) are one and the same `SourceNotFound`;
 * `forCaller()` adds the mode rule for one caller, which `ContactService::disclose()` and the call page
 * (`CallPageController`, on every visit, so an undo or a realtor mark also closes a link already issued) both apply;
 * `read()` is the only caller of `OwnerListing::phoneForDisclosure()` (`PhoneLeakTest`) and answers the number in the
 * shape of variant A, whose call link `ContactService` writes.
 */
final readonly class NativeContact
{
    public function __construct(private RequestStates $requests) {}

    /**
     * The listing whose number the caller may have, and whether his request on it is `given` (which the disclosure
     * quota never refuses, DEC-19): `find()`, then `ContactUnavailable` for a `hidden` listing, a `request`-mode
     * listing without the caller's `given` request, and an owner who closed his flats to the caller
     * (`ErasedSeekerLimits::closedBy()`, DEC-85 — the same `404` as a let flat, so he is not told why).
     *
     * @return array{listing: OwnerListing, given: bool}
     */
    public function forCaller(User $user, int $number): array
    {
        $listing = $this->find($number);
        $given = $listing->contact_mode === ContactMode::Request
            && ($this->requests->forUser($user, [$number])[$number] ?? null)?->status === ContactRequestStatus::Given;

        if ($listing->contact_mode === ContactMode::Hidden
            || ($listing->contact_mode === ContactMode::Request && ! $given)
            || ErasedSeekerLimits::closedBy($listing->user_id, $user)) {
            throw new ContactUnavailable;
        }

        return ['listing' => $listing, 'given' => $given];
    }

    /** The listing whose number may be given; else `ContactUnavailable`, or `SourceNotFound` as for an unknown number. */
    public function find(int $number): OwnerListing
    {
        TakedownListingSource::requireVisible($number);
        $listing = OwnerListing::query()->where('number', $number)->first();

        if ($listing === null || ! Config::boolean('owner.public') || ! $listing->known()) {
            throw new SourceNotFound('Listing not found.');
        }

        if (! $listing->listed() || ! $listing->hasPhone()) {
            throw new ContactUnavailable;
        }

        return $listing;
    }

    /** The number of the listing in the shape of variant A; `ContactUnavailable` without one. */
    public function read(OwnerListing $listing): ListingContact
    {
        $phone = $listing->phoneForDisclosure() ?? throw new ContactUnavailable;

        return new ListingContact('', '', $phone, self::display($phone));
    }

    /** `+998 90 123-45-67` for an Uzbek number, else the number as it is. */
    private static function display(string $phone): string
    {
        return preg_match('/^\+998(\d{2})(\d{3})(\d{2})(\d{2})$/', $phone, $m) === 1 ? "+998 {$m[1]} {$m[2]}-{$m[3]}-{$m[4]}" : $phone;
    }
}

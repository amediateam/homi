<?php

namespace App\Services\Requests;

use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Models\OwnerListing;
use App\Services\Sources\Data\ListingContact;
use Illuminate\Support\Facades\Config;

/**
 * The one implementation of a native number's disclosure (WP-85, DEC-52, DEC-72): `ContactService::disclose()` takes
 * its first step from here for a number from `owner.native_number_floor` on, instead of the listing source. `find()`
 * answers the owner listing a contact may be given for — in the feed (active, neither held nor withdrawn), with a
 * confirmed number, while `owner.public` is on (WP-86) — else `ContactUnavailable`, and an unknown number
 * `SourceNotFound`; `read()` is the only caller of `OwnerListing::phoneForDisclosure()` (`PhoneLeakTest`) and answers
 * the number in the shape of variant A, whose call link `ContactService` writes.
 */
final class NativeContact
{
    /** The listing whose number may be given; else `ContactUnavailable`, or `SourceNotFound` for an unknown number. */
    public function find(int $number): OwnerListing
    {
        $listing = OwnerListing::query()->where('number', $number)->first() ?? throw new SourceNotFound;

        if (! Config::boolean('owner.public') || ! $listing->listed() || ! $listing->hasPhone()) {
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

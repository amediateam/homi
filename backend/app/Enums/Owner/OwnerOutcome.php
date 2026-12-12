<?php

namespace App\Enums\Owner;

/**
 * What `/owner` answers to the user's own contact (WP-56, BOT-077, BR-BOT-082, BR-BOT-083).
 *
 * Only `VerifiedNoListings` is reachable in Wave 1: the legacy listing source gives no number to compare hashes with
 * (Q-API-062), so the other three — "listings found", "three or more flats", "a realtor's number" — have their texts
 * in the catalogue (TXT-BOT-081, never observed) and wait for a source that can supply a comparable hash.
 */
enum OwnerOutcome: string
{
    case VerifiedNoListings = 'verified_no_listings';
    case VerifiedWithListings = 'verified_with_listings';
    case RefusedManyFlats = 'refused_many_flats';
    case RefusedRealtor = 'refused_realtor';

    /** Whether the number is confirmed: the reply starts with `owner.verified`. */
    public function isVerified(): bool
    {
        return $this === self::VerifiedNoListings || $this === self::VerifiedWithListings;
    }

    /** The catalogue key of the outcome's paragraph (`bot.<key>`). */
    public function textKey(): string
    {
        return match ($this) {
            self::VerifiedNoListings => 'owner.no_listings',
            self::VerifiedWithListings => 'owner.verified_with_listings',
            self::RefusedManyFlats => 'owner.refused_many_flats',
            self::RefusedRealtor => 'owner.refused_realtor',
        };
    }
}

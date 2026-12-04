<?php

namespace App\Services\Owner;

use App\Models\AuthorMark;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Models\OwnerPhoneDenial;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The checks of an owner's number (WP-84 part B, DEC-77), on the listing's `phone_author_key`:
 *
 * - `agent` (while `owner.checks.agent` is on): `listing_refs` holds the key on `checks.agent_min_numbers` (3) or more
 *   distinct legacy numbers below the native floor that are not merged into another, or `author_marks` marks it as a
 *   realtor's. It holds at publish and never rejects. Native numbers never count: an owner's own listings must not mark
 *   him.
 * - `denied`: the key is on the deny list; the entry's `last_hit_at` is set on every hit.
 * - `limit`: the key is on `limits.listings` counted listings (`active` or `paused`, not withdrawn) of any account
 *   other than this one.
 *
 * Counts only leave this class (`owner_check_results`): never a key, a number or a user id.
 */
final class OwnerChecks
{
    /** @return array<string, int>|null the counts of the realtor signal, or `null` without one */
    public function agentSignal(OwnerListing $listing): ?array
    {
        $key = $listing->phone_author_key;

        if ($key === null || ! Config::boolean('owner.checks.agent')) {
            return null;
        }

        $numbers = ListingRef::query()
            ->where('author_key', $key)
            ->where('listing_number', '<', Config::integer('owner.native_number_floor'))
            ->whereNull('merged_into')
            ->distinct()
            ->count('listing_number');
        $marked = AuthorMark::query()->whereKey($key)->whereNotNull('realtor_marked_at')->exists();

        if ($numbers >= Config::integer('owner.checks.agent_min_numbers') || $marked) {
            return ['legacy_numbers' => $numbers, 'marked' => $marked ? 1 : 0];
        }

        return null;
    }

    /** Whether the key is denied; a hit stamps the entry's `last_hit_at`. */
    public function denied(OwnerListing $listing): bool
    {
        $key = $listing->phone_author_key;

        if ($key === null) {
            return false;
        }

        return OwnerPhoneDenial::query()->whereKey($key)->update(['last_hit_at' => now()]) > 0;
    }

    /**
     * Orders, until the commit, every check of one number's limit and deny list (`pg_advisory_xact_lock` on PostgreSQL):
     * two publishes or confirmations of one number in two accounts cannot both pass it, nor pass `owner:deny-phone`.
     * Taken before any row lock (the key, the account, the listings).
     */
    public function lockPhone(?string $authorKey): void
    {
        if ($authorKey !== null && DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 84))', ['owner-phone:'.$authorKey]);
        }
    }

    /** Whether the key already stands on the limit of counted listings, this one aside. */
    public function limitReached(OwnerListing $listing): bool
    {
        $key = $listing->phone_author_key;

        if ($key === null) {
            return false;
        }

        $counted = OwnerListing::query()
            ->where('phone_author_key', $key)
            ->whereKeyNot($listing->getKey())
            ->whereIn('status', OwnerListing::COUNTED)
            ->whereNull('withdrawn_at')
            ->count();

        return $counted >= Config::integer('owner.limits.listings');
    }
}

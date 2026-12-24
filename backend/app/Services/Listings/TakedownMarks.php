<?php

namespace App\Services\Listings;

use App\Models\ListingMark;

final class TakedownMarks
{
    /**
     * Marks the numbers, in the caller's transaction. Their rows are locked by number, those marked already too: a
     * repeat changes no row, and without the lock `owner:restore` could clear the mark before this takedown's audit row
     * is there to be read. Whoever needs an account or a listing as well locks it before the marks.
     *
     * @param  list<int>  $numbers
     */
    public static function mark(array $numbers): void
    {
        if ($numbers === []) {
            return;
        }

        $numbers = array_unique($numbers);
        sort($numbers);
        $now = now();

        ListingMark::query()->insertOrIgnore(
            array_map(static fn (int $number): array => ['listing_number' => $number, 'taken_down_at' => $now, 'created_at' => $now], $numbers),
        );
        ListingMark::query()->whereKey($numbers)->orderBy('listing_number')->lockForUpdate()->get(['listing_number']);
        ListingMark::query()->whereKey($numbers)->whereNull('taken_down_at')->update(['taken_down_at' => $now]);
    }
}

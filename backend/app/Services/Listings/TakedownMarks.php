<?php

namespace App\Services\Listings;

use App\Models\ListingMark;

final class TakedownMarks
{
    /** @param list<int> $numbers */
    public static function mark(array $numbers): void
    {
        if ($numbers === []) {
            return;
        }

        $numbers = array_unique($numbers);
        sort($numbers);
        $now = now();

        ListingMark::query()->upsert(
            array_map(static fn (int $number): array => ['listing_number' => $number, 'taken_down_at' => $now, 'created_at' => $now], $numbers),
            ['listing_number'],
            ['taken_down_at'],
        );
    }
}

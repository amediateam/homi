<?php

namespace App\Services\Owner;

use App\Models\OwnerListing;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of HOMI's own listings (WP-84, DEC-70): one PostgreSQL sequence, `owner_listing_numbers`, from
 * `owner.native_number_floor` (10 000 000), read at a listing's first publish. A number taken by a publish that rolls
 * back is skipped, never reused. On SQLite (the default test suite) the larger of the floor and the highest number + 1,
 * read inside the caller's transaction.
 */
final class NativeNumbers
{
    public function next(): int
    {
        if (DB::getDriverName() === 'pgsql') {
            $row = DB::selectOne("select nextval('owner_listing_numbers') as number");

            return (int) (is_object($row) ? ($row->number ?? 0) : 0);
        }

        $highest = OwnerListing::query()->lockForUpdate()->max('number');

        return max(Config::integer('owner.native_number_floor'), (is_numeric($highest) ? (int) $highest : 0) + 1);
    }
}

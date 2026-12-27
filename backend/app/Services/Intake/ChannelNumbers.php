<?php

namespace App\Services\Intake;

use App\Models\ChannelListing;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of the channel listings (WP-103), as `NativeNumbers` gives those of the owners: the sequence
 * `channel_listing_numbers` from `intake.number_start`, always below `owner.native_number_floor`. On SQLite (the default
 * test suite) the larger of the start and the highest number + 1, inside the caller's transaction.
 */
final class ChannelNumbers
{
    public function next(): int
    {
        if (DB::getDriverName() === 'pgsql') {
            $row = DB::selectOne("select nextval('channel_listing_numbers') as number");

            return (int) (is_object($row) ? ($row->number ?? 0) : 0);
        }

        $highest = ChannelListing::query()->lockForUpdate()->max('number');

        return max(Config::integer('intake.number_start'), (is_numeric($highest) ? (int) $highest : 0) + 1);
    }
}

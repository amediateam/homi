<?php

namespace App\Console\Commands\Owner;

use App\Models\OwnerListing;
use Illuminate\Support\Str;

/** The `{listing}` argument of the moderation commands (WP-84 part B): a native number or a ULID. */
trait ResolvesOwnerListing
{
    private function ownerListing(string $value): ?OwnerListing
    {
        if (preg_match('/^\d{1,19}$/', $value) === 1) {
            return OwnerListing::query()->where('number', (int) $value)->first();
        }

        return Str::isUlid($value) ? OwnerListing::query()->find(strtoupper($value)) : null;
    }
}

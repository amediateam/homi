<?php

namespace App\Console\Commands\Owner;

use App\Console\Commands\ReadsStandardInput;
use App\Services\Listings\AuthorKey;
use App\Services\Owner\OwnerPhone;

/**
 * How `owner:deny-phone` and `owner:allow-phone` name a number: by a listing that holds it (`{listing?}`), or as one
 * number on standard input (`--stdin`). Only its author key leaves this trait.
 */
trait NamesOwnerPhone
{
    use ReadsStandardInput, ResolvesOwnerListing;

    /** @return array{0: string|null, 1: string|null} the author key, null when no number was named, and the listing's id */
    private function namedPhone(): array
    {
        if ($this->option('stdin') === true) {
            $phone = OwnerPhone::fromContact($this->lineOfStdin());

            return [$phone === null ? null : AuthorKey::forPhone($phone->reveal())?->key, null];
        }

        $listing = $this->ownerListing((string) $this->argument('listing'));

        return [$listing?->phone_author_key, $listing?->id];
    }
}

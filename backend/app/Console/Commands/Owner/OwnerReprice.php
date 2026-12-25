<?php

namespace App\Console\Commands\Owner;

use App\Enums\Currency;
use App\Models\OwnerListing;
use App\Services\Owner\OwnerListingService;
use App\Services\Owner\PersonalWrites;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The daily recount of `price_usd` of the owner listings priced in `UZS` at the reference rate (`rates.usd_uzs`) of
 * the day (WP-84 part B, "Form"), with `OwnerListingService::priceUsd()`, the rule of a save. Only `price_usd` is
 * written, row by row and only while the row still has the price and currency it was computed from: no `updated_at`,
 * no model event, no lock or plausibility check of a save, so an untouched draft stays untouched. A reference that
 * cannot be read fails the command before its first write. Scheduled daily at 05:00 Asia/Tashkent on one server, and
 * run by `reference:refresh-rate` when the rate changes (WP-96).
 */
#[Signature('owner:reprice')]
#[Description('Recompute price_usd of the owner listings priced in UZS from the reference rate (WP-84).')]
class OwnerReprice extends Command
{
    public function handle(OwnerListingService $listings): int
    {
        $changed = 0;

        OwnerListing::query()->where('currency', Currency::Uzs->value)->whereNotNull('price')
            ->select(['id', 'price', 'currency', 'price_usd'])
            ->chunkById(500, function ($rows) use ($listings, &$changed): void {
                foreach ($rows as $row) {
                    $usd = $listings->priceUsd($row->price, Currency::Uzs);

                    if ($usd === $row->price_usd) {
                        continue;
                    }

                    $changed += PersonalWrites::run(fn (): int => OwnerListing::query()->whereKey($row->id)
                        ->where('price', $row->price)->where('currency', Currency::Uzs->value)
                        ->toBase()->update(['price_usd' => $usd]));
                }
            });

        $this->info("Repriced {$changed} listing(s).");

        return self::SUCCESS;
    }
}

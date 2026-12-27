<?php

namespace App\Console\Commands\Intake;

use App\Enums\Currency;
use App\Models\ExchangeRate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Follows HOMI's dollar rate in the channel listings priced in soums, as `owner:reprice` does for the owners' own: the
 * filters and the order by price read `price_usd`. The asking price did not change, so the price history stays.
 */
#[Signature('intake:reprice')]
#[Description('Recompute the dollar price of the channel listings priced in soums')]
final class RepriceIntake extends Command
{
    public function handle(): int
    {
        $rate = ExchangeRate::query()->where('currency', ExchangeRate::USD)->first()?->rate;

        if ($rate === null || $rate <= 0) {
            $this->warn('No dollar rate is stored: nothing was changed.');

            return self::SUCCESS;
        }

        $rate = sprintf('%.6F', $rate);
        $changed = DB::update('update channel_listings set price_usd = round(price / cast(? as numeric))
            where currency = ? and purged_at is null and price / cast(? as numeric) < 2147483647
            and (price_usd is null or price_usd <> round(price / cast(? as numeric)))', [$rate, Currency::Uzs->value, $rate, $rate]);

        $this->info("Repriced {$changed} channel listing(s).");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands\Delivery;

use App\Events\Listings\ListingWithdrawn;
use App\Models\ListingMark;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\PhoneMasker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('delivery:withdraw {number} {--cause=takedown} {--by=} {--restore}')]
#[Description('Take a listing down in HOMI or restore its visibility')]
final class WithdrawListing extends Command
{
    public function handle(): int
    {
        $argument = $this->argument('number');
        $operator = $this->option('by');

        if (preg_match('/^'.ListingNumber::ROUTE_PATTERN.'$/D', $argument) !== 1
            || $this->option('cause') !== 'takedown' || ! is_string($operator) || trim($operator) === '') {
            $this->error('Supply a valid listing number, --cause=takedown and --by=<operator>.');

            return self::INVALID;
        }

        $number = (int) $argument;
        $restore = $this->option('restore') === true;

        if ($restore) {
            ListingMark::query()->whereKey($number)->update(['taken_down_at' => null]);
        } else {
            $now = now();
            ListingMark::query()->upsert(
                [['listing_number' => $number, 'taken_down_at' => $now, 'created_at' => $now]],
                ['listing_number'],
                ['taken_down_at'],
            );
            ListingWithdrawn::dispatch($number, 'takedown');
        }

        Log::info('delivery.withdraw', ['number' => $number, 'operator' => PhoneMasker::mask(trim($operator)), 'restored' => $restore]);
        $this->info($restore ? 'Listing restored.' : 'Listing taken down.');

        return self::SUCCESS;
    }
}

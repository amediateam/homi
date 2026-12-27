<?php

namespace App\Console\Commands\Intake;

use App\Enums\ChannelListingStatus;
use App\Models\ChannelListing;
use App\Models\Source;
use App\Models\SourceListing;
use App\Services\Delivery\ChannelCards;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

#[Signature('intake:expire')]
#[Description('Withdraw channel listings from silent or disabled sources')]
final class ExpireIntake extends Command
{
    public function handle(): int
    {
        $cutoff = now()->subDays(Config::integer('intake.expire_after_days'));
        $expired = SourceListing::query()->select('id')->where(fn (Builder $query) => $query->where('last_event_at', '<=', $cutoff)
            ->orWhereIn('source_id', Source::query()->select('id')->where('is_active', false)));
        $count = 0;
        ChannelListing::query()->select(['id', 'source_listing_id'])->where('status', ChannelListingStatus::Active)
            ->whereIn('source_listing_id', clone $expired)
            ->chunkById(500, function (Collection $rows) use ($expired, &$count): void {
                $count += DB::transaction(function () use ($rows, $expired): int {
                    // An event may have come since the scan, and a push holds the rows it is writing.
                    $silent = (clone $expired)->whereKey($rows->pluck('source_listing_id'))->lock('for update skip locked')->pluck('id');

                    $listings = ChannelListing::query()->whereIn('source_listing_id', $silent)->where('status', ChannelListingStatus::Active)
                        ->lockForUpdate()->pluck('number', 'id');
                    foreach ($listings as $number) {
                        ChannelCards::withdraw($number, 'source');
                    }

                    return ChannelListing::query()->whereKey($listings->keys())
                        ->update(['status' => ChannelListingStatus::Withdrawn, 'left_feed_at' => now()]);
                }, 3);
            });
        $this->info("Withdrew {$count} channel listing(s).");

        return self::SUCCESS;
    }
}

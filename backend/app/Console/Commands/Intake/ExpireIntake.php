<?php

namespace App\Console\Commands\Intake;

use App\Enums\ChannelListingStatus;
use App\Models\ChannelListing;
use App\Models\Source;
use App\Models\SourceListing;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

#[Signature('intake:expire')]
#[Description('Withdraw channel listings from silent or disabled sources')]
final class ExpireIntake extends Command
{
    public function handle(): int
    {
        $expired = SourceListing::query()->select('id')
            ->where('last_event_at', '<=', now()->subDays(Config::integer('intake.expire_after_days')))
            ->orWhereIn('source_id', Source::query()->select('id')->where('is_active', false));

        $count = ChannelListing::query()->where('status', ChannelListingStatus::Active)
            ->whereIn('source_listing_id', $expired)
            ->update(['status' => ChannelListingStatus::Withdrawn, 'left_feed_at' => now()]);
        $this->info("Withdrew {$count} channel listing(s).");

        return self::SUCCESS;
    }
}

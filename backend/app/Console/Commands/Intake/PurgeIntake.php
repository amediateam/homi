<?php

namespace App\Console\Commands\Intake;

use App\Models\ChannelListing;
use App\Models\ChannelPhoneDenial;
use App\Services\Intake\ChannelListingWriter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

#[Signature('intake:purge')]
#[Description('Erase expired channel listing content and public photos')]
final class PurgeIntake extends Command
{
    public function handle(ChannelListingWriter $writer): int
    {
        $expired = ChannelListing::query()->whereNull('purged_at')
            ->where('left_feed_at', '<=', now()->subDays(Config::integer('intake.purge_after_days')));
        $count = 0;
        foreach ((clone $expired)->select('id')->lazyById() as $row) {
            $count += DB::transaction(function () use ($expired, $row, $writer): int {
                // A newer event may have put the listing back in the feed since the scan.
                $listing = (clone $expired)->whereKey($row->id)->lockForUpdate()->first();
                if ($listing === null) {
                    return 0;
                }

                $writer->purge($listing);

                return 1;
            });
        }
        $cutoff = now()->subDays(Config::integer('retention.tables.channel_phone_denials.rule.days'));
        $denials = ChannelPhoneDenial::query()->whereRaw('coalesce(last_hit_at, created_at) <= ?', [$cutoff])->delete();
        $this->info("Purged {$count} channel listing(s) and {$denials} denial(s).");

        return self::SUCCESS;
    }
}

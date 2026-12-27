<?php

namespace App\Console\Commands\Photos;

use App\Enums\ChannelPhotoStatus;
use App\Jobs\Photos\FetchChannelPhoto;
use App\Models\ChannelListingPhoto;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

#[Signature('photos:fetch {--limit=2000} {--retry-failed}')]
#[Description('Queue channel photos, newest listings first.')]
class FetchPhotos extends Command
{
    public function handle(): int
    {
        if (Config::array('photos.hosts') === []) {
            return self::SUCCESS;
        }

        $statuses = [ChannelPhotoStatus::Pending];
        if ($this->option('retry-failed')) {
            $statuses[] = ChannelPhotoStatus::Failed;
        }

        $ids = ChannelListingPhoto::query()
            ->join('channel_listings', 'channel_listings.id', '=', 'channel_listing_photos.channel_listing_id')
            ->whereNull('channel_listings.purged_at')
            ->whereIn('channel_listing_photos.status', $statuses)
            ->orderByDesc('channel_listings.posted_at')->orderByDesc('channel_listings.number')
            ->orderBy('channel_listing_photos.position')->orderBy('channel_listing_photos.id')
            ->limit(max(0, (int) $this->option('limit')))->pluck('channel_listing_photos.id');

        if ($this->option('retry-failed')) {
            ChannelListingPhoto::query()->whereKey($ids)->where('status', ChannelPhotoStatus::Failed)
                ->update(['status' => ChannelPhotoStatus::Pending]);
        }

        foreach ($ids as $id) {
            FetchChannelPhoto::dispatch($id);
        }

        return self::SUCCESS;
    }
}

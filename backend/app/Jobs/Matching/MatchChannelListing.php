<?php

namespace App\Jobs\Matching;

use App\Enums\ChannelListingStatus;
use App\Models\ChannelListing;
use App\Services\Matching\ChannelMatcher;
use App\Services\Owner\PersonalWrites;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Config;

final class MatchChannelListing implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 120, 600];

    public function __construct(public readonly string $listingId)
    {
        $this->onQueue(Config::string('intake.queue'))->afterCommit();
    }

    public function handle(ChannelMatcher $matcher): void
    {
        PersonalWrites::run(fn () => $matcher->match($this->listingId));
    }

    /** A channel opt-out withdraws its posts in bulk, without individual intake events. */
    public static function queueWithdrawnMains(): void
    {
        $orphans = ChannelListing::query()->where('status', ChannelListingStatus::Active)
            ->whereNotNull('merged_into_id')->select('merged_into_id');
        $mains = ChannelListing::query()->where('status', '!=', ChannelListingStatus::Active)->whereIn('id', $orphans);
        foreach ($mains->select('id')->lazyById() as $main) {
            self::dispatch($main->id);
        }
    }
}

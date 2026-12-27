<?php

namespace App\Services\Matching;

use App\Models\ChannelListing;
use App\Models\ChannelListingMerge;
use App\Services\Listings\ListingRefs;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/** @phpstan-import-type Evidence from MatchRules */
final readonly class MergeLog
{
    public function __construct(private ListingRefs $refs) {}

    /** @param  Evidence  $evidence */
    public function record(#[\SensitiveParameter] ChannelListing $post, #[\SensitiveParameter] ChannelListing $main, array $evidence): void
    {
        $post->update(['merged_into_id' => $main->id]);
        $this->refs->markMerged($post->number, $main->number);
        ChannelListingMerge::query()->create($evidence + [
            'listing_id' => $post->id,
            'main_listing_id' => $main->id,
            'matcher_version' => Config::integer('matching.version'),
            'merged_at' => now(),
        ]);
    }

    public function detach(#[\SensitiveParameter] ChannelListing $post, string $by): void
    {
        ChannelListingMerge::query()->where('listing_id', $post->id)->whereNull('reverted_at')
            ->update(['reverted_at' => now(), 'reverted_by' => $by]);
        $post->update(['merged_into_id' => null]);
        $this->refs->rememberChannel($post->number, null, null, null, $post->district_code);
    }

    public function revert(int $number): bool
    {
        return DB::transaction(function () use ($number): bool {
            $main = ChannelListing::query()->where('number', $number)->value('merged_into_id');
            if ($main === null) {
                return false;
            }
            $rows = ChannelListing::query()->where('number', $number)->orWhere('id', $main)
                ->orderBy('id')->lockForUpdate()->get();
            $post = $rows->firstWhere('number', $number);
            if ($post === null || $post->merged_into_id !== $main
                || ! ChannelListingMerge::query()->where('listing_id', $post->id)->whereNull('reverted_at')->exists()) {
                return false;
            }

            $this->detach($post, 'operator');

            return true;
        }, 3);
    }
}

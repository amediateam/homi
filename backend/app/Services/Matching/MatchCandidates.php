<?php

namespace App\Services\Matching;

use App\Enums\ChannelListingStatus;
use App\Models\ChannelListing;
use App\Services\Listings\AuthorKey;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

final class MatchCandidates
{
    /** @return list<string> */
    public function ids(#[\SensitiveParameter] ChannelListing $post): array
    {
        if ($post->status !== ChannelListingStatus::Active) {
            return [];
        }

        // Each branch has its own index. Keep author keys out of bindings and diagnostics.
        $keys = DB::table('channel_listing_photos')->select('source_key')->where('channel_listing_id', $post->id);
        $hits = DB::table('channel_listing_photos')->select('channel_listing_id')->whereIn('source_key', $keys);
        $prints = DB::table('channel_listing_photos')->select('fingerprint')->where('channel_listing_id', $post->id)->whereNotNull('fingerprint');
        $hits->unionAll(DB::table('channel_listing_photos')->select('channel_listing_id')->whereIn('fingerprint', $prints));
        if (str_starts_with((string) $post->author_key, AuthorKey::PHONE)) {
            $author = DB::table('channel_listings')->select('author_key')->where('id', $post->id);
            $hits->unionAll(DB::table('channel_listings')->select('id')->where('author_key', $author));
        }
        if (filled($post->duplicate_group)) {
            $hits->unionAll(DB::table('channel_listings')->select('channel_listings.id')
                ->join('source_listings', 'source_listings.id', '=', 'channel_listings.source_listing_id')
                ->where('duplicate_group', $post->duplicate_group)
                ->where('source_id', DB::table('source_listings')->select('source_id')->where('id', $post->source_listing_id)));
        }

        $candidates = ChannelListing::query()->whereListed()->whereKeyNot($post->id)->whereIn('id', $hits)
            ->where('city', $post->city)->where('deal', $post->deal)->where('type', $post->type)
            ->orderBy('posted_at')->orderBy('number')->limit(Config::integer('matching.candidate_limit'))->get(['id']);

        return array_values($candidates->modelKeys());
    }
}

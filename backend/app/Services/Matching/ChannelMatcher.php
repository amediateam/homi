<?php

namespace App\Services\Matching;

use App\Enums\ChannelListingStatus;
use App\Models\ChannelListing;
use App\Models\ChannelListingMerge;
use App\Services\Listings\ListingRefs;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * @phpstan-type Posts array<string, ChannelListing>
 * @phpstan-type Blocks array<string, list<string>>
 */
final readonly class ChannelMatcher
{
    private const array COLUMNS = [
        'id', 'number', 'posted_at', 'status', 'merged_into_id', 'source_listing_id', 'duplicate_group',
        'city', 'district_code', 'type', 'deal', 'rooms', 'floor', 'area_m2', 'land_sotka', 'author_key', 'contact_username',
        'price', 'currency', 'price_usd',
    ];

    public function __construct(
        private MatchCandidates $candidates,
        private MatchRules $rules,
        private MergeLog $log,
        private ListingRefs $refs,
    ) {}

    /**
     * @param  array<string, true>  $hidden  Repeats already found by a dry run.
     * @return array<string, string> New repeats by id, with the rule that matched.
     */
    public function match(string $id, bool $dryRun = false, array $hidden = []): array
    {
        return DB::transaction(function () use ($id, $dryRun, $hidden): array {
            $snapshot = ChannelListing::query()->find($id, self::COLUMNS);
            if ($snapshot === null) {
                return [];
            }
            $enabled = $dryRun || Config::boolean('matching.enabled');
            $ids = $enabled ? $this->candidates->ids($snapshot) : [];
            $ids[] = $id;
            if ($snapshot->merged_into_id !== null) {
                $ids[] = $snapshot->merged_into_id;
            }

            // A late post can replace a main that already has repeats. Lock in id order, compare in publication order.
            $query = ChannelListing::query()->whereIn('id', $ids)->orWhereIn('merged_into_id', $ids)->orderBy('id');
            if (! $dryRun) {
                $query->lockForUpdate();
            }
            $posts = $query->with(['sourceListing:id,source_id', 'photos:channel_listing_id,source_key,fingerprint'])
                ->get(self::COLUMNS)->sortBy([['posted_at', 'asc'], ['number', 'asc']])->keyBy('id')->all();
            $post = $posts[$id] ?? null;
            if ($post === null || $this->stillMerged($post, $posts, $dryRun)) {
                return [];
            }

            $blocked = [];
            foreach (ChannelListingMerge::query()->whereIn('listing_id', array_keys($posts))->where('reverted_by', 'operator')->get() as $pair) {
                $blocked[$pair->listing_id][] = $pair->main_listing_id;
                $blocked[$pair->main_listing_id][] = $pair->listing_id;
            }

            $matches = [];
            if ($enabled && $post->listed()) {
                foreach ($posts as $candidate) {
                    if ($candidate->id === $id || ! $candidate->listed() || isset($hidden[$candidate->id])) {
                        continue;
                    }
                    $older = $candidate->posted_at < $post->posted_at
                        || ($candidate->posted_at == $post->posted_at && $candidate->number < $post->number);
                    [$main, $repeat] = $older ? [$candidate, $post] : [$post, $candidate];
                    $rule = $this->tryMerge($repeat, $main, $posts, $blocked, $dryRun);
                    if ($rule !== null) {
                        $matches[$repeat->id] = $rule;
                        if ($older) {
                            break;
                        }
                    }
                }
            }

            $matches += $this->rematch($posts, $blocked, [$id => true] + $matches, $enabled, $dryRun);

            // A concurrent merge may have committed while the ordered lock query was waiting.
            if (! $dryRun && $matches !== [] && ChannelListing::query()->whereIn('merged_into_id', array_keys($matches))->exists()) {
                throw new RuntimeException('Concurrent listing merge. Retry with the new group.');
            }

            return $matches;
        }, 3);
    }

    /** @param  Posts  $posts */
    private function stillMerged(#[\SensitiveParameter] ChannelListing $post, #[\SensitiveParameter] array $posts, bool $dryRun): bool
    {
        if ($post->merged_into_id === null) {
            return false;
        }
        $main = $posts[$post->merged_into_id] ?? null;
        if ($main === null || $post->status !== ChannelListingStatus::Active) {
            return true;
        }
        if ($this->rules->evidence($post, $main) === null) {
            $this->detach($post, $main, $dryRun);

            return false;
        }
        // Intake refreshes the reference on every edit.
        if (! $dryRun) {
            $this->refs->markMerged($post->number, $main->number);
        }

        return true;
    }

    /**
     * Recheck each old link directly. Only already published survivors can become the new main.
     *
     * @param  Posts  $posts
     * @param  Blocks  $blocked
     * @param  array<string, string|true>  $changed
     * @return array<string, string>
     */
    private function rematch(#[\SensitiveParameter] array $posts, array $blocked, array $changed, bool $enabled, bool $dryRun): array
    {
        $matches = [];
        $survivors = [];
        $limit = Config::integer('matching.candidate_limit');
        foreach ($posts as $child) {
            $parent = $child->merged_into_id;
            if ($parent === null || ! isset($changed[$parent]) || isset($changed[$child->id])) {
                continue;
            }
            $old = $posts[$parent];
            if ($old->merged_into_id === null && ($child->status !== ChannelListingStatus::Active
                || $this->rules->evidence($child, $old) !== null)) {
                continue;
            }

            $this->detach($child, $old, $dryRun);
            if (! $enabled || ! $child->listed()) {
                continue;
            }
            $main = $old->merged_into_id;
            $survivors[$parent] ??= $main === null ? [] : [$posts[$main]];
            foreach ($survivors[$parent] as $survivor) {
                $rule = $this->tryMerge($child, $survivor, $posts, $blocked, $dryRun);
                if ($rule !== null) {
                    $matches[$child->id] = $rule;

                    continue 2;
                }
            }
            if (count($survivors[$parent]) < $limit) {
                $survivors[$parent][] = $child;
            }
        }

        return $matches;
    }

    /**
     * @param  Posts  $posts
     * @param  Blocks  $blocked
     */
    private function tryMerge(
        #[\SensitiveParameter] ChannelListing $post,
        #[\SensitiveParameter] ChannelListing $main,
        #[\SensitiveParameter] array $posts,
        array $blocked,
        bool $dryRun,
    ): ?string {
        foreach ($blocked[$post->id] ?? [] as $other) {
            if ($other === $main->id || ($posts[$other]->merged_into_id ?? null) === $main->id) {
                return null;
            }
        }
        $evidence = $this->rules->evidence($post, $main);
        if ($evidence === null) {
            return null;
        }
        if ($dryRun) {
            $post->merged_into_id = $main->id;
        } else {
            $this->log->record($post, $main, $evidence);
        }

        return $evidence['rule'];
    }

    private function detach(#[\SensitiveParameter] ChannelListing $post, #[\SensitiveParameter] ChannelListing $main, bool $dryRun): void
    {
        if ($dryRun) {
            $post->merged_into_id = null;
        } else {
            $this->log->detach($post, $main->status === ChannelListingStatus::Active ? 'matcher' : 'departure');
        }
    }
}

<?php

namespace App\Services\Intake;

use App\Enums\ChannelListingStatus;
use App\Enums\ChannelPhotoStatus;
use App\Enums\IntakeEventStatus;
use App\Enums\IntakeEventType;
use App\Jobs\Matching\MatchChannelListing;
use App\Models\ChannelListing;
use App\Models\ExchangeRate;
use App\Models\IntakeEvent;
use App\Models\SourceChannel;
use App\Models\SourceListing;
use App\Services\Delivery\ChannelCards;
use App\Services\Intake\Data\NormalisedListing;
use App\Services\Listings\AuthorKey;
use App\Services\Listings\ListingRefs;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

final readonly class ChannelListingWriter
{
    public function __construct(
        private ChannelNumbers $numbers,
        private IntakePlaces $places,
        private ListingRefs $refs,
    ) {}

    /** What became of the event, for `IntakeSignals::resultOf()`; `null` when it no longer waited. */
    public function process(string $eventId): ?string
    {
        return DB::transaction(function () use ($eventId): ?string {
            $event = IntakeEvent::query()->whereKey($eventId)->where('status', IntakeEventStatus::Received)->lockForUpdate()->first();
            if ($event === null) {
                return null;
            }

            $source = $event->sourceListing()->lockForUpdate()->firstOrFail();
            if ($event->source_version < $source->source_version) {
                $event->update(['status' => IntakeEventStatus::Stale, 'processed_at' => now()]);

                return IntakeEventStatus::Stale->value;
            }

            $reason = $this->apply($event, $source);
            $event->update(['status' => IntakeEventStatus::Processed, 'error' => $reason, 'processed_at' => now()]);
            if ($source->listing_id !== null) {
                MatchChannelListing::dispatch($source->listing_id);
            }

            return $reason ?? IntakeSignals::PUBLISHED;
        }, 3);
    }

    private function apply(#[\SensitiveParameter] IntakeEvent $event, SourceListing $source): ?string
    {
        $item = $event->payload;
        $query = ChannelListing::query()->where('source_listing_id', $source->id)->lockForUpdate();
        if ($item === ChannelPrivacy::OPTED_OUT || $item === ChannelPrivacy::DENIED) {
            return $this->redact($query->first(), $event, $item);
        }

        $channel = $event->event_type === IntakeEventType::Withdrawn
            ? null : ChannelPrivacy::channel($item['post']['channel'], $event->source_id);
        $listing = $query->first();
        if ($channel?->opted_out_at !== null) {
            return $this->redact($listing, $event, ChannelPrivacy::OPTED_OUT);
        }
        if (ChannelPrivacy::denied($item)) {
            return $this->redact($listing, $event, ChannelPrivacy::DENIED);
        }
        if ($channel === null) {
            return $this->withdraw($listing, $event, 'withdrawn');
        }

        if ($channel->getAttribute('source_id') === $event->source_id) {
            $this->rename($channel, $item['post']['channel'], $event);
        }

        $rate = ($item['price']['currency'] ?? null) === 'UZS'
            ? ExchangeRate::query()->where('currency', ExchangeRate::USD)->first()?->rate : null;
        $offer = ListingNormaliser::normalise($item, $this->places->resolve($item['location'] ?? [], $channel->city),
            $rate, Config::array('intake.renovations'));
        if (is_string($offer)) {
            return $this->withdraw($listing, $event, $offer);
        }

        if ($listing === null) {
            $listing = new ChannelListing([
                'source_listing_id' => $source->id,
                'number' => $this->numbers->next(),
                'posted_at' => CarbonImmutable::parse($item['post']['posted_at'])->utc()->min($event->received_at),
            ]);
        }

        $this->publish($listing, $offer, $channel, $event);
        if ($source->listing_id !== $listing->id) {
            $source->update(['listing_id' => $listing->id]);
        }

        return null;
    }

    /** @param array{tg_id: int|string, username?: ?string, title?: ?string} $post */
    private function rename(SourceChannel $channel, #[\SensitiveParameter] array $post, #[\SensitiveParameter] IntakeEvent $event): void
    {
        $channel->fill([
            'username' => isset($post['username']) ? strtolower($post['username']) : null,
            'title' => $post['title'] ?? null,
        ]);
        if (! $channel->isDirty()) {
            return;
        }

        // Two different posts have unrelated versions. Only consult receipt order on a rename.
        if (! $channel->wasRecentlyCreated && IntakeEvent::query()
            ->where('source_id', $event->source_id)
            ->whereIn('source_listing_id', ChannelListing::query()->where('source_channel_id', $channel->id)->select('source_listing_id'))
            ->where('status', IntakeEventStatus::Processed)->where('event_type', '!=', IntakeEventType::Withdrawn)
            ->whereRowValues(['received_at', 'id'], '>', [$event->received_at, $event->id])->exists()) {
            $channel->refresh();

            return;
        }

        $channel->save();
    }

    /** Call it once the opt-out is committed: from then on every push and job stores a marker only. */
    public function withdrawChannel(SourceChannel $channel): void
    {
        $this->remove(ChannelListing::query()->where('source_channel_id', $channel->id));
        ChannelPrivacy::eraseEvents(fn (#[\SensitiveParameter] array $item): bool => filter_var(
            $item['post']['channel']['tg_id'] ?? null, FILTER_VALIDATE_INT
        ) === $channel->tg_id);
    }

    /** @param array{redacted: string} $marker */
    private function redact(#[\SensitiveParameter] ?ChannelListing $listing, #[\SensitiveParameter] IntakeEvent $event, array $marker): string
    {
        $event->payload = $marker;
        if ($listing !== null) {
            $listing->source_version = $event->source_version;
            $this->withdrawAndPurge($listing);
        }

        return $marker['redacted'];
    }

    /**
     * One transaction per listing, which locks in the order of `process()`: the event, then the listing. A run that broke
     * off is finished by the next one.
     *
     * @param  Builder<ChannelListing>  $listings
     * @return array{int, int} Listings purged and events deleted.
     */
    public function remove(#[\SensitiveParameter] Builder $listings): array
    {
        $count = $events = 0;
        foreach ($listings->select(['id', 'source_listing_id'])->lazyById(100) as $row) {
            $events += DB::transaction(function () use ($row): int {
                $deleted = IntakeEvent::query()->where('source_listing_id', $row->source_listing_id)->delete();
                $listing = ChannelListing::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
                $this->withdrawAndPurge($listing);
                if ($listing->merged_into_id === null) {
                    MatchChannelListing::dispatch($listing->id);
                }

                return $deleted;
            }, 3);
            $count++;
        }

        return [$count, $events];
    }

    private function withdrawAndPurge(#[\SensitiveParameter] ChannelListing $listing): void
    {
        $listing->status = ChannelListingStatus::Withdrawn;
        $listing->left_feed_at ??= now();
        $listing->removed_at = now();
        $this->purge($listing);
        ChannelCards::withdraw($listing->number, 'takedown');
    }

    /** Called under the listing lock, on request or after the retention deadline. */
    public function purge(#[\SensitiveParameter] ChannelListing $listing): void
    {
        $clear = array_fill_keys(Config::array('retention.tables.channel_listings.rule.columns'), null);
        $listing->update($clear + ['purged_at' => now()]);
        $this->refs->forgetNative($listing->number);
        $this->syncPhotos($listing, []);
    }

    private function withdraw(#[\SensitiveParameter] ?ChannelListing $listing, #[\SensitiveParameter] IntakeEvent $event, string $reason): string
    {
        $status = match ($event->payload['lifecycle_status'] ?? null) {
            'sold' => ChannelListingStatus::Sold,
            'rented' => ChannelListingStatus::Rented,
            default => ChannelListingStatus::Withdrawn,
        };
        if ($listing !== null) {
            if ($listing->status === ChannelListingStatus::Active) {
                ChannelCards::withdraw($listing->number, 'source');
            }
            $listing->update([
                'status' => $status,
                'source_version' => $event->source_version,
                'left_feed_at' => $listing->left_feed_at ?? now(),
            ]);
        }

        return $status === ChannelListingStatus::Withdrawn ? $reason : $status->value;
    }

    private function publish(
        #[\SensitiveParameter] ChannelListing $listing,
        #[\SensitiveParameter] NormalisedListing $offer,
        SourceChannel $channel,
        #[\SensitiveParameter] IntakeEvent $event,
    ): void {
        $listing->fill($offer->attributes);
        $author = $listing->phone !== null ? AuthorKey::forPhone($listing->phone)
            : ($channel->username === null ? null : new AuthorKey(AuthorKey::SOURCE.$channel->username, 'source'));

        $history = $listing->price_history;
        // An exchange rate alone can change the dollar amount, but is not an edit of the asking price.
        if ($listing->price_usd !== null && ($history === [] || ($listing->isDirty(['price', 'currency']) && $listing->isDirty('price_usd')))) {
            $at = $listing->exists ? $event->received_at : $listing->posted_at;
            $history[] = ['at' => $at->toIso8601String(), 'price_usd' => $listing->price_usd];
        }

        $listing->fill([
            'source_channel_id' => $channel->id,
            'source_version' => $event->source_version,
            'status' => ChannelListingStatus::Active,
            'left_feed_at' => null,
            'purged_at' => null,
            'removed_at' => null,
            'author_key' => $author?->key,
            'price_history' => $history,
        ])->save();

        $this->refs->rememberChannel($listing->number, $channel->username, $listing->post_id, $author, $listing->district_code);
        $this->syncPhotos($listing, $offer->photos);
    }

    /**
     * The rows follow the post; `photos:fetch` takes the pending ones and `photos:sweep` deletes the files no row names
     * (WP-104), so a file two listings share outlives one of them.
     *
     * @param  array<string, string>  $photos
     */
    private function syncPhotos(#[\SensitiveParameter] ChannelListing $listing, #[\SensitiveParameter] array $photos): void
    {
        $existing = $listing->photos()->lockForUpdate()->get()->keyBy('source_key');
        $position = 0;
        foreach ($photos as $key => $url) {
            $photo = $existing->pull($key) ?? $listing->photos()->make(['source_key' => $key, 'status' => ChannelPhotoStatus::Pending]);
            $photo->fill(['position' => $position++, 'source_url' => $url]);
            if ($photo->status === ChannelPhotoStatus::Failed && $photo->isDirty('source_url')) {
                $photo->status = ChannelPhotoStatus::Pending;
            }
            if ($photo->isDirty()) {
                $photo->save();
            }
        }

        foreach ($existing as $removed) {
            $removed->delete();
        }
    }
}

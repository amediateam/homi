<?php

namespace App\Services\Intake;

use App\Enums\ChannelListingStatus;
use App\Enums\ChannelPhotoStatus;
use App\Enums\IntakeEventStatus;
use App\Enums\IntakeEventType;
use App\Jobs\Matching\MatchChannelListing;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use App\Models\ExchangeRate;
use App\Models\IntakeEvent;
use App\Models\SourceChannel;
use App\Models\SourceListing;
use App\Services\Intake\Data\NormalisedListing;
use App\Services\Listings\AuthorKey;
use App\Services\Listings\ListingRefs;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final readonly class ChannelListingWriter
{
    public function __construct(
        private ChannelNumbers $numbers,
        private IntakePlaces $places,
        private ListingRefs $refs,
    ) {}

    public function process(string $eventId): void
    {
        DB::transaction(function () use ($eventId): void {
            $event = IntakeEvent::query()->whereKey($eventId)->where('status', IntakeEventStatus::Received)->lockForUpdate()->first();
            if ($event === null) {
                return;
            }

            $source = $event->sourceListing()->lockForUpdate()->firstOrFail();
            if ($event->source_version < $source->source_version) {
                $event->update(['status' => IntakeEventStatus::Stale, 'processed_at' => now()]);

                return;
            }

            $reason = $this->apply($event, $source);
            $event->update(['status' => IntakeEventStatus::Processed, 'error' => $reason, 'processed_at' => now()]);
            if ($source->listing_id !== null) {
                MatchChannelListing::dispatch($source->listing_id);
            }
        }, 3);
    }

    private function apply(#[\SensitiveParameter] IntakeEvent $event, SourceListing $source): ?string
    {
        $item = $event->payload;
        $query = ChannelListing::query()->where('source_listing_id', $source->id)->lockForUpdate();
        if ($event->event_type === IntakeEventType::Withdrawn) {
            return $this->withdraw($query->first(), $event, 'withdrawn');
        }

        $channel = $this->channel($item['post']['channel'], $event);
        $listing = $query->first();
        if ($channel->opted_out_at !== null) {
            $this->withdrawChannel($channel);

            return $this->withdraw($listing, $event, 'opted_out');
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
    private function channel(#[\SensitiveParameter] array $post, #[\SensitiveParameter] IntakeEvent $event): SourceChannel
    {
        // Serialize publication with an operator opting out the same channel.
        $channel = SourceChannel::query()->lockForUpdate()->firstOrCreate(['tg_id' => $post['tg_id']]);
        $channel->fill([
            'username' => isset($post['username']) ? strtolower($post['username']) : null,
            'title' => $post['title'] ?? null,
        ]);
        if (! $channel->isDirty()) {
            return $channel;
        }

        // Two different posts have unrelated versions. Only consult receipt order on a rename.
        if (! $channel->wasRecentlyCreated && IntakeEvent::query()
            ->whereIn('source_listing_id', ChannelListing::query()->where('source_channel_id', $channel->id)->select('source_listing_id'))
            ->where('status', IntakeEventStatus::Processed)->where('event_type', '!=', IntakeEventType::Withdrawn)
            ->whereRowValues(['received_at', 'id'], '>', [$event->received_at, $event->id])->exists()) {
            return $channel->refresh();
        }

        $channel->save();

        return $channel;
    }

    public function withdrawChannel(SourceChannel $channel): void
    {
        ChannelListing::query()->where('source_channel_id', $channel->id)->where('status', ChannelListingStatus::Active)
            ->update(['status' => ChannelListingStatus::Withdrawn, 'left_feed_at' => now()]);
    }

    /** Called under the listing lock, after the sweep has rechecked the retention deadline. */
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
        $listing?->update([
            'status' => $status,
            'source_version' => $event->source_version,
            'left_feed_at' => $listing->left_feed_at ?? now(),
        ]);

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
            'author_key' => $author?->key,
            'price_history' => $history,
        ])->save();

        $this->refs->rememberChannel($listing->number, $channel->username, $listing->post_id, $author, $listing->district_code);
        $this->syncPhotos($listing, $offer->photos);
    }

    /**
     * WP-104 can queue downloads after commit here, by id of each new pending row.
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
            if ($photo->isDirty()) {
                $photo->save();
            }
        }

        foreach ($existing as $removed) {
            $removed->delete();
            $path = $removed->path;
            if ($path !== null && ! ChannelListingPhoto::query()->where('path', $path)->exists() && ! Storage::disk('public')->delete($path)) {
                // Roll back so the next attempt still knows the file to retry.
                throw new RuntimeException('A channel photo could not be deleted.');
            }
        }
    }
}

<?php

namespace App\Services\Intake;

use App\Enums\ChannelListingStatus;
use App\Enums\ChannelPhotoStatus;
use App\Enums\IntakeEventStatus;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use App\Models\IntakeEvent;
use App\Models\IntakeRequest;
use App\Models\Source;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the intake tells the operator (WP-108): the gauges of the minute, which `intake:status` prints too, and the closed
 * set of results of an event. Counts and source codes only.
 */
final readonly class IntakeSignals
{
    /** Why an event published nothing: the codes `ChannelListingWriter::process()` stores, and `stale`. */
    private const array SKIPPED = ['demand', 'denied_author', 'no_city', 'not_approved', 'opted_out', 'rented', 'sold', 'stale', 'type', 'withdrawn'];

    public const string PUBLISHED = 'published';

    public function __construct(private BotMetrics $metrics) {}

    /** The label of an event's result; a code nobody added here is `other`. */
    public static function resultOf(string $code): string
    {
        return $code === self::PUBLISHED || in_array($code, self::SKIPPED, true) ? $code : 'other';
    }

    public function write(): void
    {
        $this->metrics->gauge('intake_events_waiting', self::eventsWaiting());
        $this->metrics->gauge('intake_events_failed', self::eventsFailed());
        $this->metrics->gauge('channel_photos_waiting', self::photosWaiting());
        $this->metrics->gauge('channel_listings_active', self::listingsActive());

        // Last: a source code that is not a metric label (four digits in a row) throws.
        $written = $this->metrics->read('intake_last_push_age_seconds');
        foreach (Source::query()->orderBy('id')->get() as $source) {
            $age = $source->is_active ? self::lastPush($source)?->diffInSeconds(now()) : null;
            if ($age !== null) {
                $this->metrics->gauge('intake_last_push_age_seconds', max(0, (int) $age), ['source' => $source->code]);
            } elseif (! $source->is_active && isset($written["source={$source->code}"])) {
                // A stored gauge keeps its last value: without this a switched-off source would stay silent for ever.
                $this->metrics->gauge('intake_last_push_age_seconds', -1, ['source' => $source->code]);
            }
        }
    }

    /** The last push HOMI took, within the seven days `intake_requests` is kept. */
    public static function lastPush(Source $source): ?CarbonImmutable
    {
        $at = IntakeRequest::query()->whereBelongsTo($source)->orderByDesc('created_at')->first(['created_at'])?->created_at;

        return $at === null ? null : CarbonImmutable::instance($at);
    }

    public static function eventsWaiting(): int
    {
        return IntakeEvent::query()->where('status', IntakeEventStatus::Received)->where('received_at', '<', now()->subMinutes(5))->count();
    }

    public static function eventsFailed(): int
    {
        return IntakeEvent::query()->where('status', IntakeEventStatus::Failed)->count();
    }

    public static function photosWaiting(): int
    {
        return ChannelListingPhoto::query()->where('status', ChannelPhotoStatus::Pending)->where('created_at', '<', now()->subMinutes(30))
            ->whereHas('listing', fn (Builder $listing) => $listing->where('status', ChannelListingStatus::Active))->count();
    }

    public static function listingsActive(): int
    {
        return ChannelListing::query()->whereListed()->count();
    }
}

<?php

namespace App\Services\Sources\Native;

use App\Enums\ListingSort;
use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Services\Listings\Channel\ChannelListingSource;
use App\Services\Listings\FeedSortKey;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\MergeCursor;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\ListingContact;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingPage;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\ListingTranslation;
use App\Services\Sources\Data\MapPoint;
use App\Services\Sources\Data\MapPoints;
use App\Services\Sources\SourceContext;
use Carbon\CarbonImmutable;

/**
 * The native listing driver merges owner and channel listings (WP-103). It resumes an `m1.` cursor of the
 * requested sort at its native position, ignoring any legacy state, and writes a null legacy state.
 * An invalid cursor, a different sort or an ended native stream ends the list quietly.
 */
final readonly class NativeListingDriver implements ListingSource
{
    public function __construct(private NativeListingSource $native, private ChannelListingSource $channels) {}

    public function feed(ListingQuery $query, SourceContext $context): ListingPage
    {
        $after = [];

        if ($query->cursor !== null) {
            $cursor = MergeCursor::decode($query->cursor);

            if ($cursor === null || $cursor->sort !== $query->sort || $cursor->native === null) {
                return new ListingPage([], null);
            }

            $after = $cursor->native;
        }

        $now = CarbonImmutable::now();
        $limit = max(1, $query->limit);
        $owners = $this->native->candidates($query, $context, $after, $now);
        $channels = $this->channels->candidates($query, $context, $after, $now);
        $candidates = [...array_slice($owners, 0, $limit + 1), ...$channels];
        usort($candidates, fn (array $a, array $b): int => FeedSortKey::precedes($query->sort, $a['key'], $a['item']->number, $b['key'], $b['item']->number) ? -1 : 1);
        $next = null;

        if (count($candidates) > $limit) {
            $last = $candidates[$limit - 1];
            $next = (new MergeCursor($query->sort, legacy: null, native: [$last['key'], $last['item']->number]))->encode();
        }

        return new ListingPage(array_column(array_slice($candidates, 0, $limit), 'item'), $next);
    }

    public function count(SearchFilters $filters, SourceContext $context): int
    {
        return $this->native->count($filters) + $this->channels->count($filters);
    }

    public function newSince(SearchFilters $filters, int $since, SourceContext $context): int
    {
        return $this->native->newSince($filters, $since)
            + $this->channels->count($filters, CarbonImmutable::createFromTimestampUTC($since)->addSecond());
    }

    public function flow(SearchFilters $filters, SourceContext $context): FlowEstimate
    {
        $days = NativeListingSource::FLOW_DAYS;

        return new FlowEstimate($this->native->week($filters) + $this->channels->count($filters, CarbonImmutable::now()->subDays($days)), $days, []);
    }

    public function map(SearchFilters $filters, SourceContext $context): MapPoints
    {
        $owners = $this->native->timedMap($filters, $context);
        $channels = $this->channels->timedMap($filters, $context);
        $times = $owners['times'] + $channels['times'];
        $points = [...$owners['map']->points, ...$channels['map']->points];
        usort($points, fn (MapPoint $a, MapPoint $b): int => FeedSortKey::precedes(ListingSort::New, $times[$a->number], $a->number, $times[$b->number], $b->number) ? -1 : 1);

        return new MapPoints(
            array_slice($points, 0, ChannelListingSource::MAP_LIMIT),
            $owners['map']->total + $channels['map']->total,
            $owners['map']->withPoint + $channels['map']->withPoint,
        );
    }

    public function details(int $number, SourceContext $context): ListingDetails
    {
        return ListingNumber::isNative($number) ? $this->native->details($number, $context) : $this->channels->details($number, $context);
    }

    public function preview(int $number, SourceContext $context): ListingSummary
    {
        return ListingNumber::isNative($number) ? $this->native->preview($number, $context)
            : ($this->channels->previews([$number], $context)[$number] ?? throw new SourceNotFound('Listing not found.'));
    }

    public function previews(array $numbers, SourceContext $context): array
    {
        $owners = array_values(array_filter($numbers, ListingNumber::isNative(...)));
        $channels = array_values(array_diff($numbers, $owners));
        $found = $this->native->previews($owners, $context) + $this->channels->previews($channels, $context);

        $ordered = [];
        foreach ($numbers as $number) {
            if (isset($found[$number])) {
                $ordered[$number] = $found[$number];
            }
        }

        return $ordered;
    }

    public function hasContact(int $number, SourceContext $context): bool
    {
        return ! ListingNumber::isNative($number) && $this->channels->hasContact($number);
    }

    public function authorPhoneLabel(int $number, SourceContext $context): ?string
    {
        return ListingNumber::isNative($number) ? null : $this->channels->authorPhoneLabel($number);
    }

    public function contact(int $number, SourceContext $context): ListingContact
    {
        return ListingNumber::isNative($number) ? throw new ContactUnavailable : $this->channels->contact($number);
    }

    public function translation(int $number, SourceContext $context): ListingTranslation
    {
        throw new SourceNotFound('Listing not found.');
    }
}

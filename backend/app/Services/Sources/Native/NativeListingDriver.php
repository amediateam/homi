<?php

namespace App\Services\Sources\Native;

use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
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
use App\Services\Sources\Data\MapPoints;
use App\Services\Sources\SourceContext;
use Carbon\CarbonImmutable;

/**
 * The native listing driver reads HOMI's own listings (WP-100). It resumes an `m1.` cursor of the
 * requested sort at its native position, ignoring any legacy state, and writes a null legacy state.
 * An invalid cursor, a different sort or an ended native stream ends the list quietly.
 */
final readonly class NativeListingDriver implements ListingSource
{
    public function __construct(private NativeListingSource $native) {}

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

        $candidates = $this->native->candidates($query, $context, $after, CarbonImmutable::now());
        $limit = max(1, $query->limit);
        $next = null;

        if (count($candidates) > $limit) {
            $last = $candidates[$limit - 1];
            $next = (new MergeCursor($query->sort, legacy: null, native: [$last['key'], $last['item']->number]))->encode();
        }

        return new ListingPage(array_column(array_slice($candidates, 0, $limit), 'item'), $next);
    }

    public function count(SearchFilters $filters, SourceContext $context): int
    {
        return $this->native->count($filters);
    }

    public function newSince(SearchFilters $filters, int $since, SourceContext $context): int
    {
        return $this->native->newSince($filters, $since);
    }

    public function flow(SearchFilters $filters, SourceContext $context): FlowEstimate
    {
        return new FlowEstimate($this->native->week($filters), NativeListingSource::FLOW_DAYS, []);
    }

    public function map(SearchFilters $filters, SourceContext $context): MapPoints
    {
        return $this->native->map($filters, $context);
    }

    public function details(int $number, SourceContext $context): ListingDetails
    {
        self::requireNative($number);

        return $this->native->details($number, $context);
    }

    public function preview(int $number, SourceContext $context): ListingSummary
    {
        self::requireNative($number);

        return $this->native->preview($number, $context);
    }

    public function previews(array $numbers, SourceContext $context): array
    {
        return $this->native->previews(array_values(array_filter($numbers, ListingNumber::isNative(...))), $context);
    }

    public function hasContact(int $number, SourceContext $context): bool
    {
        self::requireNative($number);

        return false;
    }

    public function authorPhoneLabel(int $number, SourceContext $context): ?string
    {
        self::requireNative($number);

        return null;
    }

    public function contact(int $number, SourceContext $context): ListingContact
    {
        self::requireNative($number);

        throw new ContactUnavailable;
    }

    public function translation(int $number, SourceContext $context): ListingTranslation
    {
        throw new SourceNotFound('Listing not found.');
    }

    private static function requireNative(int $number): void
    {
        if (! ListingNumber::isNative($number)) {
            throw new SourceNotFound('Listing not found.');
        }
    }
}

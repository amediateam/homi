<?php

namespace App\Services\Listings;

use App\Exceptions\Sources\SourceNotFound;
use App\Models\ChannelListing;
use App\Models\ListingMark;
use App\Models\ListingRef;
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
use App\Services\Sources\MeteredListingSource;
use App\Services\Sources\SourceConfig;
use App\Services\Sources\SourceContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hides marked listings even when the upstream source or its caches still have them. While `sources.native_stubs` is
 * on (the end-to-end suite, a database without HOMI's personal tables) no reader here queries `listing_marks`, as
 * `ListingOverlay` does not either: nothing is taken down then.
 */
final readonly class TakedownListingSource implements ListingSource
{
    public function __construct(private ListingSource $source) {}

    public function mergesOwnerListings(): bool
    {
        return $this->source instanceof OwnerListingMerge
            || ($this->source instanceof MeteredListingSource && $this->source->mergesOwnerListings());
    }

    public static function requireVisible(int $number): void
    {
        if (self::isTakenDown($number)) {
            throw new SourceNotFound('Listing not found.');
        }
    }

    /**
     * Whether the number, or the survivor it is merged into, carries a takedown mark, or its author or channel had it
     * removed (WP-112: `removed_at`, which ends by itself when the listing is published again). Never while native
     * stubs answer.
     */
    public static function isTakenDown(int $number): bool
    {
        if (self::stubbed()) {
            return false;
        }

        return ListingMark::query()->whereNotNull('taken_down_at')->where(function (Builder $query) use ($number): void {
            $query->whereKey($number)->orWhereIn('listing_number', ListingRef::query()->whereKey($number)->select('merged_into'));
        })->exists() || ChannelListing::query()->where('number', $number)->whereNotNull('removed_at')->exists();
    }

    public function feed(ListingQuery $query, SourceContext $context): ListingPage
    {
        return $this->source->feed($query, $context);
    }

    public function count(SearchFilters $filters, SourceContext $context): int
    {
        return $this->source->count($filters, $context);
    }

    public function newSince(SearchFilters $filters, int $since, SourceContext $context): int
    {
        return $this->source->newSince($filters, $since, $context);
    }

    public function flow(SearchFilters $filters, SourceContext $context): FlowEstimate
    {
        return $this->source->flow($filters, $context);
    }

    public function map(SearchFilters $filters, SourceContext $context): MapPoints
    {
        return $this->source->map($filters, $context);
    }

    public function details(int $number, SourceContext $context): ListingDetails
    {
        self::requireVisible($number);
        $details = $this->source->details($number, $context);

        if ($details->preview->number !== $number) {
            self::requireVisible($details->preview->number);
        }

        return $details;
    }

    public function preview(int $number, SourceContext $context): ListingSummary
    {
        self::requireVisible($number);
        $preview = $this->source->preview($number, $context);

        if ($preview->number !== $number) {
            self::requireVisible($preview->number);
        }

        return $preview;
    }

    public function previews(array $numbers, SourceContext $context): array
    {
        $hidden = self::takenDown($numbers);
        $visible = array_values(array_filter($numbers, fn (int $number): bool => ! isset($hidden[$number])));

        if ($visible === []) {
            return [];
        }

        $previews = $this->source->previews($visible, $context);
        $aliases = array_filter($previews, fn (ListingSummary $preview, int $asked): bool => $preview->number !== $asked, ARRAY_FILTER_USE_BOTH);
        $hiddenAnswers = self::takenDown(array_values(array_map(fn (ListingSummary $preview): int => $preview->number, $aliases)));

        return array_filter($previews, fn (ListingSummary $preview): bool => ! isset($hiddenAnswers[$preview->number]));
    }

    public function hasContact(int $number, SourceContext $context): bool
    {
        self::requireVisible($number);
        $found = $this->source->hasContact($number, $context);
        self::requireVisible($number);

        return $found;
    }

    public function authorPhoneLabel(int $number, SourceContext $context): ?string
    {
        self::requireVisible($number);
        $label = $this->source->authorPhoneLabel($number, $context);
        self::requireVisible($number);

        return $label;
    }

    public function contact(int $number, SourceContext $context): ListingContact
    {
        self::requireVisible($number);
        $contact = $this->source->contact($number, $context);
        self::requireVisible($number);

        return $contact;
    }

    public function translation(int $number, SourceContext $context): ListingTranslation
    {
        self::requireVisible($number);
        $translation = $this->source->translation($number, $context);
        self::requireVisible($number);

        return $translation;
    }

    /**
     * @param  list<int>  $numbers
     * @return array<int, true>
     */
    private static function takenDown(array $numbers): array
    {
        $marked = [];

        if (self::stubbed()) {
            return $marked;
        }

        foreach (array_chunk($numbers, 1000) as $chunk) {
            foreach (ListingMark::query()->whereKey($chunk)->whereNotNull('taken_down_at')->pluck('listing_number') as $number) {
                $marked[(int) $number] = true;
            }
        }

        return $marked;
    }

    private static function stubbed(): bool
    {
        return app(SourceConfig::class)->nativeStubs();
    }
}

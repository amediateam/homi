<?php

namespace App\Services\Notices;

use App\Enums\ListingSort;
use App\Models\ContactRequest;
use App\Services\Listings\ListingOverlay;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Illuminate\Support\Facades\Config;
use Throwable;

final readonly class SimilarListings
{
    public function __construct(
        private SourceManager $sources,
        private SearchFiltersNormaliser $filters,
        private ListingOverlay $overlay,
    ) {}

    /** @return list<ListingSummary> */
    public function for(ContactRequest $request, SourceContext $context): array
    {
        $listing = $request->ownerListing;
        if ($listing === null || $listing->city === null || $listing->price_usd === null) {
            return [];
        }

        try {
            $band = Config::float('owner.notices.similar_price_band');
            $rooms = $listing->room ? 1 : $listing->rooms;
            $filters = $this->filters->normalise([
                'city' => $listing->city,
                'deal' => 'rent_long',
                'types' => [$listing->room ? 'room' : 'apartment'],
                'rooms_min' => $rooms,
                'rooms_max' => $rooms,
                'price_min' => max(1, (int) ceil($listing->price_usd * (1 - $band))),
                'price_max' => (int) floor($listing->price_usd * (1 + $band)),
            ]);
            $source = $this->sources->listings('source.listings.feed', $context)->source;
            $page = $source->feed(new ListingQuery($filters, ListingSort::New, null, 10), $context);
            $items = $this->overlay->feed($page, $filters, $context)->items;
        } catch (Throwable) {
            return [];
        }

        $items = array_filter($items, static fn (ListingSummary $item): bool => $item->number !== $request->listing_number);

        return array_slice(array_values($items), 0, max(0, Config::integer('owner.notices.similar_count')));
    }
}

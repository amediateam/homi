<?php

namespace App\Services\Listings\Native;

use App\Enums\ContactMode;
use App\Enums\Currency;
use App\Enums\OwnerListingStatus;
use App\Models\HarvestedMedian;
use App\Models\OwnerListing;
use App\Services\Owner\MarketVerdict;
use App\Services\Sources\Data\GeoPoint;
use Carbon\CarbonImmutable;

/**
 * One owner listing with a number, as the mixed feed reads it (WP-86): the form's fields, the shown point — never the
 * true point (SEC-REQ-052), which is not even selected — the public photo addresses of WP-84, and the market verdict
 * against the harvested median given (WP-84's `MedianBook`, `MarketVerdict`); a room has none, because the medians are
 * those of flats. No phone, no author key.
 */
final readonly class NativeRow
{
    /**
     * @param  list<string>  $tenants
     * @param  list<string>  $photos  the public copies' addresses, in order
     */
    public function __construct(
        public int $number,
        public string $id,
        public int $userId,
        public OwnerListingStatus $status,
        public bool $listed,
        public ?string $city,
        public ?string $districtCode,
        public ?string $landmark,
        public ?GeoPoint $shown,
        public bool $room,
        public ?int $rooms,
        public ?int $floor,
        public ?int $floorsTotal,
        public ?float $areaM2,
        public ?int $price,
        public Currency $currency,
        public ?int $priceUsd,
        public ?string $renovation,
        public ?bool $furniture,
        public ?bool $pets,
        public array $tenants,
        public ?string $description,
        public ContactMode $contactMode,
        public ?CarbonImmutable $publishedAt,
        public array $photos,
        public ?HarvestedMedian $median,
        public ?float $delta,
        public ?string $tone,
    ) {}

    /** The columns `from()` reads: never `location`, `phone` or `phone_author_key`. */
    public const array COLUMNS = [
        'id', 'user_id', 'number', 'status', 'held_at', 'withdrawn_at', 'purged_at', 'photo_token', 'photo_set', 'published_at',
        'city', 'district_code', 'landmark', 'shown_location', 'room', 'rooms', 'floor', 'floors_total', 'area_m2', 'price',
        'currency', 'price_usd', 'renovation', 'furniture', 'pets', 'tenants', 'description', 'contact_mode',
    ];

    /** @param  list<string>  $photos */
    public static function from(OwnerListing $listing, array $photos, ?HarvestedMedian $median): self
    {
        $verdict = $listing->room || $median === null || $listing->price_usd === null ? null : MarketVerdict::for($listing->price_usd, $median);

        return new self(
            number: (int) $listing->number,
            id: $listing->id,
            userId: $listing->user_id,
            status: $listing->status,
            listed: $listing->listed(),
            city: $listing->city,
            districtCode: $listing->district_code,
            landmark: $listing->landmark,
            shown: $listing->shown_location,
            room: $listing->room,
            rooms: $listing->rooms,
            floor: $listing->floor,
            floorsTotal: $listing->floors_total,
            areaM2: $listing->area_m2 === null ? null : (float) $listing->area_m2,
            price: $listing->price,
            currency: $listing->currency,
            priceUsd: $listing->price_usd,
            renovation: $listing->renovation,
            furniture: $listing->furniture,
            pets: $listing->pets,
            tenants: $listing->tenants,
            description: $listing->description,
            contactMode: $listing->contact_mode,
            publishedAt: $listing->published_at,
            photos: $photos,
            median: $verdict === null ? null : $median,
            delta: $verdict['delta'] ?? null,
            tone: $verdict['tone'] ?? null,
        );
    }

    /** The rooms the filters count: a room is one. */
    public function roomsCounted(): ?int
    {
        return $this->room ? 1 : $this->rooms;
    }
}

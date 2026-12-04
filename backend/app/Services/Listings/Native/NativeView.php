<?php

namespace App\Services\Listings\Native;

use App\Services\Sources\Data\CityData;
use Carbon\CarbonImmutable;

/**
 * What a native listing is presented in (WP-86): the request's locale and currency, the rate of `GET /reference`
 * (`rates.usd_uzs`), the reference city of the listing (its districts' names and its centre), and the time of the
 * request, so one page is presented against one clock.
 */
final readonly class NativeView
{
    public function __construct(
        public string $locale,
        public string $currency,
        public float $usdUzs,
        public ?CityData $city,
        public CarbonImmutable $now,
    ) {}
}

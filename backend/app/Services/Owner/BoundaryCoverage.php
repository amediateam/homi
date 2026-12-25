<?php

namespace App\Services\Owner;

use App\Exceptions\Sources\SourceUnavailable;
use App\Models\GeoBoundary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;

/**
 * Which codes of `GET /reference` have a row in `geo_boundaries`, for `geo:load-boundaries` and `launch:check`. A city
 * without a boundary refuses every point of its owners' forms (`PlaceLookup::inside()`), a district without one is only
 * not filled in from the point. It reads codes, never a shape, so it answers on SQLite too.
 */
final class BoundaryCoverage
{
    public function __construct(private readonly SourceManager $sources) {}

    /**
     * @return array<string, list<string>> the district codes of each reference city
     *
     * @throws SourceUnavailable when the source of the reference cannot answer
     */
    public function reference(): array
    {
        $context = new SourceContext(config()->string('app.locale'), 'USD');
        $known = [];

        foreach ($this->sources->reference('source.reference', $context)->source->reference($context)->cities as $city) {
            $known[$city->code] = array_map(fn ($district): string => $district->code, $city->districts);
        }

        return $known;
    }

    public function hasCountry(): bool
    {
        return GeoBoundary::query()->where('kind', GeoBoundary::COUNTRY)->exists();
    }

    /**
     * @param  array<array-key, list<string>>  $reference  what `reference()` answered
     * @return list<string> the city codes without a boundary
     */
    public function missingCities(array $reference): array
    {
        return array_values(array_diff(array_map(strval(...), array_keys($reference)), GeoBoundary::query()->where('kind', GeoBoundary::CITY)->pluck('code')->all()));
    }

    /**
     * @param  array<array-key, list<string>>  $reference  what `reference()` answered
     * @return list<string> the district codes without a boundary, as `city/district`
     */
    public function missingDistricts(array $reference): array
    {
        $loaded = GeoBoundary::query()->where('kind', GeoBoundary::DISTRICT)->get(['city_code', 'code'])
            ->map(fn (GeoBoundary $row): string => $row->city_code.'/'.$row->code)->all();
        $known = [];

        foreach ($reference as $city => $districts) {
            foreach ($districts as $district) {
                $known[] = $city.'/'.$district;
            }
        }

        return array_values(array_diff($known, $loaded));
    }
}

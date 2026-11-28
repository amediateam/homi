<?php

namespace Database\Factories;

use App\Models\RadarFilterSet;
use App\Services\Search\SearchFilters;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The filter set of a Tashkent long-rent search with a unique `price_max`, not polled yet and due now. `filters()`
 * sets other filters with their key, hash, city and deal.
 *
 * @extends Factory<RadarFilterSet>
 */
class RadarFilterSetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            ...RadarFilterSet::filterAttributes(SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, 'price_max' => $this->faker->unique()->numberBetween(100, 9_999_999)])),
            'seen_numbers' => [],
            'baseline_at' => null,
            'last_polled_at' => null,
            'next_poll_at' => now(),
            'failures' => 0,
        ];
    }

    /**
     * Normalised filters over the defaults, with their key, hash, city and deal.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function filters(array $overrides): static
    {
        return $this->state(fn (): array => RadarFilterSet::filterAttributes(SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, ...$overrides])));
    }
}

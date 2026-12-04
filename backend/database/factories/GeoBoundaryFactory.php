<?php

namespace Database\Factories;

use App\Models\GeoBoundary;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A boundary row with a small square around Tashkent's centre (EWKT: PostGIS reads it into the column, SQLite keeps
 * the text). `geo:load-boundaries` is the way real rows are written.
 *
 * @extends Factory<GeoBoundary>
 */
class GeoBoundaryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => GeoBoundary::CITY,
            'code' => fake()->unique()->slug(1),
            'city_code' => null,
            'geom' => 'SRID=4326;MULTIPOLYGON(((69.1 41.2,69.4 41.2,69.4 41.4,69.1 41.4,69.1 41.2)))',
            'source' => 'test',
            'licence' => 'test',
            'attribution' => 'test',
            'loaded_at' => now(),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\ReferenceCity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A city without areas. `reference:load` is the way real rows are written.
 *
 * @extends Factory<ReferenceCity>
 */
class ReferenceCityFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $name = fake()->unique()->city();

        return [
            'code' => fake()->unique()->slug(2),
            'name_ru' => $name,
            'name_uz' => $name,
            'name_en' => $name,
            'lat' => 41.3,
            'lon' => 69.2,
            'zoom' => 12,
            'is_region' => false,
            'has_metro' => false,
            'price_presets' => ['rent_long' => [300, 500]],
            'position' => 0,
        ];
    }
}

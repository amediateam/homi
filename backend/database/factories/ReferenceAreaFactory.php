<?php

namespace Database\Factories;

use App\Models\ReferenceArea;
use App\Models\ReferenceCity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A district of a city.
 *
 * @extends Factory<ReferenceArea>
 */
class ReferenceAreaFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $name = fake()->unique()->streetName();

        return [
            'reference_city_id' => ReferenceCity::factory(),
            'kind' => ReferenceArea::DISTRICT,
            'code' => fake()->unique()->slug(2),
            'name_ru' => $name,
            'name_uz' => $name,
            'name_en' => $name,
            'position' => 0,
        ];
    }
}

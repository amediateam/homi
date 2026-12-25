<?php

namespace App\Models;

use Database\Factories\ReferenceCityFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A city or a region of HOMI's reference data (WP-96); a region (`is_region`) lists its towns and districts as areas.
 * Rows are written by `reference:load` from `resources/reference/reference.json`; listings and radars name a city by
 * its `code`.
 *
 * @property int $id
 * @property string $code
 * @property string $name_ru
 * @property string $name_uz
 * @property string $name_en
 * @property float $lat
 * @property float $lon
 * @property int $zoom
 * @property bool $is_region
 * @property bool $has_metro
 * @property array<string, list<int>> $price_presets some deals => whole USD
 * @property int $position
 * @property-read Collection<int, ReferenceArea> $areas
 */
class ReferenceCity extends Model
{
    /** @use HasFactory<ReferenceCityFactory> */
    use HasFactory;

    protected $fillable = ['code', 'name_ru', 'name_uz', 'name_en', 'lat', 'lon', 'zoom', 'is_region', 'has_metro', 'price_presets', 'position'];

    /** @return HasMany<ReferenceArea, $this> */
    public function areas(): HasMany
    {
        return $this->hasMany(ReferenceArea::class)->orderBy('position');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lon' => 'float',
            'zoom' => 'integer',
            'is_region' => 'boolean',
            'has_metro' => 'boolean',
            'price_presets' => 'array',
            'position' => 'integer',
        ];
    }
}

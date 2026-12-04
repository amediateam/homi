<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GeoBoundaryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One of HOMI's own boundaries (WP-84, DEC-79): the country, a city or a district of a city, with the dataset's
 * source, licence and attribution (Q-DATA-051). `geom` is a PostGIS multipolygon, written and read only by
 * `geo:load-boundaries` and `PostgisPlaceLookup` through SQL; the model never reads it.
 *
 * @property int $id
 * @property string $kind
 * @property string $code
 * @property string|null $city_code
 * @property string $source
 * @property string $licence
 * @property string $attribution
 * @property CarbonImmutable $loaded_at
 */
class GeoBoundary extends Model
{
    /** @use HasFactory<GeoBoundaryFactory> */
    use HasFactory;

    public const string COUNTRY = 'country';

    public const string CITY = 'city';

    public const string DISTRICT = 'district';

    public $timestamps = false;

    protected $fillable = ['kind', 'code', 'city_code', 'source', 'licence', 'attribution', 'loaded_at'];

    /** @var list<string> */
    protected $hidden = ['geom'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['loaded_at' => 'immutable_datetime'];
    }
}

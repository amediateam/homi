<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HarvestedMedianFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A legacy median harvested from a fetched card (WP-84 part B, `HarvestMedian`): per city, district (`''` for the
 * city scope), rooms and deal. A composite key, so rows are written with `upsert()` and only read through the model.
 *
 * @property string $city
 * @property string $district_code
 * @property int $rooms
 * @property string $deal
 * @property int $value_usd
 * @property int $n
 * @property CarbonImmutable $updated
 * @property CarbonImmutable $harvested_at
 */
class HarvestedMedian extends Model
{
    /** @use HasFactory<HarvestedMedianFactory> */
    use HasFactory;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'city';

    protected $keyType = 'string';

    protected $fillable = ['city', 'district_code', 'rooms', 'deal', 'value_usd', 'n', 'updated', 'harvested_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rooms' => 'integer',
            'value_usd' => 'integer',
            'n' => 'integer',
            'updated' => 'immutable_date',
            'harvested_at' => 'immutable_datetime',
        ];
    }
}

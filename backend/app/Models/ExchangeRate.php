<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The sums one unit of a currency costs, with the day the rate is of (WP-96): one row per currency. HOMI holds only
 * the dollar, from the Central Bank's daily rate (`reference:refresh-rate`); `reference:load` writes the first value.
 *
 * @property int $id
 * @property string $currency
 * @property float $rate
 * @property CarbonImmutable $rated_on
 */
class ExchangeRate extends Model
{
    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory;

    public const string USD = 'USD';

    protected $fillable = ['currency', 'rate', 'rated_on'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['rate' => 'float', 'rated_on' => 'immutable_date'];
    }
}

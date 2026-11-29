<?php

namespace App\Models;

use App\Services\Search\SearchFilters;
use Carbon\CarbonImmutable;
use Database\Factories\RadarFilterSetFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * One distinct filter set of the active radars (WP-46, `25` §5): the poller reads the listing source once per set and
 * remembers the newest numbers it saw. `App\Services\Delivery\FilterSetRegistry` writes it from the radars,
 * `App\Jobs\Radar\PollFilterSet` polls it, and `App\Services\Delivery\RadarMatcher` fans its new listings out to the
 * radars it `holds()`.
 *
 * The key is not `filters_hash` alone (decision of the integrator after the WP-45 security review):
 * `SearchFilters::canonicalHash()` sorts the polygon's vertices, so two different areas drawn through the same
 * vertices share a hash, and one poll would serve both. `keyFor()` is SHA-256 of the hash, `:` and
 * `SearchFilters::polygonDigest()` (the vertices in their drawn order, or `none`); like the hash it ignores
 * `posted_days`. `filters_hash` keeps its own indexed column, so the radars of a set are found by their hash and kept
 * when `keyFor()` of their filters equals the set's key. `filters` is the 25-key object with `posted_days` null.
 *
 * @property string $key
 * @property string $filters_hash
 * @property array<string, mixed> $filters
 * @property string $city
 * @property string $deal
 * @property list<int> $seen_numbers
 * @property CarbonImmutable|null $watermark_at
 * @property CarbonImmutable|null $baseline_at
 * @property CarbonImmutable|null $last_polled_at
 * @property CarbonImmutable $next_poll_at
 * @property int $failures
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class RadarFilterSet extends Model
{
    /** @use HasFactory<RadarFilterSetFactory> */
    use HasFactory;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'key', 'filters_hash', 'filters', 'city', 'deal', 'seen_numbers', 'watermark_at', 'baseline_at', 'last_polled_at',
        'next_poll_at', 'failures',
    ];

    /**
     * The column defaults, so a new instance reads as the row it becomes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'seen_numbers' => '[]',
        'failures' => 0,
    ];

    /** The key of the set of these filters: SHA-256 in hex of `canonicalHash()`, `:` and `polygonDigest()`. */
    public static function keyFor(SearchFilters $filters): string
    {
        return hash('sha256', $filters->canonicalHash().':'.$filters->polygonDigest());
    }

    /**
     * The columns that follow from the filters: the key, the hash, the 25-key object with `posted_days` null, the city
     * and the deal.
     *
     * @return array{key: string, filters_hash: string, filters: array<string, mixed>, city: string, deal: string}
     */
    public static function filterAttributes(SearchFilters $filters): array
    {
        return [
            'key' => self::keyFor($filters),
            'filters_hash' => $filters->canonicalHash(),
            'filters' => [...$filters->toArray(), 'posted_days' => null],
            'city' => $filters->city,
            'deal' => $filters->deal->value,
        ];
    }

    /** The stored filters as the search they are. */
    public function searchFilters(): SearchFilters
    {
        return SearchFilters::fromNormalised($this->filters);
    }

    /**
     * The active radars of the set's hash (served by the index on `radars` (`active`, `filters_hash`)). A radar with
     * another area through the same vertices shares the hash: `holds()` tells it apart.
     *
     * @return Builder<Radar>
     */
    public function activeRadars(): Builder
    {
        return Radar::query()->where('filters_hash', $this->filters_hash)->where('active', true);
    }

    /** Whether the radar's present filters are this set's search: its hash, and its key with the polygon as drawn. */
    public function holds(Radar $radar): bool
    {
        return $radar->filters_hash === $this->filters_hash && self::keyFor($radar->searchFilters()) === $this->key;
    }

    /**
     * Only sets whose hash an active radar carries, in SQL. A polygon twin passes too; `holds()` decides it.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithActiveRadar(Builder $query): void
    {
        $query->whereExists(self::activeRadarOfHash(...));
    }

    /**
     * Only sets whose hash no active radar carries.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithoutActiveRadar(Builder $query): void
    {
        $query->whereNotExists(self::activeRadarOfHash(...));
    }

    private static function activeRadarOfHash(QueryBuilder $radars): void
    {
        $radars->select(DB::raw(1))->from('radars')
            ->whereColumn('radars.filters_hash', 'radar_filter_sets.filters_hash')
            ->where('radars.active', true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'seen_numbers' => 'array',
            'watermark_at' => 'datetime',
            'baseline_at' => 'datetime',
            'last_polled_at' => 'datetime',
            'next_poll_at' => 'datetime',
            'failures' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}

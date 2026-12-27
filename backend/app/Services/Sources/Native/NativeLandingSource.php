<?php

namespace App\Services\Sources\Native;

use App\Enums\Deal;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\HarvestedMedian;
use App\Services\Listings\Channel\ChannelLanding;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Owner\MedianBook;
use App\Services\Parsing\PiiMasker;
use App\Services\Search\FilterRejected;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Contracts\LandingSource;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Data\LandingLive;
use App\Services\Sources\Data\LandingPins;
use App\Services\Sources\Legacy\LegacyLandingSource;
use App\Services\Sources\Legacy\Translators\LandingTranslation;
use App\Services\Sources\SourceContext;
use App\Support\Brand;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * The public landing over the default Tashkent searches (WP-101, DEC-157): the owners' flats for rent and the channels'
 * flats for rent and for sale (WP-110). Only the fields of the landing contract reach the cache. The rows, previews and
 * exact coordinates never enter it.
 *
 * @phpstan-import-type LandingItems from NativeListingSource
 * @phpstan-import-type LandingFlat from ChannelLanding
 * @phpstan-import-type LandingGroup from ChannelLanding
 */
final readonly class NativeLandingSource implements LandingSource
{
    /** The image bounds in degrees from frontend/landing/scripts/render-map.mjs. */
    public const float WEST = 69.08;

    public const float SOUTH = 41.22;

    public const float EAST = 69.42;

    public const float NORTH = 41.38;

    private const string KEY = 'landing:native:v2';

    private const int CACHE_SECONDS = 60;

    private const int LATEST = 6;

    private const int PINS = 300;

    /** The landing calls a flat a bargain from 20 % below its median. */
    private const float BARGAIN = 0.2;

    public function __construct(
        private NativeListingSource $listings,
        private ChannelLanding $channels,
        private SearchFiltersNormaliser $normaliser,
    ) {}

    public function live(SourceContext $context): LandingLive
    {
        return LandingLive::fromArray($this->answer('live', 'rent', $context->locale));
    }

    public function pins(string $deal, SourceContext $context): LandingPins
    {
        return LandingPins::fromArray($this->answer('pins', $deal, $context->locale));
    }

    /**
     * A switch-off of the owners' listings must bypass a warm answer. A renamed or missing bot also invalidates its links.
     * On concurrent misses the next caller checks the cache again under the lock.
     *
     * @return array<string, mixed>
     */
    private function answer(string $method, string $deal, string $locale): array
    {
        $deal = $deal === 'sale' ? Deal::Sale : Deal::RentLong;
        $owners = $deal === Deal::RentLong && NativeListingSource::public();
        $key = self::KEY.":{$method}:{$deal->value}:{$locale}:".($owners ? 'owners:' : 'channels:').Brand::botUsername();
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            return Cache::lock("{$key}:build", self::CACHE_SECONDS)->block(2, fn (): array => Cache::remember(
                $key, now()->addSeconds(self::CACHE_SECONDS), fn (): array => $this->build($method, $deal, $locale, $owners),
            ));
        } catch (LockTimeoutException $error) {
            throw new SourceUnavailable(previous: $error);
        }
    }

    /** @return array<string, mixed> */
    private function build(string $method, Deal $deal, string $locale, bool $owners): array
    {
        $now = CarbonImmutable::now();
        $context = SourceContext::system($locale);
        $filters = $this->filters($deal);
        $flats = [];
        $book = [];

        if ($owners) {
            $search = $this->listings->landingRows($filters, $context, $now, photos: $method === 'pins');
            $flats = self::ownerFlats($search['items']);
            $book = $search['medians'];
        } elseif ($deal === Deal::RentLong && $this->channels->any($filters)) {
            $book = MedianBook::forCity($filters->city);
        }

        return $method === 'live' ? $this->buildLive($flats, $book, $filters, $context, $now)
            : $this->buildPins($flats, $book, $filters, $context, $now);
    }

    private function filters(Deal $deal): SearchFilters
    {
        try {
            return $this->normaliser->normalise(['city' => 'tashkent', 'deal' => $deal->value]);
        } catch (FilterRejected $error) {
            throw new SourceUnavailable('The landing search is unavailable.', $error);
        }
    }

    /**
     * @param  LandingItems  $items
     * @return list<LandingFlat>
     */
    private static function ownerFlats(array $items): array
    {
        $flats = [];
        foreach (array_diff_key($items, LegacyLandingSource::withdrawnNumbers(array_keys($items))) as ['row' => $row, 'summary' => $summary]) {
            if ($row->rooms !== null && $row->priceUsd !== null && $row->publishedAt !== null) {
                $flats[] = [
                    'summary' => $summary, 'rooms' => $row->rooms, 'usd' => $row->priceUsd, 'delta' => $row->delta, 'tone' => $row->tone,
                    'at' => $row->publishedAt, 'shown' => $row->shown, 'owner' => true,
                ];
            }
        }

        return $flats;
    }

    /**
     * @param  list<LandingFlat>  $flats  of the owners
     * @param  array<int, HarvestedMedian>  $book
     * @return array<string, mixed>
     */
    private function buildLive(array $flats, array $book, SearchFilters $filters, SourceContext $context, CarbonImmutable $now): array
    {
        $translation = new LandingTranslation('native:live');
        $dayStart = $now->subDay();
        $weekStart = $now->subDays(NativeListingSource::FLOW_DAYS);
        $groups = [];
        foreach ($flats as $flat) {
            $groups[] = [
                'district' => $flat['summary']->districtCode, 'rooms' => $flat['rooms'], 'all' => 1,
                'week' => (int) ($flat['at'] >= $weekStart), 'day' => (int) ($flat['at'] >= $dayStart),
            ];
        }
        array_push($groups, ...$this->channels->groups($filters, $weekStart, $dayStart));

        $total = $day = $week = $demo = $demoWeek = 0;
        foreach ($groups as $group) {
            $total += $group['all'];
            $day += $group['day'];
            $week += $group['week'];
            if ($group['rooms'] === 2 && in_array($group['district'], ['chilonzor', 'mirobod'], true)) {
                $demo += $group['all'];
                $demoWeek += $group['week'];
            }
        }

        $latest = [];
        foreach (self::merged($flats, $this->channels->newest($filters, $context, $now, $book, self::LATEST), self::LATEST) as $flat) {
            $latest[] = self::card($flat, $translation) + ['seen_at' => $flat['at']->toIso8601String()];
        }

        return [
            'now' => $now->toIso8601String(),
            'generated_at' => $now->toIso8601String(),
            'day' => $day,
            'week' => $week,
            'latest' => $latest,
            'sheet' => [
                'all' => ['count' => $total, 'per_day' => $week / NativeListingSource::FLOW_DAYS],
                'demo' => ['count' => $demo, 'per_day' => $demoWeek / NativeListingSource::FLOW_DAYS],
            ],
            'showcase' => [
                'rent' => self::showcase($groups),
                'sale' => self::showcase($this->channels->groups($this->filters(Deal::Sale), $weekStart, $dayStart)),
            ],
        ];
    }

    /**
     * @param  list<LandingGroup>  $groups
     * @return list<array{district_code: string, count: int}>
     */
    private static function showcase(array $groups): array
    {
        $districts = [];
        foreach ($groups as ['district' => $district, 'all' => $count]) {
            if ($district !== null) {
                $districts[$district] = ($districts[$district] ?? 0) + $count;
            }
        }
        arsort($districts, SORT_NUMERIC);

        return array_map(fn (string $code, int $count): array => ['district_code' => $code, 'count' => $count], array_keys($districts), array_values($districts));
    }

    /**
     * The newest of both origins.
     *
     * @param  list<LandingFlat>  $owners
     * @param  list<LandingFlat>  $channels
     * @return list<LandingFlat>
     */
    private static function merged(array $owners, array $channels, int $limit): array
    {
        $flats = [...$owners, ...$channels];
        usort($flats, fn (array $a, array $b): int => [$b['at'], $b['summary']->number] <=> [$a['at'], $a['summary']->number]);

        return array_slice($flats, 0, $limit);
    }

    /**
     * All fresh comparisons can contribute to the weekly count, including a city fallback.
     * Only district medians for one to three rooms appear in the savings calculator.
     *
     * @param  list<LandingFlat>  $flats  of the owners
     * @param  array<int, HarvestedMedian>  $book
     * @return array<string, mixed>
     */
    private function buildPins(array $flats, array $book, SearchFilters $filters, SourceContext $context, CarbonImmutable $now): array
    {
        $translation = new LandingTranslation('native:pins');
        $oldest = MedianBook::oldestKept();
        $fresh = array_filter($book, fn (HarvestedMedian $median): bool => $median->updated >= $oldest);
        $medians = [];
        foreach ($fresh as $median) {
            if ($median->district_code !== '' && $median->rooms >= 1 && $median->rooms <= 3) {
                $medians[] = [
                    'district_code' => $median->district_code, 'rooms' => $median->rooms,
                    'median_usd' => $median->value_usd, 'n' => $median->n,
                ];
            }
        }

        $weekStart = $now->subDays(NativeListingSource::FLOW_DAYS);
        $bargains = $this->channels->bargains($filters, $weekStart, $fresh, self::BARGAIN);
        $placed = [];
        foreach ($flats as $flat) {
            $bargains += (int) ($flat['delta'] !== null && $flat['delta'] <= -self::BARGAIN && $flat['at'] >= $weekStart);
            if ($flat['shown'] !== null && self::project($flat['shown']) !== null) {
                $placed[] = $flat;
            }
        }

        $image = [
            new GeoPoint(self::SOUTH, self::WEST), new GeoPoint(self::SOUTH, self::EAST),
            new GeoPoint(self::NORTH, self::EAST), new GeoPoint(self::NORTH, self::WEST),
        ];
        $pins = [];
        foreach (self::merged($placed, $this->channels->newest($filters, $context, $now, $book, self::PINS, $image), self::PINS) as $flat) {
            $position = $flat['shown'] === null ? null : self::project($flat['shown']);
            if ($position === null) {
                continue;
            }

            $summary = $flat['summary'];
            $point = $translation->text($summary->landmark, null)['point'] ?? null;
            $pins[] = self::card($flat, $translation) + $position + [
                'floor' => $summary->floor,
                'floors_total' => $summary->floorsTotal,
                'point' => $point !== null && self::readsClean($point) ? $point : null,
                'photo_url' => $summary->photosPreview[0] ?? null,
                'age_min' => max(0, (int) $flat['at']->diffInMinutes($now, false)),
                'is_owner' => $flat['owner'], 'in_all' => true, 'in_rooms' => true,
            ];
        }

        return [
            'generated_at' => $now->toIso8601String(),
            'bargains_week' => $fresh === [] ? null : $bargains,
            'pins' => $pins,
            'medians' => $medians,
        ];
    }

    /**
     * @param  LandingFlat  $flat
     * @return array<string, mixed>
     */
    private static function card(array $flat, LandingTranslation $translation): array
    {
        $summary = $flat['summary'];

        return [
            'number' => $summary->number,
            'rooms' => $flat['rooms'],
            'price_usd' => $flat['usd'],
            'delta_pct' => $flat['delta'] === null ? null : (int) round($flat['delta'] * 100),
            'tone' => $flat['tone'],
            'area' => $summary->areaTotal,
            'district' => $summary->districtName === null ? null : ['code' => $summary->districtCode, 'name' => $summary->districtName],
            'link' => $translation->link($summary->number),
        ];
    }

    /**
     * The public site shows a landmark only as its author wrote it: one with a masked number, or in which the reader's
     * masker still finds a contact (other digits, unusual separators, a spaced handle), is left out whole.
     */
    private static function readsClean(#[\SensitiveParameter] string $landmark): bool
    {
        // `**` is in every masked number: an owner's keeps its last two digits, a channel's keeps none.
        return ! str_contains($landmark, '**') && PiiMasker::forReader($landmark) === $landmark;
    }

    /**
     * Web Mercator percentages from the top left of the image. Test the bounds before rounding.
     *
     * @return array{x: float, y: float}|null
     */
    private static function project(GeoPoint $shown): ?array
    {
        if ($shown->lon < self::WEST || $shown->lon > self::EAST || $shown->lat < self::SOUTH || $shown->lat > self::NORTH) {
            return null;
        }

        $mercator = static fn (float $lat): float => log(tan(M_PI / 4 + deg2rad($lat) / 2));
        $top = $mercator(self::NORTH);

        return [
            'x' => round(100 * ($shown->lon - self::WEST) / (self::EAST - self::WEST), 2),
            'y' => round(100 * ($top - $mercator($shown->lat)) / ($top - $mercator(self::SOUTH)), 2),
        ];
    }
}

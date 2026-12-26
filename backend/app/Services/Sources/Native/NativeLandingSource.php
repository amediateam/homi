<?php

namespace App\Services\Sources\Native;

use App\Enums\Deal;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\HarvestedMedian;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Listings\Native\NativeRow;
use App\Services\Listings\PhoneMasker;
use App\Services\Owner\MedianBook;
use App\Services\Parsing\PiiMasker;
use App\Services\Search\FilterRejected;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Contracts\LandingSource;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Data\LandingLive;
use App\Services\Sources\Data\LandingPins;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Legacy\LegacyLandingSource;
use App\Services\Sources\Legacy\Translators\LandingTranslation;
use App\Services\Sources\SourceContext;
use App\Support\Brand;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * The public landing over the default Tashkent rental search (WP-101, DEC-157). Only the fields of the
 * landing contract reach the cache. The rows, previews and exact coordinates never enter it.
 *
 * @phpstan-import-type LandingItems from NativeListingSource
 */
final readonly class NativeLandingSource implements LandingSource
{
    /** The image bounds in degrees from frontend/landing/scripts/render-map.mjs. */
    public const float WEST = 69.08;

    public const float SOUTH = 41.22;

    public const float EAST = 69.42;

    public const float NORTH = 41.38;

    private const string KEY = 'landing:native:v1';

    private const int CACHE_SECONDS = 60;

    public function __construct(
        private NativeListingSource $listings,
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
     * A switch-off must bypass a warm public answer. A renamed or missing bot also invalidates its links.
     * On concurrent misses the next caller checks the cache again under the lock.
     *
     * @return array<string, mixed>
     */
    private function answer(string $method, string $deal, string $locale): array
    {
        $public = NativeListingSource::public() && $deal === 'rent';
        $key = self::KEY.":{$method}:{$deal}:{$locale}:".($public ? 'public:'.Brand::botUsername() : 'empty');
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            return Cache::lock("{$key}:build", self::CACHE_SECONDS)->block(2, fn (): array => Cache::remember(
                $key, now()->addSeconds(self::CACHE_SECONDS), fn (): array => $this->build($method, $locale, $public),
            ));
        } catch (LockTimeoutException $error) {
            throw new SourceUnavailable(previous: $error);
        }
    }

    /** @return array<string, mixed> */
    private function build(string $method, string $locale, bool $public): array
    {
        $now = CarbonImmutable::now();
        $items = [];
        $medians = [];

        if ($public) {
            try {
                $filters = $this->normaliser->normalise(['city' => 'tashkent', 'deal' => Deal::RentLong->value]);
            } catch (FilterRejected $error) {
                throw new SourceUnavailable('The landing search is unavailable.', $error);
            }

            $search = $this->listings->landingRows($filters, SourceContext::system($locale), $now, photos: $method === 'pins');
            $items = array_diff_key($search['items'], LegacyLandingSource::withdrawnNumbers(array_keys($search['items'])));
            $medians = $search['medians'];
        }

        return $method === 'live' ? self::buildLive($items, $now) : self::buildPins($items, $medians, $now);
    }

    /**
     * @param  LandingItems  $items
     * @return array<string, mixed>
     */
    private static function buildLive(array $items, CarbonImmutable $now): array
    {
        $translation = new LandingTranslation('native:live');
        $dayStart = $now->subDay();
        $weekStart = $now->subDays(NativeListingSource::FLOW_DAYS);
        $day = $week = $demo = $demoWeek = 0;
        $latest = [];
        $districts = [];

        foreach ($items as ['row' => $row, 'summary' => $summary]) {
            $recent = $row->publishedAt >= $weekStart;
            $day += (int) ($row->publishedAt >= $dayStart);
            $week += (int) $recent;
            if ($row->rooms === 2 && in_array($row->districtCode, ['chilonzor', 'mirobod'], true)) {
                $demo++;
                $demoWeek += (int) $recent;
            }

            if ($row->districtCode !== null) {
                $districts[$row->districtCode] = ($districts[$row->districtCode] ?? 0) + 1;
            }

            if (count($latest) < 6) {
                $latest[] = self::card($row, $summary, $translation) + ['seen_at' => $summary->postedAt];
            }
        }

        arsort($districts, SORT_NUMERIC);
        $showcase = [];
        foreach ($districts as $code => $count) {
            $showcase[] = ['district_code' => $code, 'count' => $count];
        }

        return [
            'now' => $now->toIso8601String(),
            'generated_at' => $now->toIso8601String(),
            'day' => $day,
            'week' => $week,
            'latest' => $latest,
            'sheet' => [
                'all' => ['count' => count($items), 'per_day' => $week / NativeListingSource::FLOW_DAYS],
                'demo' => ['count' => $demo, 'per_day' => $demoWeek / NativeListingSource::FLOW_DAYS],
            ],
            'showcase' => ['rent' => $showcase, 'sale' => []],
        ];
    }

    /**
     * All fresh comparisons can contribute to the weekly count, including a city fallback.
     * Only district medians for one to three rooms appear in the savings calculator.
     *
     * @param  LandingItems  $items
     * @param  array<int, HarvestedMedian>  $book
     * @return array<string, mixed>
     */
    private static function buildPins(array $items, array $book, CarbonImmutable $now): array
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
        $bargains = 0;
        $pins = [];
        foreach ($items as ['row' => $row, 'summary' => $summary]) {
            if ($row->delta !== null && $row->delta <= -0.2 && $row->publishedAt >= $weekStart) {
                $bargains++;
            }

            if (count($pins) >= 300 || $row->shown === null || ($position = self::project($row->shown)) === null) {
                continue;
            }

            $point = $translation->text($summary->landmark, null)['point'] ?? null;
            $pins[] = self::card($row, $summary, $translation) + $position + [
                'floor' => $summary->floor,
                'floors_total' => $summary->floorsTotal,
                'point' => $point !== null && self::readsClean($point) ? $point : null,
                'photo_url' => $summary->photosPreview[0] ?? null,
                'age_min' => max(0, (int) $row->publishedAt?->diffInMinutes($now, false)),
                'is_owner' => true, 'in_all' => true, 'in_rooms' => true,
            ];
        }

        return [
            'generated_at' => $now->toIso8601String(),
            'bargains_week' => $fresh === [] ? null : $bargains,
            'pins' => $pins,
            'medians' => $medians,
        ];
    }

    /** @return array<string, mixed> */
    private static function card(NativeRow $row, ListingSummary $summary, LandingTranslation $translation): array
    {
        return [
            'number' => $row->number,
            'rooms' => $row->rooms,
            'price_usd' => $row->priceUsd,
            'delta_pct' => $row->delta === null ? null : (int) round($row->delta * 100),
            'tone' => $row->tone,
            'area' => $summary->areaTotal,
            'district' => $summary->districtName === null ? null : ['code' => $summary->districtCode, 'name' => $summary->districtName],
            'link' => $translation->link($row->number),
        ];
    }

    /**
     * The public site shows a landmark only as the owner wrote it: one with a masked number, or in which the reader's
     * masker still finds a contact (other digits, unusual separators, a spaced handle), is left out whole.
     */
    private static function readsClean(#[\SensitiveParameter] string $landmark): bool
    {
        return preg_match(PhoneMasker::MASKED_PATTERN, $landmark) === 0 && PiiMasker::forReader($landmark) === $landmark;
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

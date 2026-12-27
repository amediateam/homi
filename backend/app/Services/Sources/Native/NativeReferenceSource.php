<?php

namespace App\Services\Sources\Native;

use App\Enums\Deal;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ExchangeRate;
use App\Models\ReferenceArea;
use App\Models\ReferenceCity;
use App\Services\Listings\Channel\ChannelListingSource;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Reference\ReferenceFile;
use App\Services\Search\SearchCities;
use App\Services\Sources\Contracts\ReferenceSource;
use App\Services\Sources\Data\CityStats;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\SourceContext;
use App\Support\MapTiles;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The `native` driver of the reference capability (WP-96, DEC-154): `GET /reference` and `GET /cities` from HOMI's own
 * database and data file. Without a loaded city both answer `503 source_unavailable`, since an empty directory would
 * leave the Mini App without a city to pick; without a stored rate `GET /reference` does, and so does a data file it
 * cannot read.
 *
 * `GET /cities` counts listed rentals and sales on each call. Regions include the cities they cover (WP-100, DEC-156).
 * No city has a typical price yet and `has_median` is false. Only `GET /reference` is cached per language
 * (`reference.cache_seconds`). A load or a new rate renews the version through `forget()`, so an answer whose build
 * began before the change lands under the old version and is never read.
 */
final class NativeReferenceSource implements ReferenceSource
{
    private const string KEY = 'reference:native:v1:';

    private const string VERSION = 'reference:native:version';

    public function __construct(
        private readonly Repository $cache,
        private readonly ReferenceFile $file,
    ) {}

    public static function forget(Repository $cache): void
    {
        $cache->forever(self::VERSION, (string) Str::ulid());
    }

    public function reference(SourceContext $context): ReferenceData
    {
        $version = $this->cache->get(self::VERSION);
        $data = $this->cache->remember(
            self::KEY.(is_string($version) ? $version : 'first').":{$context->locale}",
            Config::integer('reference.cache_seconds'),
            fn (): array => $this->build($context->locale),
        );

        // HOMI's tile address stays out of the cached answer, so a changed MAP_TILES_URL applies at once.
        return ReferenceData::fromArray($data)->withTilesUrl(MapTiles::url());
    }

    public function cities(SourceContext $context): array
    {
        $cities = $this->loadedCities();
        $counts = ChannelListingSource::countsByCity();
        $rent = Deal::RentLong->value;
        foreach (NativeListingSource::countsByCity() as $city => $count) {
            $counts[$city][$rent] = ($counts[$city][$rent] ?? 0) + $count;
        }

        $zero = array_fill_keys(Deal::values(), 0);
        $totals = [];
        foreach ($counts as $city => $deals) {
            foreach (SearchCities::reaching($city) as $code) {
                $totals[$code] ??= $zero;
                foreach ($deals as $deal => $count) {
                    $totals[$code][$deal] += $count;
                }
            }
        }

        return array_map(
            fn (ReferenceCity $city): CityStats => new CityStats(
                code: $city->code,
                counts: $totals[$city->code] ?? $zero,
                pricePresets: $city->price_presets,
                typicalPrice: [],
            ),
            $cities,
        );
    }

    /**
     * The answer in the array shape of the stub fixtures: the cache store may serialise, and no class is read from it.
     *
     * @return array<string, mixed>
     */
    private function build(string $locale): array
    {
        $cities = $this->loadedCities(['areas']);
        $rate = ExchangeRate::query()->where('currency', ExchangeRate::USD)->first() ?? throw new SourceUnavailable('No exchange rate is stored.');
        $name = "name_{$locale}";
        $areas = fn (ReferenceCity $city, string $kind): array => $city->areas
            ->where('kind', $kind)
            ->map(fn (ReferenceArea $area): array => ['code' => $area->code, 'name' => (string) $area->getAttribute($name)])
            ->values()
            ->all();

        return [
            'rates' => ['usd_uzs' => $rate->rate],
            'map' => ['tiles_url' => null],
            'cities' => array_map(fn (ReferenceCity $city): array => [
                'code' => $city->code,
                'name' => (string) $city->getAttribute($name),
                'center' => ['lat' => $city->lat, 'lon' => $city->lon],
                'zoom' => $city->zoom,
                'is_region' => $city->is_region,
                'has_metro' => $city->has_metro,
                'has_median' => false,
                'districts' => $areas($city, ReferenceArea::DISTRICT),
                'zones' => $areas($city, ReferenceArea::ZONE),
            ], $cities),
            ...$this->directories($locale),
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SourceUnavailable
     */
    private function directories(string $locale): array
    {
        try {
            return $this->file->directories($locale);
        } catch (InvalidArgumentException $invalid) {
            throw new SourceUnavailable('The reference data file cannot be read.', $invalid);
        }
    }

    /**
     * @param  list<string>  $with
     * @return non-empty-list<ReferenceCity>
     *
     * @throws SourceUnavailable
     */
    private function loadedCities(array $with = []): array
    {
        $cities = array_values(ReferenceCity::query()->with($with)->orderBy('position')->get()->all());

        return $cities !== [] ? $cities : throw new SourceUnavailable('The reference data is not loaded.');
    }
}

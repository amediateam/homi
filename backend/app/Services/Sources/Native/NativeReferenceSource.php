<?php

namespace App\Services\Sources\Native;

use App\Enums\Deal;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ExchangeRate;
use App\Models\ReferenceArea;
use App\Models\ReferenceCity;
use App\Services\Reference\ReferenceFile;
use App\Services\Sources\Contracts\ReferenceSource;
use App\Services\Sources\Data\CityStats;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\SourceContext;
use App\Support\MapTiles;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Config;

/**
 * The `native` driver of the reference capability (WP-96, DEC-154): `GET /reference` and `GET /cities` from HOMI's own
 * database and data file. Without a loaded city or a stored rate both answer `503 source_unavailable`: an empty
 * directory would leave the Mini App without a city to pick.
 *
 * HOMI has no listings of its own to count yet, so every count is zero, no city has a typical price and `has_median` is
 * false. The reference answer is kept per language (`reference.cache_seconds`); `forget()` drops it after a load or a
 * new rate.
 */
final class NativeReferenceSource implements ReferenceSource
{
    private const string KEY = 'reference:native:v1:';

    public function __construct(
        private readonly Repository $cache,
        private readonly ReferenceFile $file,
    ) {}

    public static function forget(Repository $cache): void
    {
        foreach (SourceContext::LOCALES as $locale) {
            $cache->forget(self::KEY.$locale);
        }
    }

    public function reference(SourceContext $context): ReferenceData
    {
        $data = $this->cache->remember(
            self::KEY.$context->locale,
            Config::integer('reference.cache_seconds'),
            fn (): array => $this->build($context->locale),
        );

        // HOMI's tile address stays out of the cached answer, so a changed MAP_TILES_URL applies at once.
        return ReferenceData::fromArray($data)->withTilesUrl(MapTiles::url());
    }

    public function cities(SourceContext $context): array
    {
        return array_map(
            fn (ReferenceCity $city): CityStats => new CityStats(
                code: $city->code,
                counts: array_fill_keys(Deal::values(), 0),
                pricePresets: $city->price_presets,
                typicalPrice: [],
            ),
            $this->loadedCities(),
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
            ...$this->file->directories($locale),
        ];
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

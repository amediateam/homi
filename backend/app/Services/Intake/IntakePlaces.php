<?php

namespace App\Services\Intake;

use App\Models\ReferenceArea;
use App\Models\ReferenceCity;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Support\Facades\Config;

final readonly class IntakePlaces
{
    public function __construct(private PlaceLookup $boundaries) {}

    /**
     * @param  array{city?: ?string, district?: ?string, lat?: numeric|null, lng?: numeric|null}  $location
     * @return array{city: ?string, district_code: ?string, location: ?GeoPoint}
     */
    public function resolve(#[\SensitiveParameter] array $location, ?string $default): array
    {
        $point = isset($location['lat'], $location['lng']) ? new GeoPoint((float) $location['lat'], (float) $location['lng']) : null;
        $loaded = $point !== null && $this->boundaries->loaded();
        if ($point !== null && ($loaded ? ! $this->boundaries->inside($point, null) : ! self::inBounds($point))) {
            $point = null;
        }

        $cities = ReferenceCity::query()->get(['id', 'code'])->keyBy('code');
        $city = $cities->get($location['city'] ?? '');
        $matches = $this->districts($location['district'] ?? '', $city?->id);
        if ($city === null && count($matches) === 1) {
            $city = $cities->find(array_key_first($matches));
        }

        if ($city === null && $loaded && $point !== null) {
            $city = $cities->get($this->boundaries->at($point)->city ?? '');
        }
        $city ??= $cities->get($default ?? '');

        return ['city' => $city?->code, 'district_code' => $matches[$city?->id] ?? null, 'location' => $point];
    }

    /** @return array<int, string> City id to district code. */
    private function districts(string $slug, ?int $cityId): array
    {
        if (trim($slug) === '') {
            return [];
        }

        $query = ReferenceArea::query()->where('kind', ReferenceArea::DISTRICT);
        if ($cityId !== null) {
            $query->where('reference_city_id', $cityId);
        }
        $code = mb_strtolower(trim($slug));
        $codes = (clone $query)->where('code', $code)->pluck('code', 'reference_city_id')->all();
        if ($codes !== []) {
            return $codes;
        }

        $normal = self::name($code);
        $alias = Config::array('intake.district_aliases')[$code] ?? null;
        $names = $aliases = [];
        foreach ($query->get() as $area) {
            if (in_array($normal, array_map(self::name(...), [$area->name_ru, $area->name_uz, $area->name_en]), true)) {
                $names[$area->reference_city_id] = $area->code;
            } elseif ($area->code === $alias) {
                $aliases[$area->reference_city_id] = $area->code;
            }
        }

        return $names ?: $aliases;
    }

    private static function name(string $name): string
    {
        $name = str_replace('ё', 'е', mb_strtolower(trim($name)));
        $name = (string) preg_replace('/\s+(район|р-н|tumani|district)$/u', '', $name);
        $name = (string) preg_replace('/ский$/u', '', $name);

        return (string) preg_replace('/[\s_\'ʻʼ’‘\x{0060}\p{Pd}]+/u', '', $name);
    }

    /** Coarse country bounds when the deployment has no polygons yet. */
    private static function inBounds(GeoPoint $point): bool
    {
        return $point->lat >= 37 && $point->lat <= 46 && $point->lon >= 55.9 && $point->lon <= 73.2;
    }
}

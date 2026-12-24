<?php

namespace Tests\Support\Bot;

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Sources\Contracts\ReferenceSource;
use App\Services\Sources\Data\CityStats;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\SourceContext;
use App\Services\Sources\Stub\StubReferenceSource;

/**
 * The six cities of the legacy wizard (WP-54, `04` §3.5, BR-BOT-024, BR-BOT-026) as a reference source for the wizard's
 * tests, bound over the stub driver (`bind()`). The stub fixture of `resources/fixtures/v1` holds three cities with
 * 12, 5 and 0 districts; this one keeps its Tashkent (12 districts, zones, metro, median) and its region's five
 * districts, and adds the rest so the counts are the legacy ones: Tashkent 12, the region 22, Andijan 15, Namangan 13,
 * Fergana 17, Kokand none. The added districts are synthetic (`<city>_NN`, «Район NN», `NN-tuman`, `District NN`).
 * Presets and typical prices are those of `04` §3.6. `down` makes both methods throw `SourceUnavailable`; `extra` adds
 * districts to a city (codes of any shape the legacy driver may pass through, Q-API-012), `drop` leaves codes out and
 * `noCities` answers a reference without a city.
 */
final class WizardReferenceFixture implements ReferenceSource
{
    /** Districts per city, in the legacy order of the cities. */
    public const array COUNTS = ['tashkent' => 12, 'tashkent_region' => 22, 'andijan' => 15, 'namangan' => 13, 'kokand' => 0, 'fergana' => 17];

    private const array NAMES = [
        'namangan' => ['ru' => 'Наманган', 'uz' => 'Namangan', 'en' => 'Namangan'],
        'kokand' => ['ru' => 'Коканд', 'uz' => 'Qoʻqon', 'en' => 'Kokand'],
        'fergana' => ['ru' => 'Фергана', 'uz' => 'Fargʻona', 'en' => 'Fergana'],
    ];

    /** rent_long presets and typical prices of the cities the stub's `cities` fixture lacks (`04` §3.6). */
    private const array RENT_LONG = [
        'namangan' => [[200, 300, 400, 500], 300],
        'kokand' => [[200, 250, 300, 400], 240],
        'fergana' => [[200, 250, 350, 450], 250],
    ];

    public bool $down = false;

    /** @var list<string> the methods asked, in order */
    public array $calls = [];

    /** @var array<string, list<array{code: string, name: string}>> districts added to a city, after its own */
    public array $extra = [];

    /** @var array<string, string> a city's code as the source spells it, by the fixture's code */
    public array $cityCodes = [];

    /** @var list<string> district, zone, renovation and appliance codes left out of the reference (a code that left the list) */
    public array $drop = [];

    public bool $noCities = false;

    public static function bind(): self
    {
        $fixture = new self;
        app()->instance(StubReferenceSource::class, $fixture);

        return $fixture;
    }

    public function reference(SourceContext $context): ReferenceData
    {
        $this->calls[] = 'reference';
        $this->guard();
        $data = self::json("reference/default.{$context->locale}.json");
        $cities = [];

        foreach ($data['cities'] as $city) {
            $cities[$city['code']] = $city;
        }

        foreach (self::COUNTS as $code => $count) {
            $city = $cities[$code] ?? [
                'code' => $code,
                'name' => self::NAMES[$code][$context->locale],
                'center' => ['lat' => 40.78, 'lon' => 72.35],
                'zoom' => 12,
                'is_region' => false,
                'has_metro' => false,
                'has_median' => false,
                'districts' => [],
                'zones' => [],
            ];

            for ($i = count($city['districts']) + 1; $i <= $count; $i++) {
                $city['districts'][] = ['code' => sprintf('%s_%02d', $code, $i), 'name' => self::districtName($i, $context->locale)];
            }

            $city['districts'] = array_values(array_filter(
                [...$city['districts'], ...($this->extra[$code] ?? [])],
                fn (array $district): bool => ! in_array($district['code'], $this->drop, true),
            ));
            $city['zones'] = array_values(array_filter($city['zones'] ?? [], fn (array $zone): bool => ! in_array($zone['code'], $this->drop, true)));
            $city['code'] = $this->cityCodes[$code] ?? $code;
            $cities[$code] = $city;
        }

        $data['cities'] = $this->noCities ? [] : array_values($cities);
        $data['appliances'] = array_values(array_filter($data['appliances'], fn (array $item): bool => ! in_array($item['code'], $this->drop, true)));

        foreach ($data['renovations'] as $deal => $renovations) {
            $data['renovations'][$deal] = array_values(array_filter($renovations, fn (array $item): bool => ! in_array($item['code'], $this->drop, true)));
        }

        return ReferenceData::fromArray($data);
    }

    public function cities(SourceContext $context): array
    {
        $this->calls[] = 'cities';
        $this->guard();
        $stats = [];

        foreach (self::json('cities/default.json') as $city) {
            $stats[$city['code']] = $city;
        }

        foreach (self::RENT_LONG as $code => [$presets, $typical]) {
            $stats[$code] = [
                'code' => $code,
                'counts' => ['rent_long' => 120, 'rent_daily' => 4, 'sale' => 60],
                'price_presets' => ['rent_long' => $presets],
                'typical_price' => ['rent_long' => $typical],
            ];
        }

        return array_map(fn (array $city): CityStats => CityStats::fromArray([...$city, 'code' => $this->cityCodes[$city['code']] ?? $city['code']]), array_values($stats));
    }

    private function guard(): void
    {
        if ($this->down) {
            throw new SourceUnavailable('down');
        }
    }

    private static function districtName(int $i, string $locale): string
    {
        return match ($locale) {
            'uz' => sprintf('%02d-tuman', $i),
            'en' => sprintf('District %02d', $i),
            default => sprintf('Район %02d', $i),
        };
    }

    /** @return array<array-key, mixed> */
    private static function json(string $path): array
    {
        $decoded = json_decode((string) file_get_contents(base_path('resources/fixtures/v1/'.$path)), true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}

<?php

namespace App\Services\Reference;

use App\Services\Sources\Data\Fields;
use App\Services\Sources\Data\NamedCode;
use App\Services\Sources\SourceContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use JsonException;

/**
 * The committed reference data (`reference.path`, WP-96): the cities with their districts, zones and price presets and
 * the first dollar rate, which `reference:load` writes into the database, and the small directories (features,
 * languages, renovations, appliances, price presets) that the `native` driver reads from the file itself. Every name is
 * written in ru, uz and en. A missing or mistyped field fails with its name, so a bad edit loads nothing.
 */
final class ReferenceFile
{
    private const string CODE = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * The cities in their order.
     *
     * @return list<array{code: string, names: array<string, string>, lat: float, lon: float, zoom: int, is_region: bool, has_metro: bool, price_presets: array<string, list<int>>, districts: list<array{code: string, names: array<string, string>}>, zones: list<array{code: string, names: array<string, string>}>}>
     */
    public function cities(): array
    {
        $cities = array_map(function (array $city): array {
            $center = Fields::object($city, 'center');

            return [
                'code' => self::code($city),
                'names' => self::names($city),
                'lat' => Fields::float($center, 'lat'),
                'lon' => Fields::float($center, 'lon'),
                'zoom' => Fields::count($city, 'zoom'),
                'is_region' => Fields::bool($city, 'is_region'),
                'has_metro' => Fields::bool($city, 'has_metro'),
                'price_presets' => Fields::byDeal($city, 'price_presets', Fields::ints(...), complete: false),
                'districts' => self::items($city, 'districts'),
                'zones' => self::items($city, 'zones'),
            ];
        }, Fields::objects($this->read(), 'cities'));

        if ($cities === []) {
            throw new InvalidArgumentException('The reference data has no city.');
        }

        self::unique(array_column($cities, 'code'), 'cities');

        return $cities;
    }

    /** The latest day (`Y-m-d`) a dollar rate may be of: the bank may name the next working day, not a later year. */
    public static function latestRateDay(): string
    {
        return Date::now('Asia/Tashkent')->addDays(Config::integer('reference.rate.max_days_ahead'))->toDateString();
    }

    /** @return array{usd_uzs: float, date: string} the first rate, of the day `date` (`Y-m-d`) */
    public function rate(): array
    {
        $rate = Fields::object($this->read(), 'rate');
        $value = Fields::float($rate, 'usd_uzs');
        $date = Fields::string($rate, 'date');

        if ($value <= 0 || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            throw new InvalidArgumentException('The field "rate" must be a positive number with a date as Y-m-d.');
        }

        if ($date > self::latestRateDay()) {
            throw new InvalidArgumentException("The rate's date {$date} is too far ahead.");
        }

        return ['usd_uzs' => $value, 'date' => $date];
    }

    /**
     * The directories that are not rows of the database, in one language and in the shape of `GET /reference`.
     *
     * @return array{features: list<string>, locales: list<array{code: string, name: string}>, renovations: array<string, list<array{code: string, name: string}>>, appliances: list<array{code: string, name: string}>, price_presets: array<string, list<int>>}
     */
    public function directories(string $locale): array
    {
        $data = $this->read();
        $renovations = Fields::object($data, 'renovations');

        return [
            'features' => Fields::strings($data, 'features'),
            'locales' => array_map(
                fn (NamedCode $language): array => ['code' => $language->code, 'name' => $language->name],
                NamedCode::listFrom($data, 'locales'),
            ),
            'renovations' => Fields::byDeal($data, 'renovations', fn (array $object, string $deal): array => self::named(self::items($renovations, $deal), $locale), complete: true),
            'appliances' => self::named(self::items($data, 'appliances'), $locale),
            'price_presets' => Fields::byDeal($data, 'price_presets', Fields::ints(...), complete: true),
        ];
    }

    /**
     * @param  list<array{code: string, names: array<string, string>}>  $items
     * @return list<array{code: string, name: string}>
     */
    private static function named(array $items, string $locale): array
    {
        return array_map(fn (array $item): array => ['code' => $item['code'], 'name' => $item['names'][$locale]], $items);
    }

    /** @return array<array-key, mixed> */
    private function read(): array
    {
        $path = Config::string('reference.path');
        $text = is_file($path) ? file_get_contents($path) : false;

        if ($text === false) {
            throw new InvalidArgumentException('The reference data file is missing.');
        }

        try {
            $data = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new InvalidArgumentException('The reference data file is not JSON: '.$invalid->getMessage(), previous: $invalid);
        }

        return is_array($data) ? $data : throw new InvalidArgumentException('The reference data file must be an object.');
    }

    /**
     * A list of named codes, each code once.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<array{code: string, names: array<string, string>}>
     */
    private static function items(array $data, string $key): array
    {
        $items = array_map(
            fn (array $item): array => ['code' => self::code($item), 'names' => self::names($item)],
            Fields::objects($data, $key),
        );
        self::unique(array_column($items, 'code'), $key);

        return $items;
    }

    /** @param  array<array-key, mixed>  $data */
    private static function code(array $data): string
    {
        $code = Fields::string($data, 'code');

        return preg_match(self::CODE, $code) === 1 ? $code : throw new InvalidArgumentException("The code \"{$code}\" must be a snake_case word.");
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    private static function names(array $data): array
    {
        $name = Fields::object($data, 'name');
        $names = [];

        foreach (SourceContext::LOCALES as $locale) {
            $value = trim(Fields::string($name, $locale));
            $names[$locale] = $value !== '' ? $value : throw new InvalidArgumentException("The field \"name.{$locale}\" must not be empty.");
        }

        return $names;
    }

    /** @param  list<string>  $codes */
    private static function unique(array $codes, string $key): void
    {
        $repeated = array_keys(array_filter(array_count_values($codes), fn (int $count): bool => $count > 1));

        if ($repeated !== []) {
            throw new InvalidArgumentException("Repeated codes in \"{$key}\": ".implode(', ', $repeated).'.');
        }
    }
}

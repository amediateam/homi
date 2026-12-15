<?php

namespace App\Services\Sources\Legacy\Translators;

use App\Services\Sources\Data\Fields;
use App\Services\Sources\Data\LandingMedian;
use App\Services\Sources\Data\LandingPin;
use App\Services\Sources\Data\LandingPins;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Translates the legacy rent or sale file to WP-13's map pins and district medians.
 *
 * @phpstan-type PinRow array{id: int, x: float, y: float, rooms: int, price_usd: int, delta: ?int, tone: ?string,
 *     area: ?float, floor: ?int, floors_total: ?int, district_code: ?string, district: ?string, point: ?string,
 *     photo: ?string, age_min: int, is_owner: ?bool, in_all: bool, in_rooms: bool}
 * @phpstan-type MedianRow array{district_code: string, rooms: int, median_usd: int, n: int}
 * @phpstan-type Projection array{pins: list<PinRow>, bargains_week?: ?int, medians?: list<MedianRow>}
 */
final class LandingPinsTranslator
{
    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $names
     * @param  bool  $projected  whether the data came from a stored projection built by project()
     */
    public static function translate(#[\SensitiveParameter] array $data, string $deal, string $generatedAt, array $names = [], bool $projected = false): LandingPins
    {
        $projection = self::validate($data, $deal, $projected, logDrops: false);
        $translation = new LandingTranslation("pins-{$deal}.json", $names);
        $media = rtrim(Config::string('legacy.landing.media_public_url', ''), '/');
        $pins = [];

        foreach ($projection['pins'] as $row) {
            $pins[] = new LandingPin(
                number: $row['id'],
                x: $row['x'],
                y: $row['y'],
                rooms: $row['rooms'],
                priceUsd: $row['price_usd'],
                deltaPct: $row['delta'],
                tone: $row['tone'],
                area: $row['area'],
                floor: $row['floor'],
                floorsTotal: $row['floors_total'],
                district: $translation->district($row['district_code'], $row['district']),
                point: $row['point'],
                photoUrl: $media !== '' && $row['photo'] !== null ? $media.'/'.basename($row['photo']) : null,
                link: $translation->link($row['id']),
                ageMin: $row['age_min'],
                isOwner: $row['is_owner'],
                inAll: $row['in_all'],
                inRooms: $row['in_rooms'],
            );
        }

        return new LandingPins(
            $generatedAt,
            $projection['bargains_week'] ?? null,
            $pins,
            array_map(LandingMedian::fromArray(...), $projection['medians'] ?? []),
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return Projection
     */
    public static function project(#[\SensitiveParameter] array $data, string $deal, bool $logDrops = false): array
    {
        return self::validate($data, $deal, projected: false, logDrops: $logDrops);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return Projection
     */
    private static function validate(#[\SensitiveParameter] array $data, string $deal, bool $projected, bool $logDrops): array
    {
        $file = "pins-{$deal}.json";
        $translation = new LandingTranslation($file, projected: $projected);

        try {
            $pins = [];

            foreach ($translation->rows($data, 'pins') as $item) {
                try {
                    $pin = self::pin($item, $translation);
                } catch (InvalidArgumentException) {
                    continue;
                }

                if ($pin !== null) {
                    $pins[] = $pin;
                }
            }

            LandingTranslation::cap($file, 'pins', count($pins), 2000);
            $projection = ['pins' => $pins];

            if ($deal !== 'sale') {
                $medians = self::medians($translation->rows($data, 'medians'));
                LandingTranslation::cap($file, 'medians', count($medians), 500);
                $projection['medians'] = $medians;
                $projection['bargains_week'] = Fields::nullableInt($data, 'bargains_week');
            }
        } catch (InvalidArgumentException $error) {
            throw LegacyValue::refused($file, $error);
        }

        if ($logDrops) {
            $translation->warnAboutDrops();
        }

        return $projection;
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return PinRow|null
     */
    private static function pin(#[\SensitiveParameter] array $item, LandingTranslation $translation): ?array
    {
        $x = Fields::float($item, 'x');
        $y = Fields::float($item, 'y');
        $code = $item['district_code'] ?? null;

        if ($x < 0 || $x > 100 || $y < 0 || $y > 100
            || ($code !== null && (! is_string($code) || ! LandingTranslation::validCode($code)))) {
            return null;
        }

        $item += array_fill_keys(['area', 'delta', 'floor', 'floors_total', 'district', 'point', 'is_owner'], null);
        $name = $code === null ? null : Fields::nullableString($item, 'district');
        $point = Fields::nullableString($item, 'point');
        $area = Fields::nullableFloat($item, 'area');
        $photo = $item['photo'] ?? null;

        $row = [
            'id' => Fields::int($item, 'id'),
            'x' => $x,
            'y' => $y,
            'rooms' => Fields::int($item, 'rooms'),
            'price_usd' => Fields::int($item, 'price_usd'),
            'delta' => Fields::nullableInt($item, 'delta'),
            'tone' => LandingTranslation::tone($item['tone'] ?? null),
            'area' => $area,
            'floor' => Fields::nullableInt($item, 'floor'),
            'floors_total' => Fields::nullableInt($item, 'floors_total'),
            'district_code' => $code === null ? null : LandingTranslation::code($code),
            'photo' => is_string($photo) && preg_match('~^img/snap/[A-Za-z0-9_-]{1,64}\.webp$~D', $photo) === 1 ? $photo : null,
            'age_min' => Fields::count($item, 'age_min'),
            'is_owner' => Fields::nullableBool($item, 'is_owner'),
            'in_all' => Fields::bool($item, 'in_all'),
            'in_rooms' => Fields::bool($item, 'in_rooms'),
        ];

        $text = $area === null || is_finite($area) ? $translation->text($point, $name) : null;

        return $text === null ? null : $row + $text;
    }

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @return list<MedianRow>
     */
    private static function medians(#[\SensitiveParameter] array $rows): array
    {
        $medians = [];

        foreach ($rows as $row) {
            $code = $row['district_code'] ?? null;

            if (! is_string($code) || ! LandingTranslation::validCode($code)) {
                continue;
            }

            try {
                $medians[] = [
                    'district_code' => LandingTranslation::code($code),
                    'rooms' => Fields::int($row, 'rooms'),
                    'median_usd' => Fields::int($row, 'median_usd'),
                    'n' => Fields::count($row, 'n'),
                ];
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $medians;
    }
}

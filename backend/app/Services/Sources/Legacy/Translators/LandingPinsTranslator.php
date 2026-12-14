<?php

namespace App\Services\Sources\Legacy\Translators;

use App\Services\Sources\Data\Fields;
use App\Services\Sources\Data\LandingMedian;
use App\Services\Sources\Data\LandingPin;
use App\Services\Sources\Data\LandingPins;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/** Translates the legacy rent or sale file to WP-13's map pins and district medians. */
final class LandingPinsTranslator
{
    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $names
     */
    public static function translate(#[\SensitiveParameter] array $data, string $deal, string $generatedAt, array $names = [], bool $validateOnly = false): LandingPins
    {
        $file = "pins-{$deal}.json";
        $translation = new LandingTranslation($file, $names, $validateOnly);
        $media = rtrim(Config::string('legacy.landing.media_public_url', ''), '/');

        try {
            $items = Fields::objects($data, 'pins');
            $bargains = Fields::nullableInt($data, 'bargains_week');
            $medians = Fields::objects($data, 'medians');
            $pins = [];

            foreach ($items as $index => $item) {
                try {
                    $pin = self::pin($item, $index, $translation, $media);

                    if ($pin !== null) {
                        $pins[] = $pin;
                    }
                } catch (InvalidArgumentException $error) {
                    throw LegacyValue::refused($file, $error, "pins.{$index}.");
                }
            }

            $answer = new LandingPins($generatedAt, $deal === 'sale' ? null : $bargains, $pins, $deal === 'sale' ? [] : self::medians($medians));
        } catch (InvalidArgumentException $error) {
            throw LegacyValue::refused($file, $error);
        }

        $translation->warnAboutPhone();

        return $answer;
    }

    /** @param array<array-key, mixed> $item */
    private static function pin(#[\SensitiveParameter] array $item, int $index, LandingTranslation $translation, string $media): ?LandingPin
    {
        $x = Fields::float($item, 'x');
        $y = Fields::float($item, 'y');
        $code = $item['district_code'] ?? null;

        if ($x < 0 || $x > 100 || $y < 0 || $y > 100
            || ($code !== null && (! is_string($code) || ! LandingTranslation::validCode($code)))) {
            return null;
        }

        $item += array_fill_keys(['area', 'delta', 'floor', 'floors_total', 'district', 'point', 'is_owner'], null);
        $name = Fields::nullableString($item, 'district');
        $point = Fields::nullableString($item, 'point');
        $number = Fields::int($item, 'id');
        $area = Fields::nullableFloat($item, 'area');

        if (($area !== null && ! is_finite($area)) || ! $translation->allowsText($index, $point, $code, $name)) {
            return null;
        }

        return new LandingPin(
            number: $number,
            x: $x,
            y: $y,
            rooms: Fields::int($item, 'rooms'),
            priceUsd: Fields::int($item, 'price_usd'),
            deltaPct: Fields::nullableInt($item, 'delta'),
            tone: LandingTranslation::tone($item['tone'] ?? null),
            area: $area,
            floor: Fields::nullableInt($item, 'floor'),
            floorsTotal: Fields::nullableInt($item, 'floors_total'),
            district: $translation->district($code, $name),
            point: $point,
            photoUrl: self::photoUrl($item['photo'] ?? null, $media),
            link: $translation->link($number),
            ageMin: Fields::count($item, 'age_min'),
            isOwner: Fields::nullableBool($item, 'is_owner'),
            inAll: Fields::bool($item, 'in_all'),
            inRooms: Fields::bool($item, 'in_rooms'),
        );
    }

    /** @param list<array<array-key, mixed>> $rows
     * @return list<LandingMedian>
     */
    private static function medians(#[\SensitiveParameter] array $rows): array
    {
        $medians = [];

        foreach ($rows as $row) {
            $code = $row['district_code'] ?? null;

            if (is_string($code) && LandingTranslation::validCode($code)) {
                $row['district_code'] = LandingTranslation::code($code);
                $medians[] = LandingMedian::fromArray($row);
            }
        }

        return $medians;
    }

    private static function photoUrl(mixed $photo, string $media): ?string
    {
        return $media !== '' && is_string($photo) && preg_match('~^img/snap/([A-Za-z0-9_-]{1,64})\.webp$~D', $photo, $match) === 1
            ? "{$media}/{$match[1]}.webp"
            : null;
    }
}

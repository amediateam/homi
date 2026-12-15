<?php

namespace App\Services\Sources\Legacy\Translators;

use App\Exceptions\Sources\LegacyContractError;
use App\Services\Sources\Data\Fields;
use App\Services\Sources\Data\LandingLatest;
use App\Services\Sources\Data\LandingLive;
use App\Services\Sources\Data\LandingShowcaseDistrict;
use InvalidArgumentException;

/**
 * Translates the legacy live file to WP-13's counters, latest listings and showcase.
 *
 * @phpstan-type LatestRow array{id: int, rooms: int, price_usd: int, delta: ?int, tone: ?string,
 *     district_code: ?string, district: ?string, area: ?float, seen_at: string}
 * @phpstan-type SheetRow array{count: int, per_day: float}
 * @phpstan-type ShowcaseRow array{districts: array<array-key, int>}
 * @phpstan-type Projection array{now: string, day: int, week: int, latest: list<LatestRow>,
 *     sheet: array{all: SheetRow, demo: SheetRow}, showcase: array{rent: ShowcaseRow, sale: ShowcaseRow}}
 */
final class LandingLiveTranslator
{
    public const string FILE = 'live.json';

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $names
     * @param  bool  $projected  whether the data came from a stored projection built by project()
     */
    public static function translate(#[\SensitiveParameter] array $data, string $generatedAt, array $names = [], bool $projected = false): LandingLive
    {
        $projection = self::validate($data, $projected, logDrops: false);
        $translation = new LandingTranslation(self::FILE, $names);
        $latest = [];

        foreach ($projection['latest'] as $item) {
            $latest[] = new LandingLatest(
                number: $item['id'],
                rooms: $item['rooms'],
                priceUsd: $item['price_usd'],
                deltaPct: $item['delta'],
                tone: $item['tone'],
                district: $translation->district($item['district_code'], $item['district']),
                area: $item['area'],
                seenAt: $item['seen_at'],
                link: $translation->link($item['id']),
            );
        }

        return new LandingLive(
            now: $projection['now'],
            generatedAt: $generatedAt,
            day: $projection['day'],
            week: $projection['week'],
            latest: $latest,
            allCount: $projection['sheet']['all']['count'],
            allPerDay: $projection['sheet']['all']['per_day'],
            demoCount: $projection['sheet']['demo']['count'],
            demoPerDay: $projection['sheet']['demo']['per_day'],
            showcaseRent: self::districts($projection['showcase']['rent']['districts']),
            showcaseSale: self::districts($projection['showcase']['sale']['districts']),
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return Projection
     */
    public static function project(#[\SensitiveParameter] array $data, bool $logDrops = false): array
    {
        return self::validate($data, projected: false, logDrops: $logDrops);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return Projection
     */
    private static function validate(#[\SensitiveParameter] array $data, bool $projected, bool $logDrops): array
    {
        $now = LandingTranslation::isoTimestamp($data['now'] ?? null);

        if ($now === null) {
            throw LegacyContractError::key(self::FILE, 'now', 'not an ISO 8601 timestamp');
        }

        $translation = new LandingTranslation(self::FILE, projected: $projected);

        try {
            $week = Fields::count($data, 'week');
            $sheet = Fields::object($data, 'sheet');
            $all = Fields::object($sheet, 'all');
            $demo = Fields::object($sheet, 'demo');
            $allCount = Fields::count($all, 'count');
            $showcase = $data['showcase'] ?? [];

            if (! is_array($showcase)) {
                throw LegacyContractError::key(self::FILE, 'showcase');
            }

            $projection = [
                'now' => $now,
                'day' => min(Fields::count($data, 'day'), $week),
                'week' => $week,
                'latest' => self::latest($translation->rows($data, 'latest'), $translation),
                'sheet' => [
                    'all' => ['count' => $allCount, 'per_day' => self::perDay($all, 'all')],
                    'demo' => ['count' => min(Fields::count($demo, 'count'), $allCount), 'per_day' => self::perDay($demo, 'demo')],
                ],
                'showcase' => [
                    'rent' => ['districts' => self::showcase($showcase, 'rent')],
                    'sale' => ['districts' => self::showcase($showcase, 'sale')],
                ],
            ];
        } catch (InvalidArgumentException $error) {
            throw LegacyValue::refused(self::FILE, $error);
        }

        if ($logDrops) {
            $translation->warnAboutDrops();
        }

        return $projection;
    }

    /**
     * @param  list<array<array-key, mixed>>  $items
     * @return list<LatestRow>
     */
    private static function latest(#[\SensitiveParameter] array $items, LandingTranslation $translation): array
    {
        $latest = [];

        foreach ($items as $item) {
            $seenAt = LandingTranslation::isoTimestamp($item['seen_at'] ?? null);
            $code = $item['district_code'] ?? null;

            if ($seenAt === null
                || ($code !== null && (! is_string($code) || ! LandingTranslation::validCode($code)))) {
                continue;
            }

            $item += ['district' => null, 'area' => null, 'delta' => null];

            try {
                $area = Fields::nullableFloat($item, 'area');
                $name = $code === null ? null : Fields::nullableString($item, 'district');
                $row = [
                    'id' => Fields::int($item, 'id'),
                    'rooms' => Fields::int($item, 'rooms'),
                    'price_usd' => Fields::int($item, 'price_usd'),
                    'delta' => Fields::nullableInt($item, 'delta'),
                    'tone' => LandingTranslation::tone($item['tone'] ?? null),
                    'district_code' => $code === null ? null : LandingTranslation::code($code),
                    'area' => $area,
                    'seen_at' => $seenAt,
                ];
            } catch (InvalidArgumentException) {
                continue;
            }

            if ($area === null || is_finite($area)) {
                $text = $translation->text(null, $name);

                if ($text !== null) {
                    $latest[] = $row + ['district' => $text['district']];
                }
            }
        }

        LandingTranslation::cap(self::FILE, 'latest', count($latest), 200);

        return $latest;
    }

    /** @param array<array-key, mixed> $sheet */
    private static function perDay(#[\SensitiveParameter] array $sheet, string $bucket): float
    {
        $value = Fields::float($sheet, 'per_day');

        return is_finite($value) ? $value : throw LegacyContractError::key(self::FILE, "sheet.{$bucket}.per_day");
    }

    /**
     * @param  array<array-key, mixed>  $showcase
     * @return array<array-key, int>
     */
    private static function showcase(#[\SensitiveParameter] array $showcase, string $deal): array
    {
        $block = $showcase[$deal] ?? null;
        $counts = is_array($block) ? ($block['districts'] ?? null) : null;

        if (! is_array($counts)) {
            return [];
        }

        $districts = [];

        foreach ($counts as $code => $count) {
            $code = (string) $code;

            if (LandingTranslation::validCode($code) && is_int($count) && $count > 0) {
                $canonical = LandingTranslation::code($code);
                $previous = $districts[$canonical] ?? 0;

                if ($count > PHP_INT_MAX - $previous) {
                    throw LegacyContractError::key(self::FILE, "showcase.{$deal}.districts", 'count exceeds integer range');
                }

                $districts[$canonical] = $previous + $count;
            }
        }

        LandingTranslation::cap(self::FILE, "showcase.{$deal}.districts", count($districts), 300);

        return $districts;
    }

    /**
     * @param  array<array-key, int>  $districts
     * @return list<LandingShowcaseDistrict>
     */
    private static function districts(array $districts): array
    {
        $answer = [];

        foreach ($districts as $code => $count) {
            $answer[] = new LandingShowcaseDistrict((string) $code, $count);
        }

        return $answer;
    }
}

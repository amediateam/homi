<?php

namespace App\Services\Sources\Legacy\Translators;

use App\Exceptions\Sources\LegacyContractError;
use App\Services\Sources\Data\Fields;
use App\Services\Sources\Data\LandingLatest;
use App\Services\Sources\Data\LandingLive;
use App\Services\Sources\Data\LandingShowcaseDistrict;
use InvalidArgumentException;

/** Translates the legacy live file to WP-13's counters, latest listings and showcase. */
final class LandingLiveTranslator
{
    public const string FILE = 'live.json';

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $names
     */
    public static function translate(#[\SensitiveParameter] array $data, string $generatedAt, array $names = [], bool $validateOnly = false): LandingLive
    {
        $now = $data['now'] ?? null;

        if (! is_string($now) || ! LandingTranslation::isoTimestamp($now)) {
            throw LegacyContractError::key(self::FILE, 'now', 'not an ISO 8601 timestamp');
        }

        $translation = new LandingTranslation(self::FILE, $names, $validateOnly);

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

            $live = new LandingLive(
                now: $now,
                generatedAt: $generatedAt,
                day: min(Fields::count($data, 'day'), $week),
                week: $week,
                latest: self::latest(Fields::objects($data, 'latest'), $translation),
                allCount: $allCount,
                allPerDay: self::perDay($all, 'all'),
                demoCount: min(Fields::count($demo, 'count'), $allCount),
                demoPerDay: self::perDay($demo, 'demo'),
                showcaseRent: self::showcase($showcase, 'rent'),
                showcaseSale: self::showcase($showcase, 'sale'),
            );
        } catch (InvalidArgumentException $error) {
            throw LegacyValue::refused(self::FILE, $error);
        }

        $translation->warnAboutPhone();

        return $live;
    }

    /**
     * @param  list<array<array-key, mixed>>  $items
     * @return list<LandingLatest>
     */
    private static function latest(#[\SensitiveParameter] array $items, LandingTranslation $translation): array
    {
        $latest = [];

        foreach (array_slice($items, 0, 6) as $index => $item) {
            $seenAt = $item['seen_at'] ?? null;
            $code = $item['district_code'] ?? null;

            if (! is_string($seenAt) || ! LandingTranslation::isoTimestamp($seenAt)
                || ($code !== null && (! is_string($code) || ! LandingTranslation::validCode($code)))) {
                continue;
            }

            try {
                $name = Fields::nullableString($item + ['district' => null], 'district');
                $number = Fields::int($item, 'id');
                $area = Fields::nullableFloat($item + ['area' => null], 'area');

                if (($area !== null && ! is_finite($area)) || ! $translation->allowsText($index, null, $code, $name)) {
                    continue;
                }

                $latest[] = new LandingLatest(
                    number: $number,
                    rooms: Fields::int($item, 'rooms'),
                    priceUsd: Fields::int($item, 'price_usd'),
                    deltaPct: Fields::nullableInt($item + ['delta' => null], 'delta'),
                    tone: LandingTranslation::tone($item['tone'] ?? null),
                    district: $translation->district($code, $name),
                    area: $area,
                    seenAt: $seenAt,
                    link: $translation->link($number),
                );
            } catch (InvalidArgumentException $error) {
                throw LegacyValue::refused(self::FILE, $error, "latest.{$index}.");
            }
        }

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
     * @return list<LandingShowcaseDistrict>
     */
    private static function showcase(#[\SensitiveParameter] array $showcase, string $deal): array
    {
        if (! isset($showcase[$deal])) {
            return [];
        }

        $block = $showcase[$deal];
        $counts = is_array($block) ? ($block['districts'] ?? null) : null;

        if (! is_array($counts)) {
            throw LegacyContractError::key(self::FILE, "showcase.{$deal}.districts");
        }

        $districts = [];

        foreach ($counts as $code => $count) {
            $code = (string) $code;

            if (LandingTranslation::validCode($code) && is_int($count) && $count > 0) {
                $districts[] = new LandingShowcaseDistrict(LandingTranslation::code($code), $count);
            }
        }

        return $districts;
    }
}

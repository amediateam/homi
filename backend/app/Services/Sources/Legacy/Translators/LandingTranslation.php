<?php

namespace App\Services\Sources\Legacy\Translators;

use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Parsing\PiiMasker;
use App\Services\Sources\Data\NamedCode;
use App\Telegram\DeepLinks\MiniAppUrl;
use DateMalformedStringException;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;

/** The shared district, timestamp and privacy rules for one legacy landing answer. */
final class LandingTranslation
{
    private int $contactItems = 0;

    private int $longItems = 0;

    /** @param array<string, string> $names */
    public function __construct(
        private readonly string $file,
        private readonly array $names = [],
        private readonly bool $projected = false,
    ) {}

    public static function code(string $code): string
    {
        return str_replace('-', '_', $code);
    }

    public static function validCode(mixed $code): bool
    {
        return is_string($code)
            && preg_match('/^[a-z0-9_]{1,64}$/D', self::code($code)) === 1
            && preg_match('/[0-9]{7}/', $code) === 0;
    }

    public static function isoTimestamp(mixed $timestamp): ?string
    {
        if (! is_string($timestamp) || preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)$/D', $timestamp) !== 1) {
            return null;
        }

        try {
            $parsed = new DateTimeImmutable($timestamp);
        } catch (DateMalformedStringException) {
            return null;
        }

        return DateTimeImmutable::getLastErrors() === false ? $parsed->format(DATE_ATOM) : null;
    }

    public static function tone(mixed $tone): ?string
    {
        return is_string($tone) && in_array($tone, ['good', 'high', 'same', 'mixed', 'no_repair'], true) ? $tone : null;
    }

    public static function cap(string $file, string $key, int $count, int $limit): void
    {
        if ($count > $limit) {
            throw LegacyContractError::key($file, $key, 'item limit exceeded');
        }
    }

    public function district(?string $code, #[\SensitiveParameter] ?string $legacyName): ?NamedCode
    {
        if ($code === null || $legacyName === null) {
            return null;
        }

        $code = self::code($code);

        return new NamedCode($code, $this->names[$code] ?? $legacyName);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array<array-key, mixed>>
     */
    public function rows(#[\SensitiveParameter] array $data, string $key): array
    {
        $items = LegacyValue::requiredList($data, $key, $this->file);

        return array_values(array_filter($items, is_array(...)));
    }

    /** @return array{point: ?string, district: ?string}|null */
    public function text(#[\SensitiveParameter] ?string $point, #[\SensitiveParameter] ?string $name): ?array
    {
        if ($this->projected) {
            return ['point' => $point, 'district' => $name];
        }

        $point = self::clean($point);
        $name = self::clean($name);

        if (mb_strlen($point ?? '', 'UTF-8') > 120 || mb_strlen($name ?? '', 'UTF-8') > 64) {
            $this->longItems++;

            return null;
        }

        if (($point !== null && PiiMasker::containsContact($point)) || ($name !== null && PiiMasker::containsContact($name))) {
            $this->contactItems++;

            return null;
        }

        return ['point' => $point === '' ? null : $point, 'district' => $name];
    }

    private static function clean(#[\SensitiveParameter] ?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);

        return $text === null ? null : preg_replace('/^\s+|\s+$/u', '', $text);
    }

    public function warnAboutDrops(): void
    {
        if ($this->contactItems > 0) {
            Log::warning('landing.contact_in_item', ['file' => $this->file, 'count' => $this->contactItems]);
        }

        if ($this->longItems > 0) {
            Log::warning('landing.text_too_long', ['file' => $this->file, 'count' => $this->longItems]);
        }
    }

    public function link(int $number): string
    {
        $link = MiniAppUrl::startApp("l_{$number}-web");

        if ($link === null) {
            Log::warning('landing.bot_username_missing', ['file' => $this->file]);

            throw new SourceUnavailable;
        }

        return $link;
    }
}

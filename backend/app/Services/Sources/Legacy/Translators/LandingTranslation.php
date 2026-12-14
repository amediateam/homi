<?php

namespace App\Services\Sources\Legacy\Translators;

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Parsing\PiiMasker;
use App\Services\Sources\Data\NamedCode;
use App\Telegram\DeepLinks\MiniAppUrl;
use Illuminate\Support\Facades\Log;

/** The shared district, timestamp and privacy rules for one legacy landing answer. */
final class LandingTranslation
{
    private ?int $firstPhoneItem = null;

    /** @param array<string, string> $names */
    public function __construct(
        private readonly string $file,
        private readonly array $names,
        private readonly bool $validateOnly,
    ) {}

    public static function code(string $code): string
    {
        return str_replace('-', '_', $code);
    }

    public static function validCode(mixed $code): bool
    {
        return is_string($code) && preg_match('/^[a-z0-9_]{1,64}$/D', self::code($code)) === 1;
    }

    public static function isoTimestamp(mixed $timestamp): bool
    {
        if (! is_string($timestamp) || preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)$/D', $timestamp) !== 1) {
            return false;
        }

        $parsed = date_parse($timestamp);

        return $parsed['warning_count'] === 0 && $parsed['error_count'] === 0;
    }

    public static function tone(mixed $tone): ?string
    {
        return is_string($tone) && in_array($tone, ['good', 'high', 'same', 'mixed', 'no_repair'], true) ? $tone : null;
    }

    public function district(?string $code, #[\SensitiveParameter] ?string $legacyName): ?NamedCode
    {
        if ($code === null || $legacyName === null) {
            return null;
        }

        $code = self::code($code);

        return new NamedCode($code, $this->names[$code] ?? $legacyName);
    }

    public function allowsText(int $index, #[\SensitiveParameter] ?string $point, ?string $code, #[\SensitiveParameter] ?string $legacyName): bool
    {
        if ($this->validateOnly) {
            return true;
        }

        $fallback = $code !== null && ! isset($this->names[self::code($code)]) ? $legacyName : null;

        if (($point !== null && PiiMasker::containsPhone($point)) || ($fallback !== null && PiiMasker::containsPhone($fallback))) {
            $this->firstPhoneItem ??= $index;

            return false;
        }

        return true;
    }

    public function warnAboutPhone(): void
    {
        if ($this->firstPhoneItem !== null) {
            Log::warning('landing.phone_in_item', ['file' => $this->file, 'item' => $this->firstPhoneItem]);
        }
    }

    public function link(int $number): string
    {
        if ($this->validateOnly) {
            return '';
        }

        $link = MiniAppUrl::startApp("l_{$number}-web");

        if ($link === null) {
            Log::warning('landing.bot_username_missing', ['file' => $this->file]);

            throw new SourceUnavailable;
        }

        return $link;
    }
}

<?php

namespace App\Services\Sources\Legacy;

use App\Exceptions\ApiException;
use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Services\Sources\Contracts\LandingSource;
use App\Services\Sources\Data\LandingLatest;
use App\Services\Sources\Data\LandingLive;
use App\Services\Sources\Data\LandingPin;
use App\Services\Sources\Data\LandingPins;
use App\Services\Sources\Legacy\Translators\LandingLiveTranslator;
use App\Services\Sources\Legacy\Translators\LandingPinsTranslator;
use App\Services\Sources\Legacy\Translators\LandingTranslation;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use JsonException;
use LogicException;

/**
 * The legacy landing driver. It caches validated file projections and rebuilds both answers for the request's
 * language and current listing takedowns.
 *
 * @phpstan-import-type LandingFileEntry from LegacyLandingFiles
 */
final class LegacyLandingSource implements LandingSource
{
    public function __construct(
        private readonly LegacyLandingFiles $files,
        private readonly Repository $cache,
        private readonly SourceManager $sources,
    ) {}

    public function live(SourceContext $context): LandingLive
    {
        $entry = $this->cached('live');
        $live = LandingLiveTranslator::translate(self::decode('live', $entry['body']), self::generatedAt($entry), $this->districtNames($context));
        $latest = array_slice($this->withoutWithdrawn($live->latest), 0, 6);

        return new LandingLive(
            now: $live->now,
            generatedAt: $live->generatedAt,
            day: $live->day,
            week: $live->week,
            latest: $latest,
            allCount: $live->allCount,
            allPerDay: $live->allPerDay,
            demoCount: $live->demoCount,
            demoPerDay: $live->demoPerDay,
            showcaseRent: $live->showcaseRent,
            showcaseSale: $live->showcaseSale,
        );
    }

    public function pins(string $deal, SourceContext $context): LandingPins
    {
        $file = "pins:{$deal}";
        $entry = $this->cached($file);
        $pins = LandingPinsTranslator::translate(self::decode($file, $entry['body']), $deal, self::generatedAt($entry), $this->districtNames($context));

        return new LandingPins($pins->generatedAt, $pins->bargainsWeek, $this->withoutWithdrawn($pins->pins), $pins->medians);
    }

    /** Revalidates one file even if it is fresh. A failed fetch only throws if no usable copy remains. */
    public function refresh(string $file): void
    {
        $this->cached($file, force: true);
    }

    /**
     * Reads and replaces the entry under one refresh lock. Every fallback uses the original check time to determine
     * how long it may be served.
     *
     * @return LandingFileEntry
     */
    private function cached(string $file, bool $force = false): array
    {
        $filename = basename(LegacyLandingFiles::PATHS[$file] ?? throw new LogicException('Unknown legacy landing file.'));
        $key = "legacy:landing:{$file}";
        /** @var LandingFileEntry|null $stored */
        $stored = $this->cache->get($key);

        if (! $force && isset($stored['projected']) && $this->isFresh($stored)) {
            return $stored;
        }

        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('The cache store of the legacy landing source cannot lock.');
        }

        $lock = $store->lock("{$key}:refresh", LegacyLandingFiles::refreshSeconds());

        if ((! $force && $this->coolingDown($key)) || ! $lock->get()) {
            return $this->lastGood($key, $filename, $stored);
        }

        try {
            /** @var LandingFileEntry|null $stored */
            $stored = $this->cache->get($key);

            if ($stored !== null && ! isset($stored['projected'])) {
                $stored = $this->upgrade($file, $key, $stored);
            }

            if (! $force && $stored !== null && $this->isFresh($stored)) {
                return $stored;
            }

            if (! $force && $this->coolingDown($key)) {
                return $this->lastGood($key, $filename, $stored);
            }

            try {
                $entry = $this->files->fetch($file, $stored, fn (#[\SensitiveParameter] string $body): string => self::project($file, $body, logDrops: true));
            } catch (SourceUnavailable $error) {
                if ($error instanceof LegacyContractError) {
                    Log::error('landing.legacy_contract_error', $error->context());
                }

                $this->cache->put("{$key}:down", true, Config::integer('legacy.cache.after_failure'));

                return $this->lastGood($key, $filename, $stored);
            }

            $this->cache->put($key, $entry, Config::integer('legacy.landing.stale_seconds'));
            $this->cache->forget("{$key}:down");

            return $entry;
        } finally {
            $lock->release();
        }
    }

    private static function project(string $file, #[\SensitiveParameter] string $body, bool $logDrops = false): string
    {
        $data = self::decode($file, $body);

        if ($file === 'live') {
            $projection = LandingLiveTranslator::project($data, $logDrops);
            foreach ($projection['showcase'] as $deal => $block) {
                $projection['showcase'][$deal]['districts'] = (object) $block['districts'];
            }
        } else {
            $projection = LandingPinsTranslator::project($data, substr($file, strlen('pins:')), $logDrops);
        }

        return json_encode($projection, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  LandingFileEntry  $stored
     * @return LandingFileEntry|null
     */
    private function upgrade(string $file, string $key, array $stored): ?array
    {
        $remaining = Config::integer('legacy.landing.stale_seconds') - $this->age($stored);

        if ($remaining <= 0) {
            $this->cache->forget($key);

            return null;
        }

        try {
            $stored['body'] = self::project($file, $stored['body']);
        } catch (LegacyContractError) {
            $this->cache->forget($key);

            return null;
        }

        $stored['projected'] = true;
        $this->cache->put($key, $stored, $remaining);

        return $stored;
    }

    /** @phpstan-impure */
    private function coolingDown(string $key): bool
    {
        return $this->cache->has("{$key}:down");
    }

    /** @param LandingFileEntry $entry */
    private function isFresh(array $entry): bool
    {
        return $this->age($entry) < Config::integer('legacy.landing.fresh_seconds');
    }

    /** @param LandingFileEntry $entry */
    private function age(array $entry): int
    {
        return now()->getTimestamp() - $entry['checked_at'];
    }

    /**
     * @param  LandingFileEntry|null  $entry
     * @return LandingFileEntry
     */
    private function lastGood(string $key, string $file, ?array $entry): array
    {
        if ($entry === null || $this->age($entry) >= Config::integer('legacy.landing.stale_seconds')) {
            throw new SourceUnavailable;
        }

        if (! $this->isFresh($entry) && $this->cache->add("{$key}:stale_warning", true, 3600)) {
            Log::warning('landing.serving_stale', ['file' => $file]);
        }

        return $entry;
    }

    /** @return array<array-key, mixed> */
    private static function decode(string $file, #[\SensitiveParameter] string $body): array
    {
        try {
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LegacyContractError(basename(LegacyLandingFiles::PATHS[$file]), 'invalid JSON');
        }

        return is_array($decoded) && str_starts_with(ltrim($body), '{')
            ? $decoded
            : throw new LegacyContractError(basename(LegacyLandingFiles::PATHS[$file]), 'expected a JSON object');
    }

    /** @param LandingFileEntry $entry */
    private static function generatedAt(array $entry): string
    {
        $modified = $entry['last_modified'];
        $date = $modified === null ? false : DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $modified, new DateTimeZone('UTC'));

        if ($date !== false && $date->format('D, d M Y H:i:s \G\M\T') === $modified) {
            return $date->format(DATE_ATOM);
        }

        return CarbonImmutable::createFromTimestamp($entry['fetched_at'])->toIso8601String();
    }

    /** @return array<string, string> */
    private function districtNames(SourceContext $context): array
    {
        try {
            $referenceContext = new SourceContext($context->locale, $context->currency);
            $reference = $this->sources->reference('source.reference', $referenceContext)->source->reference($referenceContext);
        } catch (ApiException) {
            return [];
        }

        $names = [];

        foreach ($reference->cities as $city) {
            foreach ($city->districts as $district) {
                $names[LandingTranslation::code($district->code)] = $district->name;
            }
        }

        return $names;
    }

    /**
     * @template T of LandingLatest|LandingPin
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    private function withoutWithdrawn(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $numbers = array_column($items, 'number');
        $gone = ListingRef::query()
            ->select('listing_refs.listing_number')
            ->leftJoin('listing_refs as survivor', 'survivor.listing_number', '=', 'listing_refs.merged_into')
            ->leftJoin('listing_marks as survivor_mark', 'survivor_mark.listing_number', '=', 'listing_refs.merged_into')
            ->whereIn('listing_refs.listing_number', $numbers)
            ->where(function (Builder $query): void {
                $query->whereNotNull('listing_refs.gone_at')
                    ->orWhereNotNull('survivor.gone_at')
                    ->orWhereNotNull('survivor_mark.taken_down_at');
            });
        $takenDown = ListingMark::query()->select('listing_number')->whereIn('listing_number', $numbers)->whereNotNull('taken_down_at');
        $withdrawn = $gone->union($takenDown->toBase())->pluck('listing_number')->flip();

        return array_values(array_filter($items, fn (LandingLatest|LandingPin $item): bool => ! $withdrawn->has($item->number)));
    }
}

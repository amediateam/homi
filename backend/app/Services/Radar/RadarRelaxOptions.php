<?php

namespace App\Services\Radar;

use App\Exceptions\Sources\SourceUnavailable;
use App\Models\Radar;
use App\Services\Search\FilterRejected;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\FlowOption;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;

/**
 * The ways to widen a radar that found nothing (WP-45; tasks `KV-BE-102`, `KV-BE-105`), read through the listing
 * source, never by SQL over HOMI's tables (`25` §5). In Wave 1 they are the options the source computes for the radar's
 * filters (`source.listings.flow`), so a daily-rent radar gets daily options:
 *
 * - `offer()`, for a write whose starter is empty: at most `radar.options_max` options of one `flow()` call, each code
 *   once, an option whose filters are the radar's (the canonical hash, `posted_days` aside) left out; a missing `count`
 *   is the count (`source.listings.count`) of the option's filters over the starter's window
 *   (`radar.starter_window_days`). The offered set is remembered for 15 minutes under `radar:<id>:options` (`key()`)
 *   as `{for, options}`: `options` is code → filters, as arrays, and `for` the search they were computed from
 *   (`searchKey()` of the radar given, whose filters the source was asked for). Without an option, `relaxed` is one
 *   hint of the radar's own flow when `week > 0`: «≈N в день» from one a day (N rounded), else «N за неделю»
 *   (BR-APP-044, `lang/*\/radar.php`), in the context's locale; otherwise it is empty.
 * - `filtersFor()`, for `RadarService::relax()`, which calls it before the lock and outside any transaction with the
 *   radar read again: the filters of a code of the remembered set when that set was offered for this radar's search
 *   (`for` equals its `searchKey()`), else — missing, of another shape, or offered for filters replaced since (a late
 *   post-commit offer of an earlier write, a twin switched back on with new filters) — of a set computed again from
 *   this radar and remembered; normalised once more for a radar (`forRadar`). Any other code, or one whose filters the
 *   reference no longer accepts, is `422` on `code`.
 * - `forget()`: the radar's filters changed or it was deleted; the next relax computes a set from the then-current
 *   filters. The `for` tag, not the forget, is what keeps a stale set from being applied.
 *
 * `offer()` spends the flow call and then the counts it is about to ask, all at once, of the user's minute
 * (`RadarSourceBudget`); a spent budget is `SourceUnavailable`, as a source that is down.
 *
 * Every public method takes the user's own radar: the caller found it through `RadarService::find()` or the user's
 * relation. A source failure is the caller's to handle (`SourceUnavailable`); nothing is remembered then. The cache key
 * holds the radar id only (WP-47's erasure registry lists it); the set holds filters, never an author key.
 */
final readonly class RadarRelaxOptions
{
    /** How long an offered set is remembered (s). */
    public const int REMEMBER_SECONDS = 900;

    public function __construct(private SourceManager $sources, private SearchFiltersNormaliser $normaliser) {}

    public static function key(Radar $radar): string
    {
        return "radar:{$radar->id}:options";
    }

    /**
     * The search a set is offered for: the canonical hash, `posted_days` (`all` without one) and the polygon as drawn
     * (`SearchFilters::polygonDigest()`) of the radar's stored filters — what the source's options depend on.
     */
    public static function searchKey(Radar $radar): string
    {
        $filters = $radar->searchFilters();

        return implode(':', [$radar->filters_hash, $filters->postedDays === null ? 'all' : (string) $filters->postedDays, $filters->polygonDigest()]);
    }

    /**
     * The options of the radar and the `relaxed` hints of a write whose starter is empty; the set is remembered.
     * `$radar` is the user's own (`RadarService::find()` or the user's relation).
     *
     * @return array{0: list<FlowOption>, 1: list<string>}
     */
    public function offer(Radar $radar, SourceContext $context): array
    {
        $resolved = $this->sources->listings('source.listings.flow', $context);
        $this->spend($radar, RadarSourceBudget::cost($resolved->driver));
        $flow = $resolved->source->flow($radar->searchFilters(), $context);
        $max = max(0, Config::integer('radar.options_max'));

        /** @var array<string, FlowOption> $options */
        $options = [];

        foreach ($flow->options as $option) {
            if (count($options) >= $max) {
                break;
            }

            if (isset($options[$option->code]) || $option->filters->canonicalHash() === $radar->filters_hash) {
                continue;
            }

            $options[$option->code] = $option;
        }

        $options = $this->counted($radar, $options, $context);
        Cache::put(self::key($radar), [
            'for' => self::searchKey($radar),
            'options' => array_map(fn (FlowOption $option): array => $option->filters->toArray(), $options),
        ], self::REMEMBER_SECONDS);
        $options = array_values($options);

        return [$options, $options === [] ? $this->hint($flow, $context->locale) : []];
    }

    /**
     * The filters a code widens the radar to: of the set remembered for its search, else of a set computed again.
     * `$radar` is the user's own (`RadarService::find()` or the user's relation).
     */
    public function filtersFor(Radar $radar, string $code, SourceContext $context): SearchFilters
    {
        $remembered = $this->remembered($radar);

        if ($remembered === null) {
            [$options] = $this->offer($radar, $context);
            $remembered = [];

            foreach ($options as $option) {
                $remembered[$option->code] = $option->filters->toArray();
            }
        }

        if (! isset($remembered[$code])) {
            throw ValidationException::withMessages(['code' => 'The code is not an option of this radar.']);
        }

        try {
            return $this->normaliser->normalise($remembered[$code], forRadar: true);
        } catch (FilterRejected) {
            throw ValidationException::withMessages(['code' => 'The option of this code can no longer be applied.']);
        }
    }

    /** Forgets the remembered set of the user's own radar. */
    public function forget(Radar $radar): void
    {
        Cache::forget(self::key($radar));
    }

    /**
     * The options of the set remembered for the radar's search, or null when it expired, no longer reads as one or was
     * offered for other filters.
     *
     * @return array<string, array<array-key, mixed>>|null
     */
    private function remembered(Radar $radar): ?array
    {
        $set = Cache::get(self::key($radar));

        if (! is_array($set) || ($set['for'] ?? null) !== self::searchKey($radar) || ! is_array($set['options'] ?? null)) {
            return null;
        }

        foreach ($set['options'] as $code => $filters) {
            if (! is_string($code) || ! is_array($filters)) {
                return null;
            }
        }

        /** @var array<string, array<array-key, mixed>> */
        return $set['options'];
    }

    /**
     * The options with each missing count asked of the source over the starter's window.
     *
     * @param  array<string, FlowOption>  $options
     * @return array<string, FlowOption>
     */
    private function counted(Radar $radar, array $options, SourceContext $context): array
    {
        $missing = array_filter($options, fn (FlowOption $option): bool => $option->count === null);

        if ($missing === []) {
            return $options;
        }

        $resolved = $this->sources->listings('source.listings.count', $context);
        $this->spend($radar, count($missing) * RadarSourceBudget::cost($resolved->driver));

        foreach ($missing as $code => $option) {
            $window = SearchFilters::fromNormalised([...$option->filters->toArray(), 'posted_days' => Config::integer('radar.starter_window_days')]);
            $options[$code] = new FlowOption($option->code, $option->label, $option->rate, $resolved->source->count($window, $context), $option->filters);
        }

        return $options;
    }

    /** Spends source calls of the minute of the radar's user, or answers as a source that is down. */
    private function spend(Radar $radar, int $calls): void
    {
        if (! RadarSourceBudget::take($radar->user_id, $calls)) {
            throw new SourceUnavailable;
        }
    }

    /**
     * The hint of the radar's own flow: none for a week without listings.
     *
     * @return list<string>
     */
    private function hint(FlowEstimate $flow, string $locale): array
    {
        if ($flow->week === 0) {
            return [];
        }

        $perDay = $flow->week / $flow->days;
        $text = $perDay >= 1
            ? __('radar.relaxed.day', ['n' => (int) round($perDay)], $locale)
            : __('radar.relaxed.week', ['n' => $flow->week], $locale);

        return is_string($text) ? [$text] : [];
    }
}

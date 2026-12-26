<?php

namespace App\Jobs\Telegram;

use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Search\SearchCities;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Services\Telegram\WelcomeCounters;
use App\Services\Telegram\WelcomeCounts;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;

/**
 * Refreshes the welcome's numbers (WP-52, "Welcome counters"; Q-BOT-036 closed by specification): `active` is the sum
 * of `ListingSource::count()` over the cities of the reference and the three deals. A city is skipped when its region
 * is also in the reference. Each deal uses every type and no other filters. `new` adds `posted_days = 1`. The calls
 * go one after another, at most `bot.welcome.counters_calls_per_second` a second to a driver other than the in-memory
 * stub (the legacy driver gives background callers a share of its limit and answers `SourceUnavailable` beyond it).
 * One `SourceUnavailable` is retried once after a second; a second ends the run, keeps the previous value and starts
 * the cooldown of `WelcomeCounters::failed()` (no new run, and one warning, per `legacy.cache.after_failure`). On queue `default`; one try, 80 s
 * (below the 90 s after which Redis gives the job to a second worker), unique for 120 s.
 */
final class RefreshWelcomeCounters implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function uniqueFor(): int
    {
        return 120;
    }

    public function handle(SourceManager $sources, SearchFiltersNormaliser $normaliser, WelcomeCounters $counters): void
    {
        $context = SourceContext::system();
        $retried = false;
        $calls = 0;
        $active = 0;
        $new = 0;

        try {
            $resolved = $sources->listings('source.listings.count', $context);
            $pace = $resolved->driver === SourceDriver::Stub ? 0 : intdiv(1000, max(1, Config::integer('bot.welcome.counters_calls_per_second', 2)));
            $cities = $sources->reference('source.reference', $context)->source->reference($context)->cities;
            $codes = array_column($cities, 'code');

            foreach ($cities as $city) {
                if (array_intersect(SearchCities::coveringRegions($city->code), $codes) !== []) {
                    continue;
                }

                foreach (Deal::cases() as $deal) {
                    $raw = ['city' => $city->code, 'deal' => $deal->value, 'types' => array_map(fn (PropertyType $type): string => $type->value, PropertyType::forDeal($deal))];

                    foreach ([false, true] as $today) {
                        $filters = $normaliser->normalise($today ? $raw + ['posted_days' => 1] : $raw);
                        $count = $this->count($resolved->source, $filters, $context, $pace, $calls, $retried);
                        $today ? $new += $count : $active += $count;
                    }
                }
            }
        } catch (SourceUnavailable) {
            $counters->failed();

            return;
        }

        $counters->put(new WelcomeCounts($active, $new, $resolved->driver, now()->toImmutable()));
    }

    /**
     * One call, paced, with the one retry of the run.
     *
     *
     * @throws SourceUnavailable on the second unavailable answer of the run
     */
    private function count(ListingSource $source, SearchFilters $filters, SourceContext $context, int $pace, int &$calls, bool &$retried): int
    {
        if ($calls++ > 0 && $pace > 0) {
            Sleep::for($pace)->milliseconds();
        }

        try {
            return $source->count($filters, $context);
        } catch (SourceUnavailable $unavailable) {
            if ($retried) {
                throw $unavailable;
            }

            $retried = true;
            Sleep::for(1)->second();
            $calls++;

            return $source->count($filters, $context);
        }
    }
}

<?php

namespace App\Listeners\Owner;

use App\Enums\Currency;
use App\Events\Listings\LegacyCardFetched;
use App\Models\HarvestedMedian;
use App\Services\Owner\MedianBook;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps the legacy median of a fetched card (WP-84 part B, "Harvested medians and demand"; the `MedianHarvester` of the
 * specification): a comparison whose `scope` is `district` or `city`, whose `value` is a positive number of USD a month
 * (a per-m² `metric` is skipped: the cabinet compares by rooms, BR-API-060), whose `n` is set and whose `updated` is a
 * date at most `owner.medians.max_age_days` old and not in the future. A `near` comparison, a card without a matched
 * district, deal or rooms is skipped before the job is queued (`shouldQueue()`). The city is the reference city whose
 * districts hold the card's district (none, or more than one, → skipped); the rooms are the comparison's slice, else
 * the card's. The row of (`city`, district or `''`, rooms, deal) is inserted, or replaced when the incoming `updated`
 * is not older than the stored one; a replay changes nothing but `harvested_at`. Queued on `default`.
 */
final class HarvestMedian implements ShouldQueue
{
    public function __construct(private readonly SourceManager $sources) {}

    public function viaQueue(): string
    {
        return 'default';
    }

    public function shouldQueue(LegacyCardFetched $event): bool
    {
        return self::harvestable($event) !== null;
    }

    public function handle(LegacyCardFetched $event): void
    {
        $median = self::harvestable($event);

        if ($median === null || $event->districtCode === null) {
            return;
        }

        $city = $this->cityOf($event->districtCode);

        if ($city === null) {
            return;
        }

        $key = [
            'city' => $city,
            'district_code' => $median['scope'] === 'district' ? $event->districtCode : '',
            'rooms' => $median['rooms'],
            'deal' => $median['deal'],
        ];
        $values = ['value_usd' => $median['value'], 'n' => $median['n'], 'updated' => $median['updated']->toDateString(), 'harvested_at' => now()];

        DB::transaction(function () use ($key, $values, $median): void {
            HarvestedMedian::query()->insertOrIgnore([...$key, ...$values]);
            $stored = HarvestedMedian::query()->where($key)->lockForUpdate()->first();

            if ($stored !== null && ! $median['updated']->lessThan($stored->updated)) {
                DB::table('harvested_medians')->where($key)->update($values);
            }
        });
    }

    /**
     * The median a card carries when it may be kept, else null.
     *
     * @return array{scope: string, value: int, n: int, rooms: int, deal: string, updated: CarbonImmutable}|null
     */
    private static function harvestable(LegacyCardFetched $event): ?array
    {
        $comparison = $event->comparison;

        if ($comparison === null || $event->districtCode === null || $event->districtCode === '' || $event->deal === null
            || ! in_array($comparison->scope, ['district', 'city'], true) || $comparison->metric === 'm2'
            || $comparison->n === null || $comparison->n < 1 || ! is_finite($comparison->value) || $comparison->value < 1
            || $comparison->value > 2_147_483_647) {
            return null;
        }

        $rooms = $comparison->rooms ?? $event->rooms;
        $updated = self::date($comparison->updated);

        if ($rooms === null || $rooms < 1 || $rooms > 32_767 || $updated === null || $updated->lessThan(MedianBook::oldestKept())
            || $updated->greaterThan(CarbonImmutable::now(MedianBook::TIMEZONE)->addDay()->startOfDay())) {
            return null;
        }

        return [
            'scope' => (string) $comparison->scope,
            'value' => (int) round($comparison->value),
            'n' => $comparison->n,
            'rooms' => $rooms,
            'deal' => $event->deal,
            'updated' => $updated,
        ];
    }

    /** The calendar date of legacy's `median_updated` (`Y-m-d`, or a timestamp whose date part is read); null when unreadable. */
    private static function date(?string $updated): ?CarbonImmutable
    {
        if ($updated === null || preg_match('/^(\d{4}-\d{2}-\d{2})/', $updated, $match) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $match[1]);
        } catch (Throwable) {
            return null;
        }

        return $date instanceof CarbonImmutable && $date->format('Y-m-d') === $match[1] ? $date : null;
    }

    /** The reference city whose districts hold the code; null when none or more than one does. */
    private function cityOf(string $district): ?string
    {
        $context = new SourceContext(Config::string('app.locale'), Currency::Usd->value);
        $cities = [];

        foreach ($this->sources->reference('source.reference', $context)->source->reference($context)->cities as $city) {
            foreach ($city->districts as $known) {
                if ($known->code === $district) {
                    $cities[] = $city->code;
                }
            }
        }

        return count($cities) === 1 ? $cities[0] : null;
    }
}

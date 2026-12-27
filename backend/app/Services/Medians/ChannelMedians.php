<?php

namespace App\Services\Medians;

use App\Enums\ChannelListingStatus;
use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Models\HarvestedMedian;
use App\Services\Owner\MedianBook;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

final class ChannelMedians
{
    private const array KEY = ['city', 'district_code', 'rooms', 'deal'];

    public function compute(): int
    {
        $now = CarbonImmutable::now();
        $min = Config::integer('medians.min_count', Config::integer('matching.medians.min_count'));
        $sample = $this->sample($now);
        $groups = DB::getDriverName() === 'pgsql'
            ? $sample->select(self::KEY)->selectRaw('count(*) as n, percentile_cont(0.5) within group (order by price_usd) as value_usd')
                ->groupBy(...self::KEY)->havingRaw('count(*) >= ?', [$min])->get()
            : $this->sqliteGroups($sample, $min);

        $rows = [];
        foreach ($groups as $group) {
            $rows[] = [
                'city' => $group->city, 'district_code' => $group->district_code,
                'rooms' => $group->rooms, 'deal' => $group->deal,
                'value_usd' => (int) round($group->value_usd), 'n' => $group->n,
                'updated' => $now->setTimezone(MedianBook::TIMEZONE)->toDateString(), 'harvested_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            HarvestedMedian::query()->upsert($chunk, self::KEY, ['value_usd', 'n', 'updated', 'harvested_at']);
        }

        return count($rows);
    }

    private function sample(CarbonImmutable $now): Builder
    {
        $since = $now->subDays(Config::integer('matching.medians.days'));
        $eligible = DB::table('channel_listings')
            ->whereNull('merged_into_id')->where('type', PropertyType::Apartment)
            ->whereBetween('rooms', [1, 5])
            ->where(function (Builder $query) use ($since): void {
                $query->where('status', ChannelListingStatus::Active)->orWhere(function (Builder $gone) use ($since): void {
                    // Once a repeat takes over, counting the departed main as well would count the flat twice.
                    $gone->where('left_feed_at', '>', $since)->whereNotExists(function (Builder $replaced): void {
                        $replaced->selectRaw('1')->from('channel_listing_merges')
                            ->whereColumn('main_listing_id', 'channel_listings.id')->where('reverted_by', 'departure')
                            ->whereColumn('reverted_at', '>=', 'channel_listings.left_feed_at');
                    });
                });
            })
            ->where(function (Builder $query): void {
                foreach ([Deal::RentLong, Deal::Sale] as $deal) {
                    $query->orWhere(function (Builder $slice) use ($deal): void {
                        $slice->where('deal', $deal)->whereBetween('price_usd', Config::array('matching.medians.'.$deal->value));
                    });
                }
            });

        // Expand before ranking. The newest three in a district may differ from the city's three.
        $scopes = DB::query()->selectRaw('0 as whole_city')->unionAll(DB::query()->selectRaw('1 as whole_city'));
        $expanded = $eligible->crossJoinSub($scopes, 'scopes')
            ->whereRaw("(whole_city = 1 OR district_code <> '')")
            ->select(['city', 'rooms', 'deal', 'price_usd', 'source_channel_id', 'posted_at', 'number'])
            ->selectRaw("case when whole_city = 1 then '' else district_code end as district_code");
        $ranked = DB::query()->fromSub($expanded, 'expanded')->select('*')
            ->selectRaw('row_number() over (partition by city, district_code, rooms, deal, source_channel_id order by posted_at desc, number desc) as channel_rank');

        return DB::query()->fromSub($ranked, 'ranked')
            ->where(function (Builder $query): void {
                $query->where('city', '!=', 'tashkent')->orWhere('channel_rank', '<=', Config::integer('matching.medians.tashkent_channel_limit'));
            });
    }

    /** @return iterable<\stdClass> */
    private function sqliteGroups(Builder $sample, int $min): iterable
    {
        $groups = $sample->get()->groupBy(
            fn (object $row): string => serialize([$row->city, $row->district_code, $row->rooms, $row->deal]),
        );
        foreach ($groups as $group) {
            $n = $group->count();
            if ($n < $min) {
                continue;
            }
            $row = $group[0];
            $row->n = $n;
            $row->value_usd = $group->median('price_usd');

            yield $row;
        }
    }
}

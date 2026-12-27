<?php

namespace App\Console\Commands\Intake;

use App\Enums\ChannelPhotoStatus;
use App\Enums\IntakeEventStatus;
use App\Enums\IntakeItemStatus;
use App\Models\ChannelListing;
use App\Models\ChannelListingMerge;
use App\Models\ChannelListingPhoto;
use App\Models\IntakeEvent;
use App\Models\IntakeRequest;
use App\Models\Source;
use App\Services\Intake\IntakeSignals;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `intake:status` (WP-108): the intake in numbers, for today (Asia/Tashkent) and the last 24 hours. Events and photos are
 * those that came in the period, with what became of them by now. The first four rows of "Now" are the gauges of
 * `IntakeSignals`.
 *
 * Counts, source codes and city codes only: no channel, post, author or text.
 */
#[Signature('intake:status')]
#[Description('Print the numbers of the listing intake for today and the last 24 hours')]
final class IntakeStatus extends Command
{
    private const int CITIES = 20;

    public function handle(): int
    {
        $now = CarbonImmutable::now()->utc();
        $periods = ['today' => $now->setTimezone('Asia/Tashkent')->startOfDay()->utc(), '24 hours' => $now->subDay()];

        $this->pushes($periods, $now);
        $this->counts('Events, by result', 'Result', $periods, self::events(...));
        $this->counts('Photos, by state', 'State', $periods, self::photos(...));

        $this->components->info('Now');
        $this->table(['What', 'Count'], [
            ['Events waiting over 5 minutes', IntakeSignals::eventsWaiting()],
            ['Events failed', IntakeSignals::eventsFailed()],
            ['Photos of active listings waiting over 30 minutes', IntakeSignals::photosWaiting()],
            ['Listings in the feed', IntakeSignals::listingsActive()],
            ['Repeats joined in the last 24 hours', ChannelListingMerge::query()->whereNull('reverted_at')->where('merged_at', '>=', $now->subDay())->count()],
        ]);

        $this->listings('city', 'City', self::CITIES);
        $this->listings('deal', 'Deal');

        return self::SUCCESS;
    }

    /** @param  array<string, CarbonImmutable>  $periods */
    private function pushes(array $periods, CarbonImmutable $now): void
    {
        $counts = [];
        // The day's midnight is never older than 24 hours.
        foreach (IntakeRequest::query()->where('created_at', '>=', $periods['24 hours'])->select(['id', 'source_id', 'response', 'created_at'])->lazyById(200) as $request) {
            $items = array_count_values(array_column($request->results(), 'status'));
            foreach ($periods as $period => $since) {
                if ($request->created_at >= $since) {
                    foreach (['requests' => 1] + $items as $what => $count) {
                        $counts[$request->source_id][$period][$what] = ($counts[$request->source_id][$period][$what] ?? 0) + $count;
                    }
                }
            }
        }

        $statuses = array_column(IntakeItemStatus::cases(), 'value');
        $rows = [];
        foreach (Source::query()->orderBy('code')->get() as $source) {
            $last = IntakeSignals::lastPush($source);
            foreach (array_keys($periods) as $period) {
                $row = $counts[$source->id][$period] ?? [];
                $rows[] = [
                    $source->code.($source->is_active ? '' : ' (off)'), $period,
                    ...array_map(fn (string $what): int => $row[$what] ?? 0, ['requests', ...$statuses]),
                    $last === null ? '-' : (int) $last->diffInMinutes($now),
                ];
            }
        }

        $this->components->info('Pushes and their items');
        $this->table(['Source', 'Period', 'Requests', ...array_map(ucfirst(...), $statuses), 'Last push, minutes ago'], $rows);
    }

    /**
     * @param  array<string, CarbonImmutable>  $periods
     * @param  callable(CarbonImmutable): array<string, int>  $count
     */
    private function counts(string $title, string $head, array $periods, callable $count): void
    {
        $byPeriod = array_map($count, $periods);
        $names = array_keys(array_merge(...array_values($byPeriod)));
        sort($names);

        $this->components->info($title);
        $this->table([$head, ...array_map(ucfirst(...), array_keys($periods))], array_map(
            fn (string $name): array => [$name, ...array_map(fn (array $counts): int => $counts[$name] ?? 0, array_values($byPeriod))],
            $names,
        ));
    }

    /** @return array<string, int> */
    private static function events(CarbonImmutable $since): array
    {
        $counts = [];
        $rows = IntakeEvent::query()->toBase()->where('received_at', '>=', $since)
            ->groupBy('status', 'error')->selectRaw('status, error, count(*) as total')->get();
        foreach ($rows as $row) {
            $status = IntakeEventStatus::from((string) $row->status);
            // The error of a failed event is a class name, not a reason.
            $result = match ($status) {
                IntakeEventStatus::Received => 'waiting',
                IntakeEventStatus::Failed, IntakeEventStatus::Stale => $status->value,
                IntakeEventStatus::Processed => $row->error === null ? IntakeSignals::PUBLISHED : 'skipped: '.IntakeSignals::resultOf((string) $row->error),
            };
            $counts[$result] = ($counts[$result] ?? 0) + (int) $row->total;
        }

        return $counts;
    }

    /** @return array<string, int> */
    private static function photos(CarbonImmutable $since): array
    {
        $counts = [];
        foreach (['copied' => ChannelPhotoStatus::Ready, 'failed' => ChannelPhotoStatus::Failed, 'waiting' => ChannelPhotoStatus::Pending] as $name => $status) {
            $counts[$name] = ChannelListingPhoto::query()->where('status', $status)->where('created_at', '>=', $since)->count();
        }

        return $counts;
    }

    private function listings(string $column, string $head, ?int $limit = null): void
    {
        $rows = ChannelListing::query()->whereListed()->toBase()->groupBy($column)->select($column)->selectRaw('count(*) as total')
            ->orderByDesc('total')->orderBy($column)->limit($limit ?? PHP_INT_MAX)->pluck('total', $column);

        $this->components->info('Listings in the feed by '.strtolower($head).($limit === null ? '' : ", the first {$limit}"));
        $this->table([$head, 'Count'], $rows->map(fn (mixed $total, string $name): array => [$name, $total])->values()->all());
    }
}

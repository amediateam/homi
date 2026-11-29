<?php

namespace App\Console\Commands\Radar;

use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DatabaseClock;
use App\Services\Delivery\NullRadarSender;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/**
 * `radar:status` (WP-46): what the matcher and the outbox hold, for the operator before matching is switched on and
 * while it runs. First whether matching is on and whether a sender is bound, then the counts:
 *
 * | Row                                 | Counts                                                                    |
 * | ----------------------------------- | ------------------------------------------------------------------------- |
 * | Filter sets                         | every set                                                                 |
 * | Filter sets due                     | sets due now whose hash an active radar carries — what `radar:poll` takes |
 * | Filter sets failing                 | sets backing off after a source failure (`failures` > 0)                  |
 * | Outbox rows pending                 | neither sent nor failed, and not held by a fresh claim                    |
 * | Outbox rows due                     | pending rows due by the database clock — what `radar:release` releases    |
 * | Outbox rows failed in the last hour | rows whose `failed_at` lies within the last hour                          |
 * | … as unknown_outcome, last hour     | of those, the ones failed as `unknown_outcome`                            |
 * | … as unknown_outcome, last 24 hours | rows failed as `unknown_outcome` within the last 24 hours                 |
 *
 * The `unknown_outcome` rows — printed as `Outbox rows failed as unknown_outcome in the last hour` and `… in the last
 * 24 hours` — are sends that broke without saying whether the message left (DEC-114): lost for good, so the
 * production track watches their rate.
 *
 * Counts only: no listing, no user, nothing personal.
 */
#[Signature('radar:status')]
#[Description('Print the counts of the radar filter sets and of the radar outbox')]
class RadarStatus extends Command
{
    public function handle(RadarSender $sender, DatabaseClock $clock): int
    {
        $now = CarbonImmutable::now()->utc();

        $this->components->info(Config::boolean('radar.matching_enabled') ? 'Radar matching is on.' : 'Radar matching is off (RADAR_MATCHING_ENABLED).');

        if ($sender instanceof NullRadarSender) {
            $this->components->warn('No radar sender is bound yet (WP-57): pending rows wait.');
        }

        $this->table(['What', 'Count'], [
            ['Filter sets', (string) RadarFilterSet::query()->count()],
            ['Filter sets due', (string) RadarFilterSet::query()->withActiveRadar()->where('next_poll_at', '<=', $now)->count()],
            ['Filter sets failing', (string) RadarFilterSet::query()->where('failures', '>', 0)->count()],
            ['Outbox rows pending', (string) RadarOutboxItem::query()->pending($now)->count()],
            ['Outbox rows due', (string) RadarOutboxItem::query()->pending($now)->where('release_at', '<=', $clock->now())->count()],
            ['Outbox rows failed in the last hour', (string) RadarOutboxItem::query()->where('failed_at', '>=', $now->subHour())->count()],
            ['Outbox rows failed as unknown_outcome in the last hour', (string) self::unknownOutcomes($now->subHour())],
            ['Outbox rows failed as unknown_outcome in the last 24 hours', (string) self::unknownOutcomes($now->subDay())],
        ]);

        return self::SUCCESS;
    }

    /** The rows failed as `unknown_outcome` at or after the moment. */
    private static function unknownOutcomes(CarbonImmutable $since): int
    {
        return RadarOutboxItem::query()->where('fail_reason', 'unknown_outcome')->where('failed_at', '>=', $since)->count();
    }
}

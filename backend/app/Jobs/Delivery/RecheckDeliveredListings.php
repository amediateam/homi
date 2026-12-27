<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Enums\SourceDriver;
use App\Events\Listings\ListingWithdrawn;
use App\Exceptions\ApiException;
use App\Models\BotListingMessage;
use App\Models\ListingRef;
use App\Services\Delivery\DeliveryPause;
use App\Services\Listings\ListingNumber;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Legacy\LegacyBreaker;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rechecks the recently delivered listings for a confirmed withdrawal at the source (WP-57, B2, G7; WP-109):
 *
 * - nothing runs while `DeliveryPause` is on;
 * - first, every digest message whose `withdraw_pending` rows were set more than ten minutes ago gets its
 *   `EditDigestWithdrawn` again, its unique lock released first (a job that never ran would hold it for a day);
 * - then, on the native driver or on the legacy one with its breaker closed, the numbers of `sent` card and digest rows
 *   (not a phone reply or an album photo) are read in batches of 50. Owner listings raise their own events, and so do
 *   channel listings (`ChannelCards`): for these it only finds a card that was sent while its listing was leaving;
 * - on the legacy driver a batch of ten numbers or more with more than half of them withdrawn is an anomaly: the run stops with the warning
 *   `delivery.recheck_anomaly` and raises nothing from that batch, unless an operator accepted the anomaly for this run
 *   (`delivery:recheck-delivered --accept-anomaly`, G26): then the batch is judged by its signals and logged as
 *   `delivery.recheck.anomaly_accepted`;
 * - a run raises at most `delivery.recheck_max_withdrawals` events and a Tashkent day at most
 *   `delivery.recheck_max_withdrawals_per_day`, each compared with `>=` before an event (0 raises none); at a cap the
 *   run stops with a warning carrying the count, and the numbers left unchecked are read by a later run.
 */
final class RecheckDeliveredListings
{
    use Dispatchable;

    private const int BATCH_SIZE = 50;

    /** A batch this large or larger is judged by the share of its withdrawals. */
    private const int ANOMALY_MIN_BATCH = 10;

    /** Minutes a digest row may stay `withdraw_pending` before its re-render is dispatched again. */
    private const int PENDING_MINUTES = 10;

    public function __construct(private bool $acceptAnomaly = false) {}

    public function handle(SourceManager $sources, LegacyBreaker $breaker, DeliveryPause $pause): void
    {
        if ($pause->isOn()) {
            return;
        }

        $this->sweepPendingDigests();

        $context = SourceContext::system();

        try {
            $resolved = $sources->listings('source.listings.card', $context);
        } catch (ApiException) {
            return;
        }

        $native = $resolved->driver === SourceDriver::Native;
        if (! $native && ($resolved->driver !== SourceDriver::Legacy || Config::boolean('legacy.fake') || $breaker->isOpen())) {
            return;
        }

        $numbers = BotListingMessage::query()
            ->where('state', CardMessageState::Sent)
            ->whereIn('origin', [...CardOrigin::cards(), CardOrigin::Digest])
            ->where('sent_at', '>=', now()->subDays(Config::integer('delivery.recheck_days')))
            ->where('listing_number', '<', ListingNumber::floor())
            ->select('listing_number')->distinct()->lazyById(500, 'listing_number')
            ->map(fn (BotListingMessage $copy): int => $copy->listing_number)
            ->reject(fn (int $number): bool => Cache::has(self::key($number)));

        $runLimit = Config::integer('delivery.recheck_max_withdrawals');
        $withdrawals = 0;

        foreach ($numbers->take(self::BATCH_SIZE * Config::integer('delivery.recheck_max_batches'))->chunk(self::BATCH_SIZE) as $chunk) {
            if (! $native && $breaker->isOpen()) {
                return;
            }

            $withdrawn = $this->check(array_values($chunk->all()), $resolved->source, $context, $native);

            if ($withdrawn === null) {
                return;
            }

            foreach ($withdrawn as $number) {
                if ($withdrawals >= $runLimit) {
                    Log::warning('delivery.recheck.withdrawal_cap', ['count' => $withdrawals]);

                    return;
                }

                if (self::today() >= Config::integer('delivery.recheck_max_withdrawals_per_day')) {
                    Log::warning('delivery.recheck.daily_cap', ['count' => self::today()]);

                    return;
                }

                ListingWithdrawn::dispatch($number, 'source');
                Cache::put(self::key($number), true, now()->addHours(Config::integer('delivery.recheck_interval_hours')));
                Cache::add(self::dayKey(), 0, now()->addDays(2));
                Cache::increment(self::dayKey());
                $withdrawals++;
            }
        }
    }

    /**
     * The unique lock of a job that never started (lost with its queue, say) would hold for a day and swallow this
     * dispatch, so it is released first; a job still queued then runs twice, which its pending-only finish allows.
     */
    private function sweepPendingDigests(): void
    {
        $locks = new UniqueLock(app(Repository::class));

        BotListingMessage::query()
            ->where('state', CardMessageState::WithdrawPending)
            ->where('origin', CardOrigin::Digest)
            ->whereNotNull('chat_id')->whereNotNull('message_id')
            ->where(fn (Builder $query): Builder => $query->whereNull('edited_at')->orWhere('edited_at', '<', now()->subMinutes(self::PENDING_MINUTES)))
            ->select(['chat_id', 'message_id'])->distinct()
            ->get()
            ->each(function (BotListingMessage $row) use ($locks): void {
                $job = new EditDigestWithdrawn((int) $row->chat_id, (int) $row->message_id);
                $locks->release($job);
                dispatch($job);
            });
    }

    /**
     * The batch's withdrawn numbers, in the batch's order; the numbers found live are remembered for
     * `delivery.recheck_interval_hours`. Null stops the run: the batch is an anomaly.
     *
     * @param  list<int>  $numbers
     * @return list<int>|null
     */
    private function check(array $numbers, ListingSource $source, SourceContext $context, bool $native): ?array
    {
        try {
            $previews = $source->previews($numbers, $context);
        } catch (Throwable $failure) {
            Log::warning('delivery.recheck.batch_failed', ['type' => $failure::class]);

            return [];
        }

        $refs = ListingRef::query()->whereIn('listing_number', $numbers)->get()->keyBy('listing_number');
        $withdrawn = [];
        $live = [];

        foreach ($numbers as $number) {
            $ref = $refs->get($number);
            $preview = $previews[$number] ?? null;

            if ($ref?->merged_into === null && ($preview === null
                ? $ref?->gone_at !== null
                : $preview->number === $number && $preview->statusText !== null)) {
                $withdrawn[] = $number;
            } else {
                $live[] = $number;
            }
        }

        // HOMI's own table cannot fail half-way as a remote source can, and a whole channel may have left.
        if (! $native && count($numbers) >= self::ANOMALY_MIN_BATCH && count($withdrawn) * 2 > count($numbers)) {
            if (! $this->acceptAnomaly) {
                Log::warning('delivery.recheck_anomaly', ['batch' => count($numbers), 'withdrawn' => count($withdrawn)]);

                return null;
            }

            Log::warning('delivery.recheck.anomaly_accepted', ['batch' => count($numbers), 'withdrawn' => count($withdrawn)]);
        }

        $ttl = now()->addHours(Config::integer('delivery.recheck_interval_hours'));

        foreach ($live as $number) {
            Cache::put(self::key($number), true, $ttl);
        }

        return $withdrawn;
    }

    private static function today(): int
    {
        return (int) Cache::get(self::dayKey(), 0);
    }

    private static function dayKey(): string
    {
        return 'delivery:recheck:withdrawals:'.CarbonImmutable::now('Asia/Tashkent')->format('Y-m-d');
    }

    private static function key(int $number): string
    {
        return 'delivery:rechecked:'.$number;
    }
}

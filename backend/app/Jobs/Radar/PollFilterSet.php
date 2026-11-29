<?php

namespace App\Jobs\Radar;

use App\Enums\ListingSort;
use App\Enums\SourceDriver;
use App\Exceptions\AccessDenied;
use App\Exceptions\Sources\LegacyBusy;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\RadarFilterSet;
use App\Services\Delivery\FilterSetRegistry;
use App\Services\Delivery\RadarMatcher;
use App\Services\Search\ListingQuery;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Data\ListingPage;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

/**
 * One poll of one filter set (WP-46, `25` §5): what is new in the listing source for the search, handed to
 * `RadarMatcher::fanOut()`. Dispatched by `radar:poll`.
 *
 * 1. It polls nothing while `radar.matching_enabled` is off, for a set that is gone or that no active radar holds any
 *    more (`FilterSetRegistry::hasActiveRadar()`; a set left by a replaced or deleted search waits for `radar:prune`),
 *    or when `source.listings.feed` resolves to `stub` or to legacy on its fixtures (`legacy.fake`) — checked again
 *    here, since the driver can change between the dispatch and the run: real users never get demo listings (RK-27).
 * 2. The first page of the feed by `new` (20) for the set's filters (`posted_days` null), in a new
 *    `SourceContext::system()`: no user, so nothing personal is read, and the legacy client takes it as a background
 *    call with only its share of the outbound budget (WP-41).
 * 3. First poll (`baseline_at` null): the page's numbers become the ring, newest first, and its newest posting time (as
 *    in 5) the watermark (`watermark_at`); nothing is matched — the past is the starter's (WP-45). A set that was idle
 *    is baselined again the same way: kept while none of its radars was active (paused overnight, before `radar:prune`
 *    came), its ring and watermark are stale, and a catch-up would send up to three pages published meanwhile. Idle
 *    means: every active radar of the set became active for it (`Radar::activatedAt()`: created, answered as a paused
 *    twin, switched on again, or moved into this set by new filters while active) more than two intervals after the
 *    last poll — no radar of it stayed active through the gap — whatever `failures` holds, so a set paused while it
 *    was failing is baselined too, and so is an idle set an active radar enters. Decided here, from the radars' own
 *    writes, and not when the radar is saved: `radar:poll` may move the set before the listener of the save runs. A
 *    save that keeps a radar's set (its mode, its hidden listings shown again, filters within the same search) is no
 *    resume, so a set the budget starved, a stop of `radar:poll` held back or an outage backed off keeps its ring and
 *    catches up though its radar is saved meanwhile; so does a set whose other radar stayed on.
 * 4. Later polls: a listing is new when its number is not in the ring (`seen_numbers`) and it was posted after the
 *    watermark less `radar.watermark_tolerance` (30 minutes) — or either time is unknown. The ring alone holds only
 *    what was ever on page one, so an older listing that moves up into page one when newer ones are withdrawn, rented
 *    or edited out of the search would otherwise be taken for new and sent to every user of the set, weeks old. While
 *    every listing of a page is new and a next page exists, the next page is read, up to `radar.poll_max_pages` (3)
 *    pages; a seen or an old listing ends the paging, and older listings beyond the pages are not matched. Only new
 *    listings are matched; a changed price of a seen one is not (Q-API-027). The tolerance is a trade: a listing the
 *    source files up to that much behind a newer one it filed before (a collector running late) is still matched,
 *    and an old listing posted within that much of the watermark that moves up into page one is taken for new.
 * 5. The new listings are fanned out oldest first. After each one the ring is saved with it at the head (cut to
 *    `radar.seen_ring`, 200), so a poll that dies midway — one try, 60 s, or a database failure the matcher throws on
 *    (`RadarMatcher`: a lost connection, a second deadlock) — has its fanned-out listings in the ring and the next
 *    poll fans out only the rest (a fan-out replayed after a death is harmless: every write is on a unique pair). Then
 *    `last_polled_at`, `failures` 0 and the watermark: the newest posting time the poll read, never earlier than it
 *    was and never one more than 5 minutes past now (bad data or a wrong zone would otherwise stop the set until
 *    then) — moved only now, so a poll that died midway leaves its unfanned listings new for the next one.
 * 6. `SourceUnavailable` on any page (the legacy breaker included), or legacy's answer that it is paused
 *    (`AccessDenied`, which the breaker counts as no failure): nothing is matched, the ring stays, `failures` + 1 and
 *    the next poll after `poll_interval × 2^failures` seconds, at most an hour; the job ends normally, so no failed job
 *    is left. `radar:poll` has already moved `next_poll_at` by the interval for a run that succeeds.
 * 7. `LegacyBusy` — the outbound limiter had no place for a read, a background call's share of the second being taken
 *    (by other polls, previews, card reads) — is contention, not an outage: nothing is matched, the ring stays,
 *    `failures` is left as it is and the set is due again 15 to 60 s later, so `radar:poll` takes it within a minute.
 *
 * It carries the set's key, not the model, and reads the set when it runs. Queue `radar`; unique per key for 300 s
 * (`ShouldBeUnique`: a dispatch while the set's last poll waits or runs is dropped); one try; 60 s. Two polls of one set
 * never run at once: a poll that waited past the unique lock (a backlog, a restart) may meet the next one, so each run
 * takes the cache lock `radar:poll:<key>` (90 s, longer than its timeout) and one that finds it taken polls nothing.
 */
class PollFilterSet implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** The feed page the poll reads (`25` §5: one page of 20). */
    private const int PAGE = 20;

    /** The soonest and latest retry after the legacy limiter had no place for a read (s). */
    private const int BUSY_RETRY_MIN = 15;

    private const int BUSY_RETRY_MAX = 60;

    /** How long the lock of one set's poll may outlive a run that died (s): longer than the job's timeout. */
    private const int LOCK_SECONDS = 90;

    /** How far past now a posting time may lie and still count for the watermark (s): a clock off by a little. */
    private const int FUTURE_SLACK = 300;

    /** The longest back-off of a failing set (s). */
    private const int MAX_BACK_OFF = 3600;

    /** The largest stored failure count (`radar_filter_sets.failures`, a small integer). */
    private const int MAX_FAILURES = 32767;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(public readonly string $setKey)
    {
        $this->onQueue('radar');
    }

    public function uniqueId(): string
    {
        return $this->setKey;
    }

    public function handle(SourceManager $sources, RadarMatcher $matcher, FilterSetRegistry $registry): void
    {
        if (! Config::boolean('radar.matching_enabled')) {
            return;
        }

        $lock = Cache::lock('radar:poll:'.$this->setKey, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $this->poll($sources, $matcher, $registry);
        } finally {
            $lock->release();
        }
    }

    private function poll(SourceManager $sources, RadarMatcher $matcher, FilterSetRegistry $registry): void
    {
        $set = RadarFilterSet::query()->find($this->setKey);

        if ($set === null || ! $registry->hasActiveRadar($set)) {
            return;
        }

        $now = CarbonImmutable::now()->utc();
        $context = SourceContext::system();

        try {
            $resolved = $sources->listings('source.listings.feed', $context);

            if ($resolved->driver === SourceDriver::Stub || ($resolved->driver === SourceDriver::Legacy && Config::boolean('legacy.fake'))) {
                return;
            }

            $first = $this->page($resolved->source, $set, null, $context);

            if ($set->baseline_at === null || $this->wasIdle($set, $now)) {
                $set->forceFill([
                    'seen_numbers' => $this->ring(array_map(fn (ListingSummary $item): int => $item->number, $first->items), []),
                    'watermark_at' => self::newest($first->items, null, $now),
                    'baseline_at' => $now,
                    'last_polled_at' => $now,
                    'failures' => 0,
                ])->save();

                return;
            }

            ['new' => $new, 'newest' => $watermark] = $this->newListings($resolved->source, $set, $first, $context, $now);
        } catch (LegacyBusy) {
            $set->forceFill(['next_poll_at' => $now->addSeconds(random_int(self::BUSY_RETRY_MIN, self::BUSY_RETRY_MAX))])->save();

            return;
        } catch (SourceUnavailable|AccessDenied) {
            $failures = min($set->failures + 1, self::MAX_FAILURES);
            $set->forceFill([
                'failures' => $failures,
                'next_poll_at' => $now->addSeconds(min(Config::integer('radar.poll_interval') * 2 ** min($failures, 12), self::MAX_BACK_OFF)),
            ])->save();

            return;
        }

        $seen = $set->seen_numbers;
        $newest = array_keys($new);
        $done = [];

        foreach (array_reverse($new, true) as $number => $listing) {
            $matcher->fanOut($set, $listing);
            $done[$number] = true;
            $set->forceFill(['seen_numbers' => $this->ring(array_values(array_filter($newest, fn (int $n): bool => isset($done[$n]))), $seen)])->save();
        }

        $set->forceFill(['seen_numbers' => $this->ring($newest, $seen), 'watermark_at' => $watermark, 'last_polled_at' => $now, 'failures' => 0])->save();
    }

    /** Whether no radar of the set stayed active since its last poll (see the class): every one became active after the gap. */
    private function wasIdle(RadarFilterSet $set, CarbonImmutable $now): bool
    {
        if ($set->last_polled_at === null) {
            return false;
        }

        $gapEnd = $set->last_polled_at->utc()->addSeconds(2 * Config::integer('radar.poll_interval'));

        if (! $now->greaterThan($gapEnd)) {
            return false;
        }

        $held = false;

        foreach ($set->activeRadars()->lazyById(200) as $radar) {
            if (! FilterSetRegistry::holds($set, $radar)) {
                continue;
            }

            if (! $radar->activatedAt()->greaterThan($gapEnd)) {
                return false;
            }

            $held = true;
        }

        return $held;
    }

    /**
     * The new listings of the pages (see the class), newest first, each once — the first page, and the next ones while a
     * whole page is new — and the newest posting time read, never earlier than the set's watermark.
     *
     * @return array{new: array<int, ListingSummary>, newest: CarbonImmutable|null} the new listings by number
     *
     * @throws SourceUnavailable|AccessDenied
     */
    private function newListings(ListingSource $source, RadarFilterSet $set, ListingPage $page, SourceContext $context, CarbonImmutable $now): array
    {
        $seen = array_flip($set->seen_numbers);
        $after = $set->watermark_at?->utc()->subSeconds(max(0, Config::integer('radar.watermark_tolerance')));
        $newest = $set->watermark_at?->utc();
        $new = [];
        $pages = 1;

        while (true) {
            $whole = $page->items !== [];
            $newest = self::newest($page->items, $newest, $now);

            foreach ($page->items as $item) {
                $posted = self::postedAt($item);

                if (isset($seen[$item->number]) || ($after !== null && $posted !== null && ! $posted->greaterThan($after))) {
                    $whole = false;
                } else {
                    $new[$item->number] ??= $item;
                }
            }

            if (! $whole || $page->nextCursor === null || $pages >= Config::integer('radar.poll_max_pages')) {
                return ['new' => $new, 'newest' => $newest];
            }

            $page = $this->page($source, $set, $page->nextCursor, $context);
            $pages++;
        }
    }

    /**
     * The newest posting time of the items and the given one, or null when none is known. A posting time more than
     * `FUTURE_SLACK` (5 minutes) past now is left out — bad data or a wrong zone — so the watermark never moves into
     * the future, where every later listing would be older than it.
     *
     * @param  list<ListingSummary>  $items
     */
    private static function newest(array $items, ?CarbonImmutable $newest, CarbonImmutable $now): ?CarbonImmutable
    {
        $latest = $now->addSeconds(self::FUTURE_SLACK);

        foreach ($items as $item) {
            $posted = self::postedAt($item);

            if ($posted !== null && ! $posted->greaterThan($latest) && ($newest === null || $posted->greaterThan($newest))) {
                $newest = $posted;
            }
        }

        return $newest;
    }

    /** The listing's posting time in UTC, or null when the source gave none it could read. */
    private static function postedAt(ListingSummary $item): ?CarbonImmutable
    {
        if ($item->postedAt === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($item->postedAt)->utc();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /** @throws SourceUnavailable|AccessDenied */
    private function page(ListingSource $source, RadarFilterSet $set, ?string $cursor, SourceContext $context): ListingPage
    {
        return $source->feed(new ListingQuery($set->searchFilters(), ListingSort::New, $cursor, self::PAGE), $context);
    }

    /**
     * The ring with the numbers at its head, each once, cut to `radar.seen_ring`.
     *
     * @param  list<int>  $head  newest first
     * @param  list<int>  $ring
     * @return list<int>
     */
    private function ring(array $head, array $ring): array
    {
        return array_slice(array_values(array_unique([...$head, ...$ring])), 0, max(1, Config::integer('radar.seen_ring')));
    }
}

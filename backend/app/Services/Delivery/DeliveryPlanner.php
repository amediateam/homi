<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\OutboxKind;
use App\Enums\RadarMode;
use App\Events\Delivery\DeliveryDue;
use App\Models\Radar;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Identity\DigestSchedule;
use App\Services\Identity\QuietWindow;
use App\Services\Identity\SettingsService;
use App\Services\Identity\UserSettingsData;
use App\Services\Listings\ListingPointer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * When a radar's match leaves for the user's chat (WP-46; task `KV-BE-110`, `25` §5): one release time per outbox row,
 * from the user's quiet hours and digest hours (`QuietWindow`, `DigestSchedule` of WP-40, through `SettingsService`).
 *
 * The time rule (`release()`, a pure function of its arguments; Asia/Tashkent wall clock through the zone name, the
 * answer in UTC, ADR-0006):
 *
 * | Radar mode | The moment is       | `kind`       | `release_at`                                                          |
 * | ---------- | ------------------- | ------------ | --------------------------------------------------------------------- |
 * | `instant`  | outside quiet hours | `instant`    | the moment                                                            |
 * | `instant`  | inside quiet hours  | `quiet_hold` | the end of the window («всё, что появилось за ночь, — одной подборкой утром») |
 * | `digest`   | any                 | `digest`     | the next digest hour at or after the moment; the window's end when that hour is quiet |
 *
 * The window is half-open (its first hour is quiet, its end hour is not); a stored window of 24 hours (equal ends)
 * counts as off — `UserSettingsData` reads it as such, here and at the claim. A user without digest hours uses `delivery.default_digest_hours`; when that is empty
 * too, a digest match leaves at the moment. The instant cap of DEC-20 (`delivery.instant_cap_per_radar_per_hour`) is
 * undecided and not applied. Starter listings are not planned here: the bot's wizard (WP-54) sends them and claims
 * them in the ledger.
 *
 * `plan()` writes the row with an insert that ignores the unique (`user_id`, `listing_number`), so a retried or
 * duplicated match writes nothing. A second radar of the user matching the same listing changes the row only when the
 * row is a pending `digest` row (unclaimed, unsent, unfailed) and the new radar is `instant`: then the row takes the
 * instant radar and its release (an instant radar wins, then the older one), in one conditional update. A sent row
 * stays until `radar:prune`, so a pair is not planned again before that (the ledger holds it anyway). A failed row
 * (neither sent nor sendable; its ledger claim was released) does not block a later match for its 30 days: the match
 * resets it to a new pending row of its own — its radar, kind, match and release time and pointer, no attempt, no
 * author check counted, no claim, no send under way, no failure — in one conditional update on the unique pair, so of
 * two matches racing on it only the first resets it and the second is a plan of a pending row like any other. A row
 * failed as `unknown_outcome` is never reset: it may have left, so it stays failed whatever the ledger holds (DEC-114).
 * `replanForUser()` moves the user's pending rows after his quiet or digest hours changed, all from one moment, so rows
 * held for one window keep one release time (the digest group of the delivery job):
 *
 * - a row that is due already stays due, unless the new window holds the moment: then it waits for the window's end,
 *   an `instant` row as `quiet_hold` (due instant cards wait for the morning digest), a `digest` row as `digest`;
 * - a future `digest` row: the next slot of the new hours at or after the moment, the window's end when it is quiet;
 * - a future `instant` or `quiet_hold` row, when the moment is inside the new window: `quiet_hold` until its end;
 * - a future `quiet_hold` row, when the moment is outside the new window: due at the moment, still one digest;
 * - a future `instant` row (a back-off or a deferral) outside the new window stays as it is;
 * - a row in a back-off — an attempt counted and its release no further off than the longest back-off
 *   (`delivery.retry_minutes`, 15 minutes) — keeps its retry time, whatever its kind: a digest slot or a morning
 *   release recomputed from the moment would skip or stretch the back-off. When the new window holds that time (or the
 *   moment, for a row due already) it waits for the window's end, an `instant` row as `quiet_hold`. A row with attempts
 *   released later than that waits for a window's end or a slot, and is replanned like any other; a deferral counts
 *   no attempt, so a deferred row is replanned like a fresh one.
 *
 * A replay of the same settings therefore moves nothing and raises nothing.
 *
 * `replanForUser()` locks the user's rows in id order, the order `DatabaseRadarOutbox::drop()` locks them in, so a replan
 * and a drop of one user wait for each other instead of deadlocking.
 *
 * Neither method touches a row held by a fresh claim (a send in progress) or a sent row, and `replanForUser()` no failed
 * row either. When a planned, reset or moved row is due at the moment, `DeliveryDue` is raised for the user, after the
 * commit of any open transaction.
 */
final readonly class DeliveryPlanner
{
    /** The width of `radar_outbox.source_channel`. */
    private const int MAX_CHANNEL = 64;

    public function __construct(private SettingsService $settings) {}

    /**
     * The kind and UTC release time of a match at the moment. Pure: reads neither the clock nor the configuration.
     *
     * @param  list<int>  $defaultDigestHours  the digest hours of a user who has none
     * @return array{kind: OutboxKind, release_at: CarbonImmutable}
     */
    public static function release(RadarMode $mode, QuietWindow $quiet, DigestSchedule $digest, array $defaultDigestHours, CarbonImmutable $now): array
    {
        $now = $now->utc();

        if ($mode === RadarMode::Instant) {
            return $quiet->contains($now)
                ? ['kind' => OutboxKind::QuietHold, 'release_at' => ($quiet->endAfter($now) ?? $now)->utc()]
                : ['kind' => OutboxKind::Instant, 'release_at' => $now];
        }

        $schedule = $digest->hours === [] ? DigestSchedule::fromHours($defaultDigestHours) : $digest;
        $slot = $schedule->nextSlotAtOrAfter($now) ?? $now;

        if ($quiet->contains($slot)) {
            $slot = $quiet->endAfter($slot) ?? $slot;
        }

        return ['kind' => OutboxKind::Digest, 'release_at' => $slot->utc()];
    }

    /**
     * Plans the radar's match of the listing for the user (the radar's own user): the row written, reset or upgraded, or null
     * when the user's row for the listing stays as it was.
     */
    public function plan(User $user, Radar $radar, ListingPointer $listing, CarbonImmutable $now): ?RadarOutboxItem
    {
        $now = $now->utc();
        $hours = $this->hoursOf($this->settings->get($user));
        $release = self::release($radar->mode, $hours['quiet'], $hours['digest'], $hours['defaultDigestHours'], $now);
        $channel = $listing->channel !== null && mb_strlen($listing->channel) <= self::MAX_CHANNEL ? $listing->channel : null;

        $match = [
            'radar_id' => $radar->id,
            'source_channel' => $channel,
            'source_post_id' => $channel === null ? null : $listing->postId,
            'kind' => $release['kind']->value,
            'matched_at' => $now,
            'release_at' => $release['release_at'],
            'attempts' => 0,
            'author_checks' => 0,
        ];

        $planned = RadarOutboxItem::query()->insertOrIgnore(['user_id' => $user->id, 'listing_number' => $listing->number, ...$match]) === 1
            || $this->reset($user, $listing->number, $match)
            || ($radar->mode === RadarMode::Instant && $this->upgrade($user, $radar, $listing->number, $release));

        if (! $planned) {
            return null;
        }

        if ($release['release_at']->lessThanOrEqualTo($now)) {
            DeliveryDue::dispatch($user->id);
        }

        return RadarOutboxItem::query()->where('user_id', $user->id)->where('listing_number', $listing->number)->first();
    }

    /**
     * Moves the user's pending rows to the release times of his present settings, from the moment (now by default):
     * how many rows moved.
     */
    public function replanForUser(User $user, ?CarbonImmutable $now = null): int
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $hours = $this->hoursOf($this->settings->get($user->unsetRelation('settings')));

        $groups = DB::transaction(function () use ($user, $hours, $now): array {
            /** @var array<string, array{kind: OutboxKind, release_at: CarbonImmutable, ids: list<int>}> $groups */
            $groups = [];
            $rows = RadarOutboxItem::query()->where('user_id', $user->id)->pending($now)->orderBy('id')->lockForUpdate()->get(['id', 'kind', 'release_at', 'attempts']);

            foreach ($rows as $row) {
                $next = $row->attempts > 0 && $row->release_at->lessThanOrEqualTo($now->addMinutes(self::longestBackOff()))
                    ? self::retried($row->kind, $row->release_at, $hours['quiet'], $now)
                    : self::replanned($row->kind, $row->release_at, $hours['quiet'], $hours['digest'], $hours['defaultDigestHours'], $now);

                if ($next === null || ($next['kind'] === $row->kind && $next['release_at']->equalTo($row->release_at))) {
                    continue;
                }

                $key = $next['kind']->value.'|'.$next['release_at']->toIso8601String();
                $groups[$key] ??= [...$next, 'ids' => []];
                $groups[$key]['ids'][] = $row->id;
            }

            foreach ($groups as $group) {
                RadarOutboxItem::query()->whereKey($group['ids'])->update(['kind' => $group['kind']->value, 'release_at' => $group['release_at']]);
            }

            return $groups;
        });

        if (array_filter($groups, fn (array $group): bool => $group['release_at']->lessThanOrEqualTo($now)) !== []) {
            DeliveryDue::dispatch($user->id);
        }

        return array_sum(array_map(fn (array $group): int => count($group['ids']), $groups));
    }

    /**
     * The new kind and release time of a pending row of the kind and release time, or null when it stays as it is.
     *
     * @param  list<int>  $defaultDigestHours
     * @return array{kind: OutboxKind, release_at: CarbonImmutable}|null
     */
    private static function replanned(OutboxKind $kind, CarbonImmutable $releaseAt, QuietWindow $quiet, DigestSchedule $digest, array $defaultDigestHours, CarbonImmutable $now): ?array
    {
        if ($releaseAt->lessThanOrEqualTo($now)) {
            return $quiet->contains($now)
                ? ['kind' => $kind === OutboxKind::Digest ? OutboxKind::Digest : OutboxKind::QuietHold, 'release_at' => ($quiet->endAfter($now) ?? $now)->utc()]
                : null;
        }

        if ($kind === OutboxKind::Digest) {
            return self::release(RadarMode::Digest, $quiet, $digest, $defaultDigestHours, $now);
        }

        $release = self::release(RadarMode::Instant, $quiet, $digest, $defaultDigestHours, $now);

        if ($release['kind'] === OutboxKind::QuietHold) {
            return $release;
        }

        return $kind === OutboxKind::QuietHold ? ['kind' => OutboxKind::QuietHold, 'release_at' => $now] : null;
    }

    /** The longest back-off of a transient failure, in minutes (`delivery.retry_minutes`). */
    private static function longestBackOff(): int
    {
        $minutes = array_filter(Config::array('delivery.retry_minutes'), is_int(...));

        return $minutes === [] ? 1 : max($minutes);
    }

    /**
     * The new kind and release time of a pending row in a back-off, or null when it keeps its retry time: the end of the
     * new quiet window when that window holds the retry time (or the moment, for a row due already).
     *
     * @return array{kind: OutboxKind, release_at: CarbonImmutable}|null
     */
    private static function retried(OutboxKind $kind, CarbonImmutable $releaseAt, QuietWindow $quiet, CarbonImmutable $now): ?array
    {
        $moment = $releaseAt->greaterThan($now) ? $releaseAt->utc() : $now;

        if (! $quiet->contains($moment)) {
            return null;
        }

        return [
            'kind' => $kind === OutboxKind::Instant ? OutboxKind::QuietHold : $kind,
            'release_at' => ($quiet->endAfter($moment) ?? $moment)->utc(),
        ];
    }

    /**
     * Turns the user's failed and unsent row of the listing into a new pending row of the match; whether it did. One
     * conditional update: of two matches racing on the row, only the first finds it failed. A row failed as
     * `unknown_outcome` is never turned back: it may have left (at most once, DEC-114), whatever the ledger holds.
     *
     * @param  array{radar_id: string, source_channel: string|null, source_post_id: int|null, kind: string, matched_at: CarbonImmutable, release_at: CarbonImmutable, attempts: int, author_checks: int}  $match
     */
    private function reset(User $user, int $number, array $match): bool
    {
        return RadarOutboxItem::query()
            ->where('user_id', $user->id)->where('listing_number', $number)->whereNotNull('failed_at')->whereNull('sent_at')
            ->where(fn (Builder $failure) => $failure->whereNull('fail_reason')->orWhere('fail_reason', '!=', 'unknown_outcome'))
            ->update([...$match, 'claimed_at' => null, 'sending_at' => null, 'failed_at' => null, 'fail_reason' => null]) === 1;
    }

    /**
     * Upgrades the user's pending `digest` row of the listing to the instant radar's release; whether it did.
     *
     * @param  array{kind: OutboxKind, release_at: CarbonImmutable}  $release
     */
    private function upgrade(User $user, Radar $radar, int $number, array $release): bool
    {
        return RadarOutboxItem::query()
            ->where('user_id', $user->id)->where('listing_number', $number)->where('kind', OutboxKind::Digest->value)
            ->whereNull('claimed_at')->whereNull('sent_at')->whereNull('failed_at')
            ->update(['radar_id' => $radar->id, 'kind' => $release['kind']->value, 'release_at' => $release['release_at']]) === 1;
    }

    /**
     * The quiet window and digest hours of the settings, with the configured default digest hours.
     *
     * @return array{quiet: QuietWindow, digest: DigestSchedule, defaultDigestHours: list<int>}
     */
    private function hoursOf(UserSettingsData $settings): array
    {
        return [
            'quiet' => $settings->quietHours,
            'digest' => $settings->digestHours,
            'defaultDigestHours' => array_values(array_filter(Config::array('delivery.default_digest_hours'), is_int(...))),
        ];
    }
}

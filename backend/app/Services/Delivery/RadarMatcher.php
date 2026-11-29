<?php

namespace App\Services\Delivery;

use App\Enums\Access\AccessGrantState;
use App\Models\AccessGrant;
use App\Models\BlockedAuthor;
use App\Models\HiddenListing;
use App\Models\ListingRef;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarFilterSet;
use App\Models\User;
use App\Services\Listings\Contracts\OverlayData;
use App\Services\Listings\ListingPointer;
use App\Services\Radar\ChatReachability;
use App\Services\Radar\RadarHideRuleService;
use App\Services\Sources\Data\ListingSummary;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Hands one new listing of a filter set to the delivery planner for every user whose active radar holds the set
 * (WP-46; task `KV-BE-108`, `25` §5). `fanOut()` answers how many pairs it planned (a new, reset or upgraded row).
 *
 * 1. A listing HOMI's votes mark as rented (`OverlayData::rentedByVotes()`, its kill switch included) reaches nobody.
 *    Read first, once, outside any transaction: the switch is Pennant's, whose first read stores a row.
 * 2. Its channel, district and author key, once: the summary's source and district, else what `listing_refs` files
 *    for the number; the author key only from `listing_refs` — a summary carries none (DEC-52) — so a listing HOMI
 *    never filed meets no author rule. As `DeliveryEligibility` reads them at the claim.
 * 3. The active radars of the set's hash in chunks of `radar.fanout_chunk` (500) by id, with their users and the
 *    users' settings; a polygon twin (same hash, another area) is left out (`RadarFilterSet::holds()`).
 * 4. Per chunk, one query per rule drops a user: access `blocked` (`access_grants`), the listing hidden
 *    (`hidden_listings`), its author blocked (`blocked_authors`, only with an author key), received already
 *    (`radar_deliveries`); the unreachable chat while `radar.require_chat` is on is read from the loaded users. Then
 *    the radar's hide rules (`RadarHideRuleService::rulesForMany()`, one query): a radar whose rule holds the listing
 *    back gets 1 more on `hidden_count` (one update per chunk, `updated_at` untouched) — counted after the other
 *    rules, as the starter counts (WP-45), so a pair dropped already is not counted as held back.
 * 5. Each remaining pair, by user id, in a transaction of its own: the pair's lock (`DeliveryLedger::lockPair()`, the
 *    lock of a starter claim), the user read again `FOR KEY SHARE` (an erased user is skipped, and his erasure waits
 *    for the plan), the radar read again `FOR SHARE` — still there, active, the user's and this search (a delete or a
 *    pause committed meanwhile is skipped, and one under way waits for the plan, after which `RadarDeleted` and
 *    `RadarSaved` drop its rows), the ledger read again, then `DeliveryPlanner::plan()` at one moment for the whole
 *    fan-out. The locks are taken in one order — pair, user, radar — as an erasure takes user then radars.
 *
 * One pair never stops the others, with two exceptions that are the database's and not the pair's (`isolated()`):
 *
 * - a deadlock or a serialization failure (SQLSTATE `40P01`, `40001`) runs the pair's step once more, and logs nothing
 *   when that one succeeds; a second one stops the fan-out like the next case;
 * - a lost connection or an exhausted resource (SQLSTATE classes `08`, `57P`, `53`, or a PDO exception Laravel's
 *   `LostConnectionDetector` takes for a lost connection, as pdo_pgsql's `HY000` "server closed the connection
 *   unexpectedly") stops the fan-out: one error line with the set key, the listing number, the user and radar ids, the
 *   exception's class and the SQLSTATE, then the exception goes up, so the poll fails with the listing outside its ring
 *   and the next poll fans it out again (every write is on a unique pair, so the pairs planned before the failure plan
 *   nothing twice);
 * - any other exception of a pair — its radar's stored filters that do not read in `RadarFilterSet::holds()`, a
 *   settings row the planner cannot read, a query that fails for a reason of its own — is logged as an error with the
 *   set key, the listing number, the user and radar ids and the exception's class (never its message, which may quote
 *   values), and the fan-out goes on with the next pair; the listing still counts as fanned out, so the poll records
 *   it in the ring and the set never sticks on it (a deterministic failure there never becomes a poison pill that
 *   fails every poll at the same listing).
 *
 * One listing in two sets of one user is one outbox row: the planner's insert ignores the unique pair and upgrades a
 * pending `digest` row when the second radar is `instant`. A replay plans nothing new (every write is on the unique
 * pair) but counts a hide rule again: `hidden_count` is a display count. When the users of the set's active radars
 * (counted once, before the first pair, its polygon twins included) are more than `radar.fanout_warn` (5 000), a warning
 * names the set key, the listing number and the count — ids only (SEC-REQ-047) — so a fan-out that then runs past the
 * poll's timeout is reported all the same.
 */
final readonly class RadarMatcher
{
    /** The SQLSTATEs of a deadlock and of a serialization failure: the pair's step runs once more. */
    private const array RETRIED_STATES = ['40P01', '40001'];

    /** The SQLSTATE classes of a lost connection, an operator intervention and an exhausted resource: the fan-out stops. */
    private const array OUTAGE_CLASSES = ['08', '57P', '53'];

    public function __construct(
        private DeliveryPlanner $planner,
        private RadarHideRuleService $hideRules,
        private ChatReachability $chat,
        private OverlayData $overlay,
        private LostConnectionDetector $lostConnections,
    ) {}

    public function fanOut(RadarFilterSet $set, ListingSummary $listing): int
    {
        if ($this->overlay->rentedByVotes([$listing->number]) !== []) {
            return 0;
        }

        $now = CarbonImmutable::now()->utc();
        $ref = ListingRef::query()->find($listing->number);
        $target = [
            'channel' => $listing->sourceRef->channel ?? $ref?->source_channel,
            'district' => $listing->districtCode ?? $ref?->district_code,
            'author' => $ref?->author_key,
        ];
        $pointer = $listing->sourceRef !== null
            ? new ListingPointer($listing->number, $listing->sourceRef->channel, $listing->sourceRef->postId, $ref !== null)
            : new ListingPointer($listing->number, $ref?->source_channel, $ref?->source_post_id, $ref !== null);
        $users = $set->activeRadars()->distinct()->count('user_id');

        if ($users > Config::integer('radar.fanout_warn')) {
            Log::warning('A radar listing reaches more users than radar.fanout_warn.', ['set' => $set->key, 'listing' => $listing->number, 'users' => $users]);
        }

        $size = max(1, Config::integer('radar.fanout_chunk'));
        $after = '';
        $planned = 0;

        do {
            $chunk = $set->activeRadars()->where('id', '>', $after)->orderBy('id')->limit($size)->with('user.settings')->get();
            $last = $chunk->last();
            $after = $last instanceof Radar ? $last->id : $after;
            $radars = $chunk->filter(fn (Radar $radar): bool => $this->isolated($set, $radar, $listing->number, fn (): bool => $set->holds($radar)))->values();
            $planned += $this->planChunk($set, $radars, $pointer, $target, $now);
        } while ($chunk->count() === $size);

        return $planned;
    }

    /**
     * Drops the users of the chunk by the rules, counts the hide rules and plans the remaining pairs: how many.
     *
     * @param  Collection<int, Radar>  $radars  each holding the set, one per user
     * @param  array{channel: string|null, district: string|null, author: string|null}  $target
     */
    private function planChunk(RadarFilterSet $set, Collection $radars, ListingPointer $pointer, array $target, CarbonImmutable $now): int
    {
        if ($radars->isEmpty()) {
            return 0;
        }

        $excluded = $this->excludedUsers($radars, $pointer->number, $target['author']);
        $rules = $this->hideRules->rulesForMany(array_values(array_map(fn (Radar $radar): string => $radar->id, $radars->all())));
        $held = [];
        $planned = 0;

        foreach ($radars->sortBy('user_id') as $radar) {
            if (isset($excluded[$radar->user_id])) {
                continue;
            }

            if (($rules[$radar->id] ?? null)?->excludes($target['channel'], $target['district'], $target['author'])) {
                $held[] = $radar->id;

                continue;
            }

            if ($this->isolated($set, $radar, $pointer->number, fn (): bool => $this->planPair($set, $radar, $pointer, $now))) {
                $planned++;
            }
        }

        if ($held !== []) {
            Radar::query()->whereKey($held)->toBase()->increment('hidden_count');
        }

        return $planned;
    }

    /**
     * The users of the chunk a rule other than the hide rules drops: one query per rule.
     *
     * @param  Collection<int, Radar>  $radars
     * @return array<int, true> by user id
     */
    private function excludedUsers(Collection $radars, int $number, ?string $authorKey): array
    {
        $userIds = array_values(array_unique(array_map(fn (Radar $radar): int => $radar->user_id, $radars->all())));
        $excluded = [];

        if (Config::boolean('radar.require_chat')) {
            foreach ($radars as $radar) {
                if (! $this->chat->canWrite($radar->user)) {
                    $excluded[$radar->user_id] = true;
                }
            }
        }

        $queries = [
            AccessGrant::query()->whereIn('user_id', $userIds)->where('state', AccessGrantState::Blocked->value),
            HiddenListing::query()->whereIn('user_id', $userIds)->where('listing_number', $number),
            RadarDelivery::query()->whereIn('user_id', $userIds)->where('listing_number', $number),
        ];

        if ($authorKey !== null) {
            $queries[] = BlockedAuthor::query()->whereIn('user_id', $userIds)->where('author_key', $authorKey);
        }

        foreach ($queries as $query) {
            foreach ($query->pluck('user_id') as $userId) {
                $excluded[(int) $userId] = true;
            }
        }

        return $excluded;
    }

    /**
     * The step of one pair, or false when it threw (see the class): a deadlock or a serialization failure runs it once
     * more; a second one, a lost connection (by its SQLSTATE or by Laravel's detection) or an exhausted resource is
     * logged with ids only and thrown on; any other exception is logged with ids only and the fan-out goes on.
     *
     * @param  Closure(): bool  $step
     *
     * @throws Throwable a database failure of the connection, a resource, or a second deadlock
     */
    private function isolated(RadarFilterSet $set, Radar $radar, int $number, Closure $step): bool
    {
        for ($try = 1; ; $try++) {
            try {
                return $step();
            } catch (Throwable $failure) {
                $state = SqlState::of($failure);
                $retried = $state !== null && in_array($state, self::RETRIED_STATES, true);

                if ($retried && $try === 1) {
                    continue;
                }

                $ids = ['set' => $set->key, 'listing' => $number, 'user' => $radar->user_id, 'radar' => $radar->id, 'exception' => $failure::class];

                if ($retried || ($state !== null && self::isOutage($state)) || $this->lostConnection($failure)) {
                    Log::error('A radar fan-out stopped on a database failure; the poll fails and fans the listing out again.', [...$ids, 'sqlstate' => $state]);

                    throw $failure;
                }

                Log::error('A radar pair failed in the fan-out; the other pairs went on.', $ids);

                return false;
            }
        }
    }

    /**
     * Whether the failure is a PDO exception (a `QueryException` too) that Laravel's own detection takes for a lost
     * connection (`LostConnectionDetector`, by its words): pdo_pgsql reports some dropped connections under `HY000`,
     * not under `08`.
     */
    private function lostConnection(Throwable $failure): bool
    {
        return $failure instanceof PDOException && $this->lostConnections->causedByLostConnection($failure);
    }

    /** Whether the SQLSTATE is of a lost connection (`08`) or of an exhausted resource or a shutdown (`57P`, `53`). */
    private static function isOutage(string $state): bool
    {
        foreach (self::OUTAGE_CLASSES as $class) {
            if (str_starts_with($state, $class)) {
                return true;
            }
        }

        return false;
    }

    /** Plans the pair in a transaction of its own, after the reads that close the race (see the class): whether it did. */
    private function planPair(RadarFilterSet $set, Radar $radar, ListingPointer $pointer, CarbonImmutable $now): bool
    {
        $user = $radar->user;

        return DB::transaction(function () use ($set, $radar, $user, $pointer, $now): bool {
            DeliveryLedger::lockPair($user->id, $pointer->number);

            if (User::query()->whereKey($user->id)->lock('for key share')->value('id') === null) {
                return false;
            }

            $fresh = Radar::query()->whereKey($radar->id)->where('active', true)->sharedLock()->first();

            if ($fresh === null || $fresh->user_id !== $user->id || ! $set->holds($fresh)) {
                return false;
            }

            if (RadarDelivery::query()->where('user_id', $user->id)->where('listing_number', $pointer->number)->exists()) {
                return false;
            }

            return $this->planner->plan($user, $fresh, $pointer, $now) !== null;
        });
    }
}

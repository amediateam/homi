<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\DeliveryOrigin;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\Contracts\DeliveredSet;
use App\Services\Listings\ListingPointer;
use App\Services\Owner\PersonalWrites;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The delivered set (WP-46; task `KV-BE-109`, BR-DATA-016): which listings a user has received in the chat from any of
 * his radars, so none is sent twice — across retries, starter lists, instant cards and digests. The scope is the user,
 * not the radar (Q-API-031): a listing matched by two radars of one user is one delivery. Only the radar origins
 * `instant`, `digest` and `starter` claim (`DeliveryOrigin`).
 *
 * - `claim()` is the atomic "send it now": an insert that ignores the unique (`user_id`, `listing_number`), true only
 *   for the caller whose row went in. A retry, a duplicate job or a second radar finds the row and gets false.
 * - A starter claim (origin `starter`, the bot's wizard, WP-54) takes the pair's lock first (`lockPair()`, a
 *   transaction-scoped advisory lock on PostgreSQL), which `RadarMatcher` takes around its read of this set and its
 *   plan of the pair: a poll that meets a starter claim not yet committed waits for it, finds the row and plans
 *   nothing. The outbox's own claim takes no such lock: it holds the outbox row, which a plan of the same pair waits
 *   for, so taking the lock too could deadlock; and its pair is planned already.
 * - `releaseStarter()` removes the `starter` claims a starter list inserted when the list could not be sent (WP-54),
 *   only those without a message. `startStarter()` writes the chat on the claims just before the list is sent, so a
 *   chat without a message is a send whose outcome nobody recorded. `adoptStarter()` hands a run of the same radar's
 *   list the `starter` claim a dead run left before its send, once it is older than that job could live, and
 *   `starterWait()` says how long until then. A claim whose send had begun is never handed on: its listing may be in
 *   the chat (at most once, as the outbox's `sending_at`).
 * - `release()` removes a claim of a radar origin (`instant`, `digest`: the outbox's own) while no message exists for
 *   it (the send failed before any message, or is retried later), so a later claim can deliver. A row with a message
 *   is never released, nor a `starter` row: the outbox releases only what its claim inserted, and a caller that did not
 *   check its own claim won could otherwise remove a starter's claim of the same listing and open a second send. It
 *   takes both radar origins, not the one of the row's present kind: a replan or a quiet hold turns a stale-claimed
 *   `instant` row into `quiet_hold` while its ledger row stays `instant`. Nor a row older than
 *   `delivery.outbox_retention_days`: `radar:prune` forgets the message of such a delivery, and its number must keep
 *   the listing from being sent twice. `releaseOwn()` is the outbox's one exception to that age: the row its own stale
 *   claim inserted, with nothing handed to the sender, is removed whatever its age (never a `starter` row).
 * - `attachMessage()` stores the chat and message of the send on the claim.
 * - `delivered()` answers the subset of the asked numbers the user has received, the `DeliveredSet` of WP-45's starter.
 *
 * Every method reads and writes the given user's rows only (SEC-REQ-014): a row of one user never answers for another.
 * Rows are kept after the listing is gone, so a listing is never sent twice even months later; `radar:prune` nulls the
 * chat and message of a delivery 30 days old (`delivery.outbox_retention_days`), the number stays.
 */
final readonly class DeliveryLedger implements DeliveredSet
{
    /** The width of `radar_deliveries.source_channel`. */
    private const int MAX_CHANNEL = 64;

    public function delivered(User $user, array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }

        $found = [];

        foreach (array_chunk(array_values(array_unique($numbers)), 1000) as $chunk) {
            foreach (RadarDelivery::query()->where('user_id', $user->id)->whereIn('listing_number', $chunk)->pluck('listing_number') as $number) {
                $found[(int) $number] = true;
            }
        }

        return array_values(array_filter($numbers, fn (int $number): bool => isset($found[$number])));
    }

    /**
     * Claims the listing for the user: true when this call inserted the row, false when the user has it already. A
     * channel too long for the column is stored as unknown, and its post with it.
     */
    public function claim(User $user, ListingPointer $listing, ?Radar $radar, DeliveryOrigin $origin): bool
    {
        if ($origin === DeliveryOrigin::Starter) {
            return DB::transaction(function () use ($user, $listing, $radar, $origin): bool {
                self::lockPair($user->id, $listing->number);

                return $this->insert($user, $listing, $radar, $origin);
            });
        }

        return $this->insert($user, $listing, $radar, $origin);
    }

    /**
     * Serialises the planning and the starter claim of one user's listing until the open transaction ends: an
     * advisory transaction lock on PostgreSQL; nothing elsewhere (the SQLite tests run in one process). Called inside a
     * transaction only.
     */
    public static function lockPair(int $userId, int $number): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["delivery:{$userId}:{$number}"]);
        }
    }

    /**
     * Stores the message of the send on the user's claim of the listing; nothing when he has none. A failed write is
     * mapped, and the parameter is hidden from its trace: the job's `failed_jobs` row would keep the chat id otherwise.
     */
    public function attachMessage(User $user, int $number, #[\SensitiveParameter] int $chatId, int $messageId): void
    {
        PersonalWrites::run(fn (): int => RadarDelivery::query()->where('user_id', $user->id)->where('listing_number', $number)
            ->update(['chat_id' => $chatId, 'message_id' => $messageId]));
    }

    /**
     * Removes the user's claim of the listing while no message exists for it, its origin is a radar's (`instant`,
     * `digest`), never a `starter` claim, and it is younger than `delivery.outbox_retention_days`; whether a claim was
     * removed.
     */
    public function release(User $user, int $number): bool
    {
        return RadarDelivery::query()->where('user_id', $user->id)->where('listing_number', $number)->whereNull('message_id')
            ->whereIn('origin', [DeliveryOrigin::Instant->value, DeliveryOrigin::Digest->value])
            ->where('delivered_at', '>=', now()->utc()->subDays(Config::integer('delivery.outbox_retention_days')))->delete() > 0;
    }

    /**
     * Removes the user's `starter` claims of these listings while no message exists for them (WP-54): `SendStarterList`
     * calls it with the numbers its own claims inserted when the list could not be sent, so nothing counts as delivered
     * that never reached the chat. A claim with a message, or of another origin, is never removed. How many were.
     *
     * @param  list<int>  $numbers
     */
    public function releaseStarter(User $user, array $numbers): int
    {
        if ($numbers === []) {
            return 0;
        }

        return RadarDelivery::query()->where('user_id', $user->id)->whereIn('listing_number', $numbers)->whereNull('message_id')
            ->where('origin', DeliveryOrigin::Starter->value)->delete();
    }

    /**
     * Marks the user's `starter` claims of these listings as handed to the sender (WP-54): the chat without a message.
     * `SendStarterList` calls it just before the send; from then on a retry leaves them out (`adoptStarter()`). A failed
     * write is mapped and the chat hidden, as in `attachMessage()`.
     *
     * @param  list<int>  $numbers
     */
    public function startStarter(User $user, array $numbers, #[\SensitiveParameter] int $chatId): void
    {
        PersonalWrites::run(fn (): int => RadarDelivery::query()->where('user_id', $user->id)->whereIn('listing_number', $numbers)
            ->whereNull('message_id')->where('origin', DeliveryOrigin::Starter->value)->update(['chat_id' => $chatId]));
    }

    /**
     * How many seconds until every claim of these listings that a run of the same radar's starter list holds, its send
     * not begun, is older than `$staleSeconds` and so `adoptStarter()` may take it; `null` when none is younger.
     *
     * @param  list<int>  $numbers
     */
    public function starterWait(User $user, array $numbers, Radar $radar, int $staleSeconds): ?int
    {
        if ($numbers === []) {
            return null;
        }

        $now = now()->utc();
        $youngest = RadarDelivery::query()->where('user_id', $user->id)->whereIn('listing_number', $numbers)
            ->whereNull('chat_id')->whereNull('message_id')
            ->where('origin', DeliveryOrigin::Starter->value)->where('first_radar_id', $radar->id)
            ->where('delivered_at', '>', $now->subSeconds($staleSeconds))->orderByDesc('delivered_at')->first();

        return $youngest === null ? null : max(1, $youngest->delivered_at->getTimestamp() + $staleSeconds - $now->getTimestamp());
    }

    /**
     * Takes over the user's `starter` claim of the listing that a run of the same radar's starter list inserted and
     * left before its send — its worker died between the claim and the send — once the claim is older than
     * `$staleSeconds` (the job's timeout: a run still alive never holds a claim that long). One conditional update that
     * renews the claim's time, so of two runs only one takes it over; whether this call did. A claim whose send had
     * begun (`startStarter()`), with a message, of another radar or another origin is never taken.
     */
    public function adoptStarter(User $user, int $number, Radar $radar, int $staleSeconds): bool
    {
        $now = now()->utc();

        return RadarDelivery::query()->where('user_id', $user->id)->where('listing_number', $number)
            ->whereNull('chat_id')->whereNull('message_id')
            ->where('origin', DeliveryOrigin::Starter->value)->where('first_radar_id', $radar->id)
            ->where('delivered_at', '<=', $now->subSeconds($staleSeconds))->update(['delivered_at' => $now]) === 1;
    }

    /**
     * Removes the ledger row that the outbox row's own claim inserted, while that claim is stale and nothing of it was
     * handed to the sender (`claimed_at` set, `sending_at` null): the row of the outbox row's user and listing, of a
     * radar origin, without a message — whatever its age, so a claim left stale longer than
     * `delivery.outbox_retention_days` is settled like any other. A `starter` row is never removed; every other caller
     * goes through `release()` and its age guard. Whether a row was removed.
     */
    public function releaseOwn(RadarOutboxItem $row): bool
    {
        if ($row->claimed_at === null || $row->sending_at !== null) {
            return false;
        }

        return RadarDelivery::query()->where('user_id', $row->user_id)->where('listing_number', $row->listing_number)->whereNull('message_id')
            ->whereIn('origin', [DeliveryOrigin::Instant->value, DeliveryOrigin::Digest->value])->delete() > 0;
    }

    private function insert(User $user, ListingPointer $listing, ?Radar $radar, DeliveryOrigin $origin): bool
    {
        $channel = $listing->channel !== null && mb_strlen($listing->channel) <= self::MAX_CHANNEL ? $listing->channel : null;

        return RadarDelivery::query()->insertOrIgnore([
            'user_id' => $user->id,
            'listing_number' => $listing->number,
            'source_channel' => $channel,
            'source_post_id' => $channel === null ? null : $listing->postId,
            'first_radar_id' => $radar?->id,
            'origin' => $origin->value,
            'chat_id' => null,
            'message_id' => null,
            'delivered_at' => now()->utc(),
        ]) === 1;
    }
}

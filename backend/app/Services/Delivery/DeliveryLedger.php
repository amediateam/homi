<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\DeliveryOrigin;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\User;
use App\Services\Delivery\Contracts\DeliveredSet;
use App\Services\Listings\ListingPointer;

/**
 * The delivered set (WP-46; task `KV-BE-109`, BR-DATA-016): which listings a user has received in the chat from any of
 * his radars, so none is sent twice — across retries, starter lists, instant cards and digests. The scope is the user,
 * not the radar (Q-API-031): a listing matched by two radars of one user is one delivery. Only the radar origins
 * `instant`, `digest` and `starter` claim (`DeliveryOrigin`).
 *
 * - `claim()` is the atomic "send it now": an insert that ignores the unique (`user_id`, `listing_number`), true only
 *   for the caller whose row went in. A retry, a duplicate job or a second radar finds the row and gets false.
 * - `release()` removes a claim while no message exists for it (the send failed before any message, or is retried
 *   later), so a later claim can deliver; a row with a message is never released.
 * - `attachMessage()` stores the chat and message of the send on the claim.
 * - `delivered()` answers the subset of the asked numbers the user has received, the `DeliveredSet` of WP-45's starter.
 *
 * Every method reads and writes the given user's rows only (SEC-REQ-014): a row of one user never answers for another.
 * Rows are kept (numbers only) after the listing is gone, so a listing is never sent twice even months later.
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

    /** Stores the message of the send on the user's claim of the listing; nothing when he has none. */
    public function attachMessage(User $user, int $number, int $chatId, int $messageId): void
    {
        RadarDelivery::query()->where('user_id', $user->id)->where('listing_number', $number)
            ->update(['chat_id' => $chatId, 'message_id' => $messageId]);
    }

    /** Removes the user's claim of the listing while no message exists for it; whether a claim was removed. */
    public function release(User $user, int $number): bool
    {
        return RadarDelivery::query()->where('user_id', $user->id)->where('listing_number', $number)->whereNull('message_id')->delete() > 0;
    }
}

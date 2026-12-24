<?php

namespace App\Services\Telegram;

use App\Models\User;
use App\Models\UserAttribution;
use App\Telegram\DeepLinks\StartPayload;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Stores where a user came to the bot from (WP-52, section 2; BR-BOT-096, BR-BOT-098, SEC-REQ-022): one
 * `user_attributions` row per `/start` with a storable payload — an `Unknown` one with its raw value only. Once the
 * user has `bot.attribution.max_rows` rows the newest one is overwritten, so the first touch is never lost; the count
 * and the write run under a lock of the user's row, so parallel starts cannot pass the cap. Idempotent per ledger row:
 * a retry of the same update answers the row it wrote (`bot:attribution:row:<ledger row>`, an hour). No name, no text
 * beyond the payload; the row of a Meta ad holds `go_<code>` only — `StartPayload::$clickToken` is never written here,
 * so nothing that outlives the click record ties the user to it (WP-63).
 */
final class AttributionRecorder
{
    public function record(User $user, StartPayload $payload, ?string $sourceChannel = null, ?int $sourcePostId = null, ?int $ledgerRowId = null): ?UserAttribution
    {
        if (! $payload->storable) {
            return null;
        }

        $memo = $ledgerRowId === null ? null : 'bot:attribution:row:'.$ledgerRowId;
        $known = $memo === null ? null : Cache::get($memo);
        $row = is_int($known) ? $user->attributions()->whereKey($known)->first() : null;

        if ($row !== null) {
            return $this->attachSource($row, $sourceChannel, $sourcePostId);
        }

        $valid = self::validSource($sourceChannel, $sourcePostId);
        $values = [
            'kind' => $payload->kind,
            'raw_payload' => $payload->raw,
            'source' => $payload->source,
            'tag' => $payload->tag,
            'seo_lang' => $payload->seoLang,
            'seo_slice' => $payload->seoSlice,
            'visit_id' => $payload->visitId,
            'listing_number' => $payload->listingNumber,
            'source_channel' => $valid ? $sourceChannel : null,
            'source_post_id' => $valid ? $sourcePostId : null,
            'touched_at' => now(),
        ];

        $row = DB::transaction(function () use ($user, $values): UserAttribution {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            $max = max(1, Config::integer('bot.attribution.max_rows', 100));

            if ($user->attributions()->count() >= $max) {
                $newest = $user->attributions()->orderByDesc('touched_at')->orderByDesc('id')->firstOrFail();
                $newest->fill($values)->save();

                return $newest;
            }

            return $user->attributions()->create($values);
        });

        if ($memo !== null) {
            Cache::put($memo, $row->id, 3600);
        }

        return $row;
    }

    /**
     * Fills the channel and post of the listing the hand-off resolved (section 3); a row that has them keeps them. Only
     * a channel name (`[A-Za-z0-9_]{1,64}`) with a positive post is stored; anything else the source answers leaves
     * both empty. The write runs in its own transaction (a savepoint inside another), so a failure cannot spoil one.
     */
    public function attachSource(UserAttribution $row, ?string $sourceChannel, ?int $sourcePostId): UserAttribution
    {
        if (self::validSource($sourceChannel, $sourcePostId) && $row->source_channel === null) {
            DB::transaction(fn (): bool => $row->forceFill(['source_channel' => $sourceChannel, 'source_post_id' => $sourcePostId])->save());
        }

        return $row;
    }

    /** A Telegram channel name of at most 64 characters and a positive post id. */
    private static function validSource(?string $channel, ?int $postId): bool
    {
        return $channel !== null && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $channel) === 1 && $postId !== null && $postId > 0;
    }
}

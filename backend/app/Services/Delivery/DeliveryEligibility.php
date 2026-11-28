<?php

namespace App\Services\Delivery;

use App\Enums\Access\AccessGrantState;
use App\Models\AccessGrant;
use App\Models\BlockedAuthor;
use App\Models\HiddenListing;
use App\Models\ListingRef;
use App\Models\Radar;
use App\Models\User;
use App\Services\Listings\Contracts\OverlayData;
use App\Services\Listings\ListingPointer;
use App\Services\Personal\VoteDetectors;
use App\Services\Radar\ChatReachability;
use App\Services\Radar\RadarHideRuleService;
use Illuminate\Support\Facades\Config;

/**
 * Whether a planned delivery may still leave (WP-46; task `KV-BE-109`, `15` §3.6 rows 6–8, fix of LB-API-041): asked
 * by `DatabaseRadarOutbox::claim()` right before a send, so what changed between the match and the send — a hide, a
 * block, a paused radar — is applied to every item not yet claimed. The reason, in this order, or null when the
 * delivery is eligible:
 *
 * | Reason             | Rule                                                                                       |
 * | ------------------ | ------------------------------------------------------------------------------------------ |
 * | `radar_gone`       | the row names no radar, the radar is deleted, or it is not the user's                      |
 * | `radar_paused`     | the radar is switched off                                                                  |
 * | `access_blocked`   | the user's grant is `blocked` (`access_grants`, read fresh; never the cached gate, which could admit a seat) |
 * | `chat_unreachable` | `radar.require_chat` is on and the bot cannot write to the user (`ChatReachability`)        |
 * | `listing_hidden`   | the user hid the listing (`hidden_listings`)                                               |
 * | `author_blocked`   | the user blocked the listing's author (`blocked_authors` against the key of `listing_refs`) |
 * | `hide_rule`        | a hide rule of the radar keeps the listing out (`HideRuleSet::excludes()`)                 |
 * | `listing_rented`   | HOMI's votes mark the listing as rented (`OverlayData::rentedByVotes()`, its kill switch included) |
 * | `listing_gone`     | `listing_refs` marks the listing withdrawn (`gone_at`: legacy answered `404` for it)       |
 * | `listing_merged`   | `listing_refs` marks the listing merged into another (`merged_into`): a duplicate          |
 *
 * The item carries only the listing's number, channel and post, so the district code and the author key come from
 * `listing_refs` (and the channel too when the item has none): a listing HOMI never filed has neither, and only a
 * channel rule can hold it back at the claim. The matcher (stage B) applies the same rules with the listing's summary.
 * The vote-marked rule is not in the claim paragraph of the design but in its acceptance list ("excluded at match and
 * at claim"), which this follows. Every query reads the given user's rows only; nothing is logged (author keys are
 * personal data).
 *
 * The rented rule reads the switch of HOMI's `rented` detector (Pennant), whose first read stores its default row; on
 * PostgreSQL a lost race of that insert would abort the transaction it runs in. `prepare()` reads the switch, and the
 * outbox calls it before its claim transaction, so `check()` inside the transaction only reads (as `VoteDetectors`
 * asks of its callers).
 */
final readonly class DeliveryEligibility
{
    public function __construct(
        private ChatReachability $chat,
        private RadarHideRuleService $hideRules,
        private OverlayData $overlay,
        private VoteDetectors $detectors,
    ) {}

    /** Reads the switches `check()` depends on, outside any transaction, so their first read stores its row there. */
    public function prepare(): void
    {
        $this->detectors->rentedOn();
    }

    /** Why the user's delivery of the listing through the radar may no longer leave, or null when it may. */
    public function check(User $user, ?Radar $radar, ListingPointer $listing): ?string
    {
        if ($radar === null || $radar->user_id !== $user->id) {
            return 'radar_gone';
        }

        if (! $radar->active) {
            return 'radar_paused';
        }

        if (AccessGrant::query()->whereKey($user->id)->where('state', AccessGrantState::Blocked->value)->exists()) {
            return 'access_blocked';
        }

        if (Config::boolean('radar.require_chat') && ! $this->chat->canWrite($user)) {
            return 'chat_unreachable';
        }

        if (HiddenListing::query()->where('user_id', $user->id)->where('listing_number', $listing->number)->exists()) {
            return 'listing_hidden';
        }

        $ref = ListingRef::query()->find($listing->number);

        if ($ref?->gone_at !== null) {
            return 'listing_gone';
        }

        if ($ref?->merged_into !== null) {
            return 'listing_merged';
        }

        if ($ref?->author_key !== null && BlockedAuthor::query()->where('user_id', $user->id)->where('author_key', $ref->author_key)->exists()) {
            return 'author_blocked';
        }

        if ($this->hideRules->rulesFor($radar)->excludes($listing->channel ?? $ref?->source_channel, $ref?->district_code, $ref?->author_key)) {
            return 'hide_rule';
        }

        if ($this->overlay->rentedByVotes([$listing->number]) !== []) {
            return 'listing_rented';
        }

        return null;
    }
}

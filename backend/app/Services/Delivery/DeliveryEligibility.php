<?php

namespace App\Services\Delivery;

use App\Enums\Access\AccessGrantState;
use App\Enums\Radar\HideRuleKind;
use App\Enums\SourceDriver;
use App\Exceptions\ApiException;
use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceNotFound;
use App\Models\AccessGrant;
use App\Models\BlockedAuthor;
use App\Models\HiddenListing;
use App\Models\ListingRef;
use App\Models\Radar;
use App\Models\RadarHideRule;
use App\Models\User;
use App\Services\Listings\Contracts\OverlayData;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\ListingPointer;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Listings\TakedownListingSource;
use App\Services\Personal\VoteDetectors;
use App\Services\Radar\ChatReachability;
use App\Services\Radar\RadarHideRuleService;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Whether a planned delivery may still leave (WP-46; task `KV-BE-109`, `15` §3.6 rows 6–8, fix of LB-API-041): asked by
 * `DatabaseRadarOutbox::claimSend()` right before a send, so what changed between the match and the send — a hide, a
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
 * | `listing_taken_down` | HOMI took the listing down (`listing_marks.taken_down_at` of it or its survivor; WP-57, G11) |
 * | `listing_rented`   | HOMI's votes mark the listing as rented (`OverlayData::rentedByVotes()`, its kill switch included) |
 * | `listing_gone`     | `listing_refs` marks the listing withdrawn (`gone_at`: legacy answered `404` for it)       |
 * |                    | — or, for a native number, it is not in the feed now (WP-86: paused, let, removed, held,   |
 * |                    | withdrawn, purged, or `owner.public` off; `NativeListingSource::isListed()`), asked right  |
 * |                    | after `listing_hidden`                                                                     |
 * | `listing_merged`   | `listing_refs` marks the listing merged into another (`merged_into`): a duplicate          |
 *
 * The item carries only the listing's number, channel and post, so the district code and the author key come from
 * `listing_refs` (and the channel too when the item has none). A listing seconds old usually has no row there yet (the
 * poller files none, and a summary carries no author key, DEC-52), so `fileAuthor()` makes sure of the author before
 * the claim of a user who blocked at least one author, or of a radar with an author hide rule: outside any
 * transaction, it reads the listing's card through the card source (`source.listings.card`) in
 * `SourceContext::system()` — the legacy driver files `listing_refs`, the author key included, on a full card read, and
 * caches the card per number — so `check()` then sees the key. A delivery with neither, a listing filed already, a
 * native listing (WP-86 files its own) and the stub driver cost no read. A
 * filed listing is one a full card read filed, with its author or with none the card knew, or one filed as merged or
 * gone, which `check()` refuses; so a card without an author is read once, not again at every claim of a send that
 * waits for another card (a later card that brings a key is seen only once something reads it again). It answers why
 * the claim may not go on now: `listing_gone` when the card source does not know the listing (the claim fails it as
 * ineligible), `unavailable` when the card could not be read now (contention or an outage: the claim defers the send
 * rather than send it unchecked, never counted), `unreadable` when the card was refused for a reason of its own (a
 * contract error, any other throwable: deferred and counted, the tenth fails the item as `author_unchecked`), else null
 * — also when the read files no author key, which leaves nothing more to check. The matcher (stage B) applies the same
 * rules with the listing's summary, and its author rules still reach only a listing filed before the match: a listing
 * an author hide rule stops here, not there, is not counted in the radar's `hidden_count`.
 * The vote-marked rule is not in the claim paragraph of the design but in its acceptance list ("excluded at match and
 * at claim"), which this follows. Every query reads the given user's rows only; no author key is logged (author keys
 * are personal data).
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
        private SourceManager $sources,
    ) {}

    /** Reads the switches `check()` depends on, outside any transaction, so their first read stores its row there. */
    public function prepare(): void
    {
        $this->detectors->rentedOn();
    }

    /**
     * Makes sure `listing_refs` holds the listing's author key before the claim of a user who blocked an author, or
     * through a radar with an author hide rule (see the class); outside any transaction. Null when the claim may go on;
     * else `listing_gone` (the card source does not know it), `unavailable` (contention or an outage: any
     * `ApiException` but a contract error — `LegacyBusy`, an open breaker, legacy's pause or daily limit) or
     * `unreadable` (a refusal of the card's own: a `LegacyContractError`, which the legacy client logs, or any other
     * throwable — a cache or database failure, a card that does not read — logged here at `error` with the user id,
     * the listing number and the exception's class, never its message).
     */
    public function fileAuthor(User $user, int $number, ?string $radarId): ?string
    {
        if (ListingNumber::isNative($number) || ! $this->asksAuthor($user, $radarId)) {
            return null;
        }

        if (ListingRef::query()->whereKey($number)->exists()) {
            return null;
        }

        $context = SourceContext::system(noWait: true);

        try {
            $card = $this->sources->listings('source.listings.card', $context);

            if ($card->driver !== SourceDriver::Stub) {
                $card->source->details($number, $context);
            }
        } catch (SourceNotFound) {
            return 'listing_gone';
        } catch (LegacyContractError) {
            return 'unreadable';
        } catch (ApiException) {
            return 'unavailable';
        } catch (Throwable $failure) {
            Log::error('A card read of the radar author check failed; the item waits.', ['user' => $user->id, 'listing' => $number, 'exception' => $failure::class]);

            return 'unreadable';
        }

        return null;
    }

    /** Whether a rule about authors stands for the delivery: the user's blocked authors or the radar's hide rules. */
    private function asksAuthor(User $user, ?string $radarId): bool
    {
        return BlockedAuthor::query()->where('user_id', $user->id)->exists()
            || ($radarId !== null && RadarHideRule::query()->where('radar_id', $radarId)->where('kind', HideRuleKind::Author)->exists());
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

        if (ListingNumber::isNative($listing->number) && ! NativeListingSource::isListed($listing->number)) {
            return 'listing_gone';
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

        if (TakedownListingSource::isTakenDown($listing->number)) {
            return 'listing_taken_down';
        }

        if ($this->overlay->rentedByVotes([$listing->number]) !== []) {
            return 'listing_rented';
        }

        return null;
    }
}

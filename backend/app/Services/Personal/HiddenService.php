<?php

namespace App\Services\Personal;

use App\Enums\Personal\HiddenReason;
use App\Models\BlockedAuthor as BlockedAuthorEntry;
use App\Models\HiddenListing;
use App\Models\User;
use App\Services\Listings\ListingPointer;
use App\Services\Listings\ListingRefs;
use App\Services\Sources\SourceContext;
use Illuminate\Support\Facades\DB;

/**
 * The listings a user hid (WP-44; task `KV-BE-040`, BR-API-096): for this user only, undoable. `hide()` is one
 * `insertOrIgnore` on (`user_id`, `listing_number`), so a repeat changes nothing and an existing row keeps its first
 * reason (a manual hide over a report's keeps the report's); `unhide()` deletes the row whatever its reason — the undo
 * after a `fraud` report too (BR-API-104) — and never touches a vote (Q-API-040). `overview()` and `clear()` serve
 * «Скрытое» (task `KV-BE-042`) with the blocked authors. Radar hide rules are WP-45's and are not read or written here.
 */
final readonly class HiddenService
{
    /** The hidden listings `GET /hidden` answers at most, newest first. */
    public const int OVERVIEW_LISTINGS = 200;

    public function __construct(private ListingResolver $resolver, private PersonalListPager $pager, private ListingRefs $refs) {}

    public function hide(User $user, ListingPointer $pointer, HiddenReason $reason = HiddenReason::Manual): void
    {
        $this->record($user, $pointer, $reason);
        $this->resolver->backfill($pointer);
    }

    /**
     * The hidden row alone, for a caller inside a transaction (`VoteService::report()`): the back-fill of an unfiled
     * pointer is the caller's to queue once the transaction commits, since a queued job may run before the commit.
     */
    public function record(User $user, ListingPointer $pointer, HiddenReason $reason): bool
    {
        return HiddenListing::query()->insertOrIgnore([
            'user_id' => $user->id,
            'listing_number' => $pointer->number,
            'source_channel' => $pointer->channel,
            'source_post_id' => $pointer->postId,
            'reason' => $reason->value,
            'created_at' => now(),
        ]) > 0;
    }

    /**
     * Shows a listing again that the user's own report of that reason hid (`DELETE /listings/{number}/reports`), under
     * every number the caller gives — `ListingResolver::numbersOf()`: the number asked, the pointer's, their survivors
     * and the numbers of the user's rows merged into those survivors since; a row of another reason — a manual hide,
     * another report — stays.
     *
     * @param  list<int>  $numbers
     */
    public function unhideReported(User $user, array $numbers, HiddenReason $reason): void
    {
        $user->hiddenListings()->whereIn('listing_number', $numbers)->where('reason', $reason->value)->delete();
    }

    /**
     * Shows the listing again — the number asked, the survivor `listing_refs` files for it and every number of the
     * user's hidden rows merged into that survivor since they were written (`ListingResolver::numbersOf()`), as
     * «Скрытое» shows them under the survivor — without asking the source; a listing that was not hidden changes
     * nothing.
     */
    public function unhide(User $user, int $number): bool
    {
        return $user->hiddenListings()->whereIn('listing_number', $this->resolver->numbersOf($number, null, $user->hiddenListings()->toBase()))->delete() > 0;
    }

    /**
     * «Скрытое»: the hidden listings of every reason, newest first, at most `OVERVIEW_LISTINGS`, as previews in row order
     * (a number the card source leaves out is left out, `PersonalListPager`; a source that cannot give them is
     * `SourceUnavailable`, `503`), and every blocked author, newest first, with the live listings `listing_refs`
     * files under its key (`0` once none is left) — three reads, however long the lists.
     */
    public function overview(User $user, SourceContext $context): HiddenOverview
    {
        $numbers = $user->hiddenListings()->orderByDesc('id')->limit(self::OVERVIEW_LISTINGS)->pluck('listing_number');
        $entries = $user->blockedAuthors()->orderByDesc('created_at')->orderByDesc('id')->get(['id', 'author_key', 'kind', 'label']);
        $counts = $this->refs->liveCountsOfAuthors(array_values($entries->map(fn (BlockedAuthorEntry $entry): string => $entry->author_key)->all()));

        return new HiddenOverview(
            $this->pager->items(array_values(array_map(intval(...), $numbers->all())), $context),
            array_values($entries->map(fn (BlockedAuthorEntry $entry): BlockedAuthor => new BlockedAuthor($entry->id, $entry->kind, $entry->label, $counts[$entry->author_key] ?? 0))->all()),
        );
    }

    /** Clears the caller's hidden listings and blocked authors in one transaction; idempotent. */
    public function clear(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->hiddenListings()->delete();
            $user->blockedAuthors()->delete();
        });
    }
}

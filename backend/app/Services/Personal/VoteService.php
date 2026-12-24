<?php

namespace App\Services\Personal;

use App\Enums\Personal\HiddenReason;
use App\Enums\Personal\ReportDetail;
use App\Enums\Personal\ReportReason;
use App\Events\Personal\VoteThresholdCrossed;
use App\Models\AuthorMark;
use App\Models\ListingMark;
use App\Models\ListingVote;
use App\Models\OwnerListing;
use App\Models\User;
use App\Models\VoteDecision;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\ListingPointer;
use App\Services\Listings\ListingRefs;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * HOMI's report votes (WP-44, "Reports and votes"; task `KV-BE-043`, SEC-REQ-045, DEC-48: legacy never learns of
 * them). One tap never relabels a listing or a person for everybody:
 *
 * - a vote is one row per user, listing and reason (`insertOrIgnore`): a repeat counts once and answers the same, and
 *   a repeat after a withdrawal counts the first row again (its weight and detail kept);
 * - its effect for the voter is at once: `rented` and `fraud` hide the listing for him (a hidden row that keeps its
 *   first reason), `agent` and `wrong_data` hide nothing; a `wrong_data` detail feeds review only;
 * - the effect for everybody needs the weighted sum of distinct voters at the reason's threshold (`config/votes.php`)
 *   and at least `minVoters()` of them for that reason (DEC-112: three for `rented` and `agent`, two for native `fraud`;
 *   never fewer than two): `rented` per listing number marks `listing_marks.rented_at`; `agent` per author key —
 *   one weight per user, his heaviest vote, however many of the author's listings he reported — marks
 *   `author_marks.realtor_marked_at`; on a native number `fraud` per listing number crosses for the operators (WP-84
 *   holds the owner listing; here it is the audit row alone, and the subject's latest `vote_decisions` row says
 *   whether it is crossed). `wrong_data` and `fraud` on a legacy number count for nothing: an
 *   operator reads them with `reports:list`, and every new `fraud` vote is counted in `fraud_reports_total`.
 *
 * Every crossing writes one `vote_decisions` row with its inputs, `marked` or `unmarked`. The recount is serialised
 * per subject: inside the transaction it first inserts the subject's mark row without a time (`insertOrIgnore`) and
 * locks it (`lockForUpdate`), then counts, so two voters at once cannot each count without the other's vote (the
 * default isolation of PostgreSQL), and a subject is marked once. A report locks one mark row, after its own vote and
 * hidden rows; a withdrawal withdraws its votes in ascending number order and then locks each subject that changed
 * once, in ascending order — so two transactions never wait on each other in a cycle.
 *
 * A vote only adds weight, so a report's recount may mark and never unmarks; a withdrawal's recount may unmark and
 * never marks. The kill switches (`VoteDetectors`) are read before the transaction, as Pennant may insert its default
 * row: while a detector is off a report writes no mark — the votes cast meanwhile are counted again by the subject's
 * next report — and `agent_marked` is `false`; a withdrawal that falls below a threshold still removes the mark. The
 * weights are summed in hundredths, never as floats. The author key of a vote is the one `listing_refs` files for the
 * listing when it is cast (the caller of an `agent` report files it first, `ListingResolver::fileAuthor()`), and for a
 * native number the owner listing's `phone_author_key` (WP-84 part B); a vote without one has no author effect until
 * its voter repeats it once the author is filed. The back-fill of the
 * listing's channel and post is queued after the commit.
 */
final readonly class VoteService
{
    /** The distinct voters a mark needs at the least, whatever `votes.min_voters` says for a reason (SEC-REQ-045). */
    public const int MIN_VOTERS = 2;

    /** The largest weight `listing_votes.weight` (decimal 4,2) holds, in hundredths. */
    private const int MAX_WEIGHT = 9999;

    /** The outcome of a decision an operator took: the votes up to it are judged. */
    public const string RELEASED = 'released';

    public function __construct(
        private HiddenService $hidden,
        private ListingResolver $resolver,
        private ListingRefs $refs,
        private VoteDetectors $detectors,
        private BotMetrics $metrics,
    ) {}

    /**
     * Records the user's report of the listing in one transaction and recounts its subject. A detail goes only with
     * `wrong_data` (the request validated it); with another reason it is a programming error, an
     * `InvalidArgumentException` — named here, not as a `@throws` tag, which the OpenAPI export would read as an
     * answer of the calling method.
     */
    public function report(User $user, ListingPointer $pointer, ReportReason $reason, ?ReportDetail $detail = null): ReportOutcome
    {
        if ($detail !== null && $reason !== ReportReason::WrongData) {
            throw new InvalidArgumentException('A report detail goes only with wrong_data.');
        }

        // Only an `agent` vote counts per author. The key of a phone author outlives his erasure in this row, so no other
        // reason stores it: the privacy texts name the realtor marks and the blocks alone.
        $author = $reason === ReportReason::Agent ? $this->authorOf($pointer->number) : null;
        $subject = $this->subjectOf($pointer->number, $reason, $author);
        $detecting = $subject !== null && $this->detecting($reason);
        $hiding = match ($reason) {
            ReportReason::Rented => HiddenReason::ReportRented,
            ReportReason::Fraud => HiddenReason::ReportFraud,
            default => null,
        };

        [$before, $after, $voters, $cents, $cast, $hidden] = DB::transaction(function () use ($user, $pointer, $reason, $detail, $author, $hiding, $subject, $detecting): array {
            $cast = $this->cast($user, $pointer, $reason, $detail, $author);
            $hidden = $hiding !== null && $this->hidden->record($user, $pointer, $hiding);
            $counts = $subject !== null ? $this->recount($subject, $detecting, mark: true) : [false, false, 0, 0];

            return [...$counts, $cast, $hidden];
        });

        if ($cast && $reason === ReportReason::Fraud) {
            $this->metrics->increment('fraud_reports_total');
        }

        $this->afterCommit($pointer, $subject, $before, $after);

        if ($subject !== null && ! $before && $after) {
            VoteThresholdCrossed::dispatch($pointer->number, $reason->value, $voters, $cents / 100);
        }

        $agentMarked = $subject !== null && $subject->isAuthor() && $detecting
            && ($after && (! $before || self::alreadyMarkedCounts()));

        return new ReportOutcome($hiding !== null, $agentMarked, $cast || $hidden);
    }

    /**
     * Withdraws the user's votes for the reason on the listing and recounts each subject that changed, once (the «Уже
     * сдано» undo of `DELETE /listings/{number}/reports`, the bot's undo buttons of WP-53). The votes are looked for
     * under the pointer's number and every alias given — `ListingResolver::numbersOf()`: the number asked, its
     * survivor, and the numbers of the voter's own votes and hidden rows merged into that survivor since, one hop or
     * several — so a vote cast through an alias or before a later merge is withdrawn too, by the number asked or the
     * survivor the lists show, and its own subject is recounted. A vote already withdrawn, or none, changes nothing.
     * The voter's hidden row is the caller's; WP-53's undo and its «Сдано» state must read one number set.
     *
     * @param  list<int>  $aliases
     */
    public function withdraw(User $user, ListingPointer $pointer, ReportReason $reason, array $aliases = []): bool
    {
        $votes = $user->listingVotes()->whereIn('listing_number', array_values(array_unique([$pointer->number, ...$aliases])))
            ->where('reason', $reason->value)->whereNull('withdrawn_at')->orderBy('listing_number')
            ->get(['id', 'listing_number', 'author_key']);

        if ($votes->isEmpty()) {
            return false;
        }

        $detecting = $this->detecting($reason);

        [$moved, $changed] = DB::transaction(function () use ($votes, $reason, $detecting): array {
            $subjects = [];
            $changed = false;

            foreach ($votes as $vote) {
                $withdrawn = ListingVote::query()->whereKey($vote->id)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
                $changed = $changed || $withdrawn > 0;
                $subject = $this->subjectOf($vote->listing_number, $reason, $vote->author_key);

                if ($withdrawn > 0 && $subject !== null) {
                    $subjects[$subject->subject] = $subject;
                }
            }

            usort($subjects, fn (VoteSubject $a, VoteSubject $b): int => [$a->number ?? 0, $a->subject] <=> [$b->number ?? 0, $b->subject]);

            return [array_map(fn (VoteSubject $subject): array => [$subject, ...$this->recount($subject, $detecting, mark: false)], $subjects), $changed];
        });

        foreach ($moved as [$subject, $before, $after]) {
            $this->afterCommit(null, $subject, $before, $after);
        }

        return $changed;
    }

    /**
     * The reasons of the user's live votes on the listing (WP-53: the card's «Сдано» state and, with the DEV-010 flag,
     * the realtor undo), looked for under the pointer's number and every alias given — the same number set
     * `withdraw()` takes (`ListingResolver::numbersOf()`), so the state shown and the undo agree. In the order of
     * `ReportReason`, without repeats.
     *
     * @param  list<int>  $aliases
     * @return list<ReportReason>
     */
    public function activeReasons(User $user, ListingPointer $pointer, array $aliases = []): array
    {
        $stored = $user->listingVotes()->whereIn('listing_number', array_values(array_unique([$pointer->number, ...$aliases])))
            ->whereNull('withdrawn_at')->distinct()->pluck('reason')
            ->map(fn (mixed $reason): ?ReportReason => $reason instanceof ReportReason ? $reason : ReportReason::tryFrom((string) $reason))
            ->all();

        return array_values(array_filter(ReportReason::cases(), fn (ReportReason $reason): bool => in_array($reason, $stored, true)));
    }

    /**
     * Deletes every vote of the user, withdrawn ones too, and recounts each subject a live one counted towards, once,
     * in `withdraw()`'s ascending order (WP-47's erasure, Q-SEC-016): a mark that loses its majority without the user
     * is removed, with its `unmarked` decision; nothing is marked. Runs inside the caller's transaction, which
     * `ErasureService` holds; the realtor keys' cache is forgotten after it commits when an author's mark moved. No
     * Pennant read: a recount downwards does not look at the detectors.
     *
     * @return int the votes deleted
     */
    public function forgetVoter(User $user): int
    {
        $votes = $user->listingVotes()->orderBy('listing_number')->get(['id', 'listing_number', 'reason', 'author_key', 'withdrawn_at']);

        if ($votes->isEmpty()) {
            return 0;
        }

        $deleted = ListingVote::query()->where('user_id', $user->id)->delete();
        $subjects = [];

        foreach ($votes as $vote) {
            $subject = $vote->withdrawn_at === null ? $this->subjectOf($vote->listing_number, $vote->reason, $vote->author_key) : null;

            if ($subject !== null) {
                $subjects[$subject->type.':'.$subject->reason->value.':'.$subject->subject] = $subject;
            }
        }

        usort($subjects, fn (VoteSubject $a, VoteSubject $b): int => [$a->number ?? 0, $a->subject, $a->reason->value] <=> [$b->number ?? 0, $b->subject, $b->reason->value]);
        $authorMoved = false;

        foreach ($subjects as $subject) {
            [$before, $after] = $this->recount($subject, true, mark: false);
            $authorMoved = $authorMoved || ($subject->isAuthor() && $before !== $after);
        }

        if ($authorMoved) {
            DB::afterCommit(fn () => Cache::forget(EloquentOverlayData::REALTOR_KEYS));
        }

        return $deleted;
    }

    /**
     * An operator gave a held native listing back to the feed (`OwnerModeration::release()`): the crossings of its
     * number, `rented` and `fraud`, and the realtor mark of its author (DEC-135) are settled inside the caller's
     * transaction, each with a `released` decision. The marks go, so the listing is in the feed again and its owner is
     * no realtor any more, on every listing with the number, the legacy ones too. The votes the operator judged count no
     * more (`tally()`), so the next vote does not bring a mark back, and new voters can cross again. The author is
     * locked before the listing, in the order of `forgetVoter()`.
     */
    public function settleListing(int $number, ?string $authorKey): void
    {
        $subjects = [
            ...($authorKey === null ? [] : [VoteSubject::author($authorKey)]),
            VoteSubject::listing($number, ReportReason::Rented),
            VoteSubject::listing($number, ReportReason::Fraud),
        ];

        foreach ($subjects as $subject) {
            if (! $this->lockAndRead($subject)) {
                continue;
            }

            [$voters, $cents] = $this->tally($subject);
            $this->write($subject, false);
            $this->decide($subject, $voters, $cents, $this->thresholdCents($subject->reason), self::RELEASED);

            if ($subject->isAuthor()) {
                DB::afterCommit(fn () => Cache::forget(EloquentOverlayData::REALTOR_KEYS));
            }
        }
    }

    /** A voter's weight as `listing_votes.weight` stores it (`"1.25"`), from `config('votes.weights')`. */
    public function weightOf(User $user): string
    {
        return self::decimal($this->weightCents($user));
    }

    /**
     * The distinct voters a mark of the reason needs: `votes.min_voters.{reason}` (DEC-112), or a single
     * `votes.min_voters` for every reason (the shape before DEC-112), never fewer than `MIN_VOTERS`; a value that is
     * missing or no number reads as `MIN_VOTERS`.
     */
    public static function minVoters(ReportReason $reason): int
    {
        $configured = Config::get('votes.min_voters');
        $value = is_array($configured) ? ($configured[$reason->value] ?? null) : $configured;

        return max(self::MIN_VOTERS, is_numeric($value) ? (int) $value : self::MIN_VOTERS);
    }

    /** `votes.agent_marked.already_marked` as the config gives it; a value that is no boolean means the default, on. */
    private static function alreadyMarkedCounts(): bool
    {
        return filter_var(Config::get('votes.agent_marked.already_marked', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * The vote row, or the first one again: a repeat after a withdrawal counts it anew, and a repeat of an `agent` vote
     * stored without an author key — cast before `listing_refs` filed the author — takes the key filed now, so it
     * counts for that author; a stored key is never overwritten.
     */
    private function cast(User $user, ListingPointer $pointer, ReportReason $reason, ?ReportDetail $detail, ?string $author): bool
    {
        $inserted = ListingVote::query()->insertOrIgnore([
            'user_id' => $user->id,
            'listing_number' => $pointer->number,
            'source_channel' => $pointer->channel,
            'source_post_id' => $pointer->postId,
            'author_key' => $author,
            'reason' => $reason->value,
            'detail' => $detail?->value,
            'weight' => $this->weightOf($user),
            'withdrawn_at' => null,
            'created_at' => now(),
        ]);

        if ($inserted > 0) {
            return true;
        }

        $restored = $user->listingVotes()->where('listing_number', $pointer->number)->where('reason', $reason->value)
            ->whereNotNull('withdrawn_at')->update(['withdrawn_at' => null]);

        if ($author !== null) {
            $user->listingVotes()->where('listing_number', $pointer->number)->where('reason', $reason->value)
                ->whereNull('author_key')->update(['author_key' => $author]);
        }

        return $restored > 0;
    }

    /**
     * The author key a vote of the listing counts towards: a native listing's `phone_author_key` (WP-84 part B; WP-80,
     * "Listing items and the card"), else the author of its `listing_refs` row.
     */
    private function authorOf(int $number): ?string
    {
        if (! ListingNumber::isNative($number)) {
            return $this->refs->author($number)?->key;
        }

        $key = OwnerListing::query()->where('number', $number)->value('phone_author_key');

        return is_string($key) ? $key : null;
    }

    /** The subject a vote counts towards, `null` when its reason has no effect for everybody there. */
    private function subjectOf(int $number, ReportReason $reason, ?string $author): ?VoteSubject
    {
        return match (true) {
            $reason === ReportReason::Rented => VoteSubject::listing($number, $reason),
            $reason === ReportReason::Agent && $author !== null => VoteSubject::author($author),
            $reason === ReportReason::Fraud && ListingNumber::isNative($number) => VoteSubject::listing($number, $reason),
            default => null,
        };
    }

    /**
     * Whether the detector of the reason's subject is on; native `fraud` has no detector of its own (its effect is
     * WP-84's hold). Read before a transaction: Pennant may insert the value it resolves.
     */
    private function detecting(ReportReason $reason): bool
    {
        return match ($reason) {
            ReportReason::Rented => $this->detectors->rentedOn(),
            ReportReason::Agent => $this->detectors->realtorOn(),
            default => true,
        };
    }

    /**
     * Locks the subject, counts its live votes and writes the crossing, if any: upwards after a report (`$mark`), while
     * the detector is on; downwards after a withdrawal.
     *
     * @return array{0: bool, 1: bool, 2: int, 3: int} whether the subject was crossed before the recount, and after it;
     *                                                 the distinct voters and the weight sum in hundredths it counted
     */
    private function recount(VoteSubject $subject, bool $detecting, bool $mark): array
    {
        $before = $this->lockAndRead($subject);
        [$voters, $cents] = $this->tally($subject);
        $threshold = $this->thresholdCents($subject->reason);
        $reached = $voters >= self::minVoters($subject->reason) && $cents >= $threshold;

        if ($mark && $reached && ! $before && $detecting) {
            $this->write($subject, true);
            $this->decide($subject, $voters, $cents, $threshold, 'marked');

            return [false, true, $voters, $cents];
        }

        if (! $mark && ! $reached && $before) {
            $this->write($subject, false);
            $this->decide($subject, $voters, $cents, $threshold, 'unmarked');

            return [true, false, $voters, $cents];
        }

        return [$before, $before, $voters, $cents];
    }

    /** Inserts the subject's mark row without a time unless it exists, locks it, and says whether it is crossed. */
    private function lockAndRead(VoteSubject $subject): bool
    {
        if ($subject->isAuthor()) {
            AuthorMark::query()->insertOrIgnore(['author_key' => $subject->authorKey, 'realtor_marked_at' => null, 'source' => null, 'created_at' => now()]);
            $mark = AuthorMark::query()->whereKey($subject->authorKey)->lockForUpdate()->first();

            return $mark?->realtor_marked_at !== null;
        }

        ListingMark::query()->insertOrIgnore(['listing_number' => $subject->number, 'rented_at' => null, 'created_at' => now()]);
        $mark = ListingMark::query()->whereKey($subject->number)->lockForUpdate()->first();

        if ($subject->reason === ReportReason::Rented) {
            return $mark?->rented_at !== null;
        }

        return self::decisionsOf($subject)->orderByDesc('id')->value('outcome') === 'marked';
    }

    /** @return Builder<VoteDecision> */
    private static function decisionsOf(VoteSubject $subject): Builder
    {
        return VoteDecision::query()->where('subject_type', $subject->type)->where('subject', $subject->subject)
            ->where('reason', $subject->reason->value);
    }

    /**
     * The live votes of the subject: how many distinct users, and the sum of their weights in hundredths — per author
     * key one weight per user, his heaviest. The votes an operator judged when he released a listing do not count.
     *
     * @return array{0: int, 1: int}
     */
    private function tally(VoteSubject $subject): array
    {
        $query = ListingVote::query()->where('reason', $subject->reason->value)->whereNull('withdrawn_at');
        $query = $subject->isAuthor() ? $query->where('author_key', $subject->authorKey) : $query->where('listing_number', $subject->number);
        $released = self::decisionsOf($subject)->where('outcome', self::RELEASED)->max('created_at');

        if ($released !== null) {
            $query->where('created_at', '>', $released);
        }

        $rows = $query->groupBy('user_id')->selectRaw('user_id, max(weight) as weight')->toBase()->get();
        $cents = 0;

        foreach ($rows as $row) {
            $weight = $row->weight ?? null;
            $cents += is_numeric($weight) ? (int) round((float) $weight * 100) : 0;
        }

        return [$rows->count(), $cents];
    }

    private function write(VoteSubject $subject, bool $marked): void
    {
        $at = $marked ? now() : null;

        match (true) {
            $subject->isAuthor() => AuthorMark::query()->whereKey($subject->authorKey)->update(['realtor_marked_at' => $at, ...($marked ? ['source' => 'votes'] : [])]),
            $subject->reason === ReportReason::Rented => ListingMark::query()->whereKey($subject->number)->update(['rented_at' => $at]),
            default => null,
        };
    }

    private function decide(VoteSubject $subject, int $voters, int $cents, int $threshold, string $outcome): void
    {
        VoteDecision::query()->create([
            'subject_type' => $subject->type,
            'subject' => $subject->subject,
            'reason' => $subject->reason->value,
            'voters' => $voters,
            'weight_sum' => self::decimal($cents),
            'threshold' => self::decimal($threshold),
            'outcome' => $outcome,
        ]);
    }

    /** After the commit: the back-fill of an unfiled listing, and the realtor keys' cache when an author's mark moved. */
    private function afterCommit(?ListingPointer $pointer, ?VoteSubject $subject, bool $before, bool $after): void
    {
        if ($pointer !== null) {
            $this->resolver->backfill($pointer);
        }

        if ($subject !== null && $subject->isAuthor() && $before !== $after) {
            Cache::forget(EloquentOverlayData::REALTOR_KEYS);
        }
    }

    private function weightCents(User $user): int
    {
        $cents = self::cents('base')
            + ($user->is_premium ? self::cents('premium') : 0)
            + ($user->has_username ? self::cents('username') : 0)
            + ($user->has_photo ? self::cents('photo') : 0);

        return max(0, min($cents, self::cents('max', self::MAX_WEIGHT), self::MAX_WEIGHT));
    }

    /** A weight of `config('votes.weights')` in hundredths; one that is not a number counts `$otherwise`. */
    private static function cents(string $key, int $otherwise = 0): int
    {
        $value = Config::get("votes.weights.{$key}");

        return is_numeric($value) ? (int) round((float) $value * 100) : $otherwise;
    }

    /** The reason's threshold in hundredths; one that is not a positive number is out of reach. */
    private function thresholdCents(ReportReason $reason): int
    {
        $value = Config::get("votes.thresholds.{$reason->value}");
        $cents = is_numeric($value) ? (int) round((float) $value * 100) : 0;

        return $cents > 0 ? $cents : PHP_INT_MAX;
    }

    private static function decimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}

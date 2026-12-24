<?php

namespace App\Services\Privacy;

use App\Enums\Access\AccessGrantState;
use App\Enums\MediaOwnerType;
use App\Enums\Privacy\PostHogDeletionStatus;
use App\Events\Privacy\UserErased;
use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Http\Middleware\CountListingOpens;
use App\Jobs\Privacy\PurgeLateActionRows;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Models\ErasureRequest;
use App\Models\MediaFile;
use App\Models\MediaFileReference;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Delivery\SqlState;
use App\Services\Listings\ContactDisclosure;
use App\Services\Listings\TakedownMarks;
use App\Services\Listings\TranslationService;
use App\Services\Owner\OwnerOriginals;
use App\Services\Personal\VoteService;
use App\Services\Privacy\Contracts\CustomEraser;
use App\Services\Radar\FoundAskPolicy;
use App\Services\Radar\RadarSourceBudget;
use App\Services\Requests\ErasedSeekerLimits;
use App\Services\Requests\RequestLimiter;
use App\Services\Requests\ResponseTime;
use App\Services\Requests\SeekerMarks;
use App\Services\Telegram\BotUserState;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Handlers\FoundPoll;
use App\Telegram\Handlers\Subs\RadarRowMemo;
use App\Telegram\Handlers\UserQueryAnswer;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The one deletion procedure (WP-47; `25` §5, SEC-REQ-039): everything HOMI holds about a user, in one database
 * transaction, then the external effects after the commit. The bot's «Удалить мои данные» (WP-56) calls
 * `erase($user, 'bot')`, `privacy:erase` `erase($user, 'operator')`, and `privacy:replay-erasures` `replay()`.
 *
 * 1. The subject hash (`SubjectKey`, refused outside `local` and `testing` while `ERASURE_SUBJECT_KEY` is unusable) and
 *    the analytics distinct id are read from the model first.
 * 2. One transaction. Its first two locks are the user's outbox rows (`FOR UPDATE`, by id) and then the `users` row
 *    (`FOR UPDATE`): the radar claim (`DatabaseRadarOutbox::claim()`) locks an outbox row, the radar `FOR SHARE`, then
 *    the user (`FOR KEY SHARE`, through the delivery's foreign key); the fan-out (`RadarMatcher::planPair()`) locks the
 *    user `FOR KEY SHARE`, the radar `FOR SHARE`, then inserts an outbox row. Outbox rows before the user lets a claim
 *    that holds its row finish first and makes a claim that comes later find its row gone; the user before the radars
 *    makes a fan-out that comes later find the user gone and one that holds the user finish first. Rarer orders (an
 *    outbox row planned and claimed between the two locks, a report's mark lock, a conflicting outbox key) can still
 *    close a cycle, so the transaction is run again when PostgreSQL aborts it for a deadlock (40P01) or a
 *    serialization failure (40001), at most `erasure.transaction_attempts` (3) times with a short random pause: the
 *    aborted run's locks are gone at once and the other transaction then finishes, so a second cycle needs yet another
 *    writer of the same user, and a third run would only hold the bot's answer longer. Inside a caller's transaction a
 *    failed savepoint cannot be run again on PostgreSQL, so there it runs once and the failure is the caller's.
 *    It locks the owner listings by id and marks the numbered ones for takedown before the registry locks requests
 *    and notices. Then it reads whether the user is blocked (DEC-116), whether his contact requests are blocked and
 *    how many owners marked him within the several-owners warning's window (DEC-125), keeps his requests of the day and
 *    the owners' blocks of him under the hash (`ErasedSeekerLimits`, WP-85; it locks those owners `FOR KEY SHARE`, by
 *    id), reads the radar ids and the cards viewed in the last day (for the cache keys), walks `config('erasure.tables')` in order and upserts the ledger row
 *    `erasure_requests` (no Telegram id: the hash, the source, the times, `blocked_at`, `requests_blocked_at`, the
 *    carried number of marks `seeker_marks` — this erasure's added to an earlier one's, `SeekerMarks::keep()` — the PostHog
 *    status and the distinct ids still to delete, encrypted). A user whose row is gone already (a second erasure) has every table swept again and the ledger left
 *    as it is.
 * 3. After the commit, each step on its own (`afterCommitStep()`: a step that throws is logged as one critical line with
 *    the hash prefix and the step's name only, and the next steps still run): the user's cache keys whose full name can
 *    be built are forgotten (`forgetCache()`), the ledger's copy outside the database is written (`ErasureLedger`;
 *    never by a replay), the media objects no one else holds and the user's raw uploads are deleted (a delete the disk
 *    refuses is one critical line with the disk and the count, never a key), `RequestPostHogPersonDeletion` is queued
 *    (also by a repeated erasure that finds the user gone and the ledger row still `pending`, a job that was never
 *    queued), `PurgeLateActionRows` is queued `erasure.second_pass_seconds` (60) later for the tables without a foreign
 *    key to `users` and once more `media.presign_minutes` + 1 minutes later for a presigned upload still in flight,
 *    `UserErased` is dispatched with the hash, and one log line carries the hash prefix, never an id. The bot's
 *    chat-side state (`BotUserState`, WP-56) is read before the transaction, while the ledger rows still exist, and
 *    forgotten in its own step after `cache`, so an erasure of any source resets the bot for the user.
 *
 * A returning Telegram user is a new user with nothing, except that a block survives the erasure (DEC-116), and so do
 * the block of his contact requests and the number of the owners' marks of the warning's window (DEC-125; neither for
 * a user without a Telegram id, whose hash no first contact can meet), and, until their end dates, his requests of the
 * day and the owners' blocks of him: see `UserResolver`, `SeekerMarks` and `ErasedSeekerLimits`. The last two are not in
 * the ledger's copy outside the database: a replay on a restored database keeps what that database still holds.
 */
final class ErasureService
{
    /** @var list<string> */
    public const array SOURCES = ['bot', 'operator', 'api', 'replay'];

    /**
     * The named route limiters counted per user (`AppServiceProvider::configureRateLimiting()`, keyed by `actorKey()`
     * as `user:<id>`); their buckets are `md5(<name> . <key>)` (`ThrottleRequests`). `owner-publish` appends the route's
     * name and is handled apart. The limiters by client address (`v1-auth`, `v1-public`, `call-page`,
     * `telegram-webhook`) hold no user id, and `intake` counts collectors.
     *
     * @var list<string>
     */
    public const array USER_LIMITERS = [
        'v1-me', 'v1-reads', 'v1-listing', 'v1-contact', 'v1-share', 'v1-lists', 'v1-reports', 'v1-radars', 'v1-media',
        'v1-events', 'uploads', 'owner-writes', 'owner-place', 'owner-demand',
    ];

    /**
     * The named route limiters counted per user whose buckets append a suffix to the actor key: `v1-card-sample` keeps
     * `user:<id>|short` and `user:<id>|daily` (WP-57 G20).
     *
     * @var array<string, list<string>>
     */
    public const array SUFFIXED_USER_LIMITERS = ['v1-card-sample' => ['|short', '|daily']];

    /** The route limiter whose bucket appends the route's name to the actor key. */
    public const string PER_ROUTE_LIMITER = 'owner-publish';

    /** The SQLSTATEs after which the transaction runs again. */
    private const array RETRY_STATES = ['40P01', '40001'];

    public function __construct(private readonly VoteService $votes, private readonly ErasureLedger $ledger) {}

    /**
     * @param  string  $source  `bot` (WP-56), `operator` (`privacy:erase`) or `api`; `replay` belongs to `replay()`
     *
     * @throws ErasureKeyMissing
     * @throws InvalidArgumentException for a source outside `SOURCES`, before anything changes
     */
    public function erase(User $user, string $source): ErasureReceipt
    {
        if (! in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('An erasure names no known source.');
        }

        return $this->run($user, $source, null);
    }

    /**
     * Repeats an erasure of the ledger's copy on a restored database (`privacy:replay-erasures`): source `replay`, the
     * block marks as the copy recorded them, and no new copy. A copy written before DEC-125 gives `null` for the request
     * block and the marks: the restored database's are taken.
     *
     * @throws ErasureKeyMissing
     */
    public function replay(User $user, bool $blockedAtErasure, ?bool $requestsBlockedAtErasure = null, ?int $marks = null): ErasureReceipt
    {
        return $this->run($user, 'replay', $blockedAtErasure, $requestsBlockedAtErasure, $marks);
    }

    /**
     * Puts back the ledger row of an erasure whose subject the restored database does not hold (it signed up after the
     * dump): the row and its marks, so DEC-116 and DEC-125 hold after the restore. A row that exists keeps its values,
     * except that its block mark is set to the entry's (blocked at `$at`, or none), and its request block and carried
     * marks too when the entry has them (a copy written before DEC-125 has `null`: the row's stay). PostHog's deletion
     * of such a subject was asked for by the original erasure, whose queue a restore does not roll back; the row reads
     * `done` without a time.
     *
     * @return bool whether a row was written or changed
     */
    public function restoreLedgerRow(string $subjectHash, bool $blocked, CarbonImmutable $at, ?bool $requestsBlocked = null, ?int $marks = null): bool
    {
        $at = $at->utc();
        $marks = $marks === null ? null : min(SeekerMarks::MAX_CARRIED, max(0, $marks));
        $inserted = ErasureRequest::query()->insertOrIgnore([
            'subject_hash' => $subjectHash,
            'key_id' => SubjectKey::keyId(),
            'source' => 'replay',
            'requested_at' => $at,
            'db_erased_at' => $at,
            'blocked_at' => $blocked ? $at : null,
            'requests_blocked_at' => $requestsBlocked === true ? $at : null,
            'seeker_marks' => $marks === null || $marks === 0 ? null : $marks,
            'posthog_status' => PostHogDeletionStatus::Done->value,
            'posthog_pending' => null,
            'posthog_done_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted > 0) {
            return true;
        }

        $row = ErasureRequest::query()->where('subject_hash', $subjectHash)->firstOrFail();
        $changes = [];

        if (($row->blocked_at !== null) !== $blocked) {
            $changes['blocked_at'] = $blocked ? $at : null;
        }

        if ($requestsBlocked !== null && ($row->requests_blocked_at !== null) !== $requestsBlocked) {
            $changes['requests_blocked_at'] = $requestsBlocked ? $at : null;
        }

        if ($marks !== null && ($row->seeker_marks ?? 0) !== $marks) {
            $changes['seeker_marks'] = $marks === 0 ? null : $marks;
        }

        if ($changes === []) {
            return false;
        }

        $row->forceFill($changes)->save();

        return true;
    }

    /**
     * The later passes (`PurgeLateActionRows`): the rows of an erased user that a write in flight added to the registered
     * tables without a foreign key to `users` — the action log (a deferred `POST /events`), the tokens (a sign-in that
     * read the user before the erasure) and the media references (an upload) — the raw uploads a presigned PUT put
     * after the erasure, and Telescope's `Auth:<id>` tags of the user (when Telescope's tables exist; its entries age out
     * by `telescope:prune`). Nothing while the user exists.
     *
     * @return array<string, int>
     */
    public function sweep(int $userId): array
    {
        if (User::query()->whereKey($userId)->exists()) {
            return [];
        }

        $ghost = (new User)->forceFill(['id' => $userId]);
        $ghost->exists = false;
        $files = [];

        $rows = DB::transaction(fn (): array => [
            'user_action_log' => DB::table('user_action_log')->where('user_id', $userId)->delete(),
            'personal_access_tokens' => $this->deleteTokens($ghost),
            'media_file_references' => $this->deleteReferences($ghost, $files),
        ]);

        $this->deleteObjects($files, null);
        $this->deleteUploads($userId);
        $rows['telescope_entries_tags'] = self::deleteTelescopeTags($userId);

        return $rows;
    }

    /** @throws ErasureKeyMissing */
    private function run(User $user, string $source, ?bool $blockedOverride, ?bool $requestsBlockedOverride = null, ?int $marksOverride = null): ErasureReceipt
    {
        SubjectKey::ensureUsable();
        $hash = SubjectKey::hash($user);
        $userId = (int) $user->getKey();
        $distinctId = $user->analytics_distinct_id !== '' ? $user->analytics_distinct_id : null;
        $now = CarbonImmutable::now();
        $bot = $this->botState($user, substr($hash, 0, 12));

        /** @var array{tables: array<string, int>, existed: bool, blocked: bool, requests_blocked: bool, marks: int, posthog_pending: bool, radars: list<string>, viewed: list<int>, files: list<MediaFile>} $result */
        $result = $this->transaction(fn (): array => $this->eraseRows($user, $hash, $source, $distinctId, $now, $blockedOverride, $requestsBlockedOverride, $marksOverride));

        DB::afterCommit(fn () => $this->afterCommit($user, $userId, $hash, $source, $result, $bot));

        return new ErasureReceipt($hash, $now, $result['tables']);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function transaction(Closure $callback): mixed
    {
        $attempts = DB::transactionLevel() === 0 ? max(1, Config::integer('erasure.transaction_attempts', 3)) : 1;

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (Throwable $failure) {
                $state = SqlState::of($failure);
                if ($attempt >= $attempts || ! in_array($state, self::RETRY_STATES, true)) {
                    throw $failure;
                }

                app(BotMetrics::class)->increment('erasure_transaction_retries_total');
                Log::warning('privacy.erasure_transaction_retry', ['sqlstate' => $state]);
                usleep(random_int(20_000, 80_000) * $attempt);
            }
        }
    }

    /**
     * Step 2 of the class, inside the transaction.
     *
     * @return array{tables: array<string, int>, existed: bool, blocked: bool, requests_blocked: bool, marks: int, posthog_pending: bool, radars: list<string>, viewed: list<int>, files: list<MediaFile>}
     */
    private function eraseRows(User $user, string $hash, string $source, ?string $distinctId, CarbonImmutable $now, ?bool $blockedOverride, ?bool $requestsBlockedOverride, ?int $marksOverride): array
    {
        $userId = (int) $user->getKey();
        DB::table('radar_outbox')->where('user_id', $userId)->orderBy('id')->lockForUpdate()->pluck('id');
        $existed = DB::table('users')->where('id', $userId)->lockForUpdate()->value('id') !== null;
        $numbers = [];
        foreach (OwnerListing::query()->whereBelongsTo($user)->orderBy('id')->lockForUpdate()->get(['number']) as $listing) {
            if ($listing->number !== null) {
                $numbers[] = $listing->number;
            }
        }
        TakedownMarks::mark($numbers);
        $blocked = $blockedOverride ?? DB::table('access_grants')->where('user_id', $userId)->value('state') === AccessGrantState::Blocked->value;
        $telegram = $user->telegram_user_id !== null;
        $requestsBlocked = $requestsBlockedOverride ?? ($telegram && DB::table('request_blocks')->where('user_id', $userId)->exists());
        $liveMarks = $telegram ? SeekerMarks::live($userId, $now) : 0;

        if ($telegram && $existed) {
            ErasedSeekerLimits::keep($user, $hash, $now);
        }

        /** @var list<string> $radars */
        $radars = DB::table('radars')->where('user_id', $userId)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        /** @var list<int> $viewed */
        $viewed = DB::table('listing_views')->where('user_id', $userId)
            ->where('last_viewed_at', '>=', $now->subSeconds(CountListingOpens::WINDOW_SECONDS))
            ->pluck('listing_number')->map(fn (mixed $number): int => (int) $number)->all();
        $files = [];
        $tables = [];

        foreach (self::registry() as $table => $entry) {
            $tables[$table] = $this->eraseTable($user, $table, $entry, $files);
        }

        $marks = 0;

        if ($existed || $blockedOverride !== null) {
            $marks = $this->writeLedgerRow($hash, $source, $now, $blocked, $existed ? $distinctId : null, $requestsBlocked, $liveMarks, $marksOverride);
        }

        $pending = ErasureRequest::query()->where('subject_hash', $hash)->value('posthog_status') === PostHogDeletionStatus::Pending;

        return [
            'tables' => $tables, 'existed' => $existed, 'blocked' => $blocked, 'requests_blocked' => $requestsBlocked, 'marks' => $marks,
            'posthog_pending' => $pending, 'radars' => $radars, 'viewed' => $viewed, 'files' => $files,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<MediaFile>  $files
     */
    private function eraseTable(User $user, string $table, array $entry, array &$files): int
    {
        $userId = (int) $user->getKey();

        return match ($entry['strategy'] ?? null) {
            'delete' => DB::table($table)->where(is_string($entry['column'] ?? null) ? $entry['column'] : 'user_id', $userId)->delete(),
            'recount' => $this->votes->forgetVoter($user),
            'tokens' => $this->deleteTokens($user),
            'references' => $this->deleteReferences($user, $files),
            'custom' => $this->custom($entry)->erase($user),
            'last' => DB::table($table)->where('id', $userId)->delete(),
            default => throw new LogicException("The erasure registry names no known strategy for {$table}."),
        };
    }

    /** @param  array<string, mixed>  $entry */
    private function custom(array $entry): CustomEraser
    {
        $eraser = is_string($entry['callback'] ?? null) ? app($entry['callback']) : null;

        return $eraser instanceof CustomEraser ? $eraser : throw new LogicException('A custom erasure entry names a class that is no CustomEraser.');
    }

    /** The user's Sanctum tokens: its morph type and id, so a collector `Source` with the same id keeps its own. */
    private function deleteTokens(User $user): int
    {
        return DB::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->getKey())->delete();
    }

    /**
     * The user's media references, reference-counted as `MediaController::destroy()` does (WP-00): each file is locked
     * in id order, the user's reference goes, and a file no one else holds goes with its row; its objects are deleted
     * after the commit. A file that stays for its other holders loses its `uploaded_by` through the foreign key.
     *
     * @param  list<MediaFile>  $files  the files whose objects go after the commit
     */
    private function deleteReferences(User $user, array &$files): int
    {
        $ownerType = MediaOwnerType::User->value;
        $ownerId = (string) $user->getKey();
        $fileIds = MediaFileReference::query()->where('owner_type', $ownerType)->where('owner_id', $ownerId)->orderBy('media_file_id')->pluck('media_file_id')->all();
        $deleted = 0;

        foreach ($fileIds as $fileId) {
            $file = MediaFile::query()->whereKey($fileId)->lockForUpdate()->first();
            $deleted += MediaFileReference::query()->where('media_file_id', $fileId)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->delete();

            if ($file !== null && ! $file->isReferenced()) {
                $file->delete();
                $files[] = $file;
            }
        }

        return $deleted;
    }

    /**
     * The ledger row: inserted once per subject, then updated under its lock with this erasure's facts. A new distinct
     * id starts the PostHog deletion again from its first pass. Pending ids that no longer decrypt (`APP_KEY` changed
     * without `APP_PREVIOUS_KEYS`) are dropped with one critical line, the hash prefix only, and never block the erasure.
     * The carried number of marks (DEC-125) is the user's own added to the row's earlier one while that still counts, or
     * the replayed copy's (`$marksOverride`), as `SeekerMarks::keep()` keeps it.
     *
     * @return int the carried number written
     */
    private function writeLedgerRow(string $hash, string $source, CarbonImmutable $now, bool $blocked, ?string $distinctId, bool $requestsBlocked, int $liveMarks, ?int $marksOverride): int
    {
        ErasureRequest::query()->insertOrIgnore([
            'subject_hash' => $hash,
            'key_id' => SubjectKey::keyId(),
            'source' => $source,
            'requested_at' => $now->utc(),
            'db_erased_at' => $now->utc(),
            'posthog_status' => PostHogDeletionStatus::Pending->value,
            'created_at' => $now->utc(),
            'updated_at' => $now->utc(),
        ]);

        $row = ErasureRequest::query()->where('subject_hash', $hash)->lockForUpdate()->firstOrFail();

        try {
            $stored = $row->getAttribute('posthog_pending');
            $pending = is_array($stored) ? array_values(array_filter($stored, is_string(...))) : [];
        } catch (DecryptException) {
            Log::critical('The PostHog ids pending for an erased subject no longer decrypt (APP_KEY changed without APP_PREVIOUS_KEYS); only the new ones are kept.', ['subject' => substr($hash, 0, 12)]);
            $row->setRawAttributes(['posthog_pending' => null] + $row->getAttributes(), true);
            $pending = [];
        }

        if ($distinctId !== null && ! in_array($distinctId, $pending, true)) {
            $pending[] = $distinctId;
        }

        $marks = $marksOverride !== null
            ? min(SeekerMarks::MAX_CARRIED, max(0, $marksOverride))
            : SeekerMarks::keep($liveMarks, $row->seeker_marks, $row->db_erased_at, $now);

        $row->forceFill([
            'key_id' => SubjectKey::keyId(),
            'source' => $source,
            'requested_at' => $now,
            'db_erased_at' => CarbonImmutable::now(),
            'blocked_at' => $blocked ? $now : null,
            'requests_blocked_at' => $requestsBlocked ? $now : null,
            'seeker_marks' => $marks === 0 ? null : $marks,
            ...($distinctId !== null ? ['posthog_status' => PostHogDeletionStatus::Pending, 'posthog_pending' => $pending, 'posthog_first_pass_at' => null, 'posthog_done_at' => null] : []),
        ])->save();

        return $marks;
    }

    /**
     * Step 3 of the class.
     *
     * @param  array{messages: list<int>, numbers: list<int>, sids: list<string>}  $bot  what `botState()` read before the transaction
     * @param  array{tables: array<string, int>, existed: bool, blocked: bool, requests_blocked: bool, marks: int, posthog_pending: bool, radars: list<string>, viewed: list<int>, files: list<MediaFile>}  $result
     */
    private function afterCommit(User $user, int $userId, string $hash, string $source, array $result, array $bot): void
    {
        $prefix = substr($hash, 0, 12);
        $step = fn (string $name, Closure $run) => $this->afterCommitStep($prefix, $name, $run);

        $step('cache', fn () => $this->forgetCache($user, $result['radars'], $result['viewed']));
        $step('bot_state', fn () => BotUserState::forget($userId, $bot));

        if ($source !== 'replay' && $result['existed']) {
            $step('ledger_copy', fn () => $this->ledger->record(ErasureLedger::KIND_USER, $hash, ErasureLedger::MODE_DELETE, $result['blocked'], requestsBlocked: $result['requests_blocked'], marks: $result['marks']));
        }

        $step('media_objects', fn () => $this->deleteObjects($result['files'], $prefix));
        $step('uploads', fn () => $this->deleteUploads($userId, $prefix));

        if ($result['existed'] || $result['posthog_pending']) {
            $step('posthog_deletion', fn () => RequestPostHogPersonDeletion::enqueue($hash));
        }

        $step('second_pass', fn () => PurgeLateActionRows::dispatch($userId)->delay(max(0, Config::integer('erasure.second_pass_seconds', 60))));
        $step('uploads_pass', fn () => PurgeLateActionRows::dispatch($userId)->delay((max(0, Config::integer('media.presign_minutes', 15)) + 1) * 60));
        $step('event', fn () => UserErased::dispatch($hash, $source));

        Log::info('User erased.', ['subject' => $prefix, 'source' => $source, 'rows' => array_sum($result['tables'])]);
    }

    /** One after-commit step: a failure is one critical line with the hash prefix and the step's name, and the next step runs. */
    private function afterCommitStep(string $prefix, string $name, Closure $run): void
    {
        try {
            $run();
        } catch (Throwable) {
            Log::critical('An erasure step failed after the commit.', ['subject' => $prefix, 'step' => $name]);
        }
    }

    /**
     * The bot's state of the user that only the rows tell (`BotUserState::collect()`), read before the transaction —
     * never inside it, where a cache or decryption failure would abort the erasure (on PostgreSQL a failed statement
     * poisons the transaction) and a deadlock retry would read it again. A failure is one critical line with the hash
     * prefix, and the erasure goes on: the keys that need a suffix then expire by themselves within the hour.
     *
     * @return array{messages: list<int>, numbers: list<int>, sids: list<string>}
     */
    private function botState(User $user, string $prefix): array
    {
        try {
            return BotUserState::collect($user);
        } catch (Throwable) {
            Log::critical('The bot state of an erased subject could not be read; its keys with a suffix expire by themselves.', ['subject' => $prefix]);

            return ['messages' => [], 'numbers' => [], 'sids' => []];
        }
    }

    /**
     * The user's cache keys whose full name can be built (`share:<id>:…` cannot: they expire with their prepared
     * message, under an id never reused):
     *
     * - `access:decision:<id>` (`AccessGate::cacheKey()`);
     * - `contact:<id>:<day>` for today and yesterday in Asia/Tashkent, and their locks (`ContactDisclosure::key()`);
     * - `found:asked:<id>` (`FoundAskPolicy::key()`);
     * - `radar:<radar id>:options` of the user's radars (`RadarRelaxOptions::key()`);
     * - `listing-opens:user:<id>` and its `…:<number>` markers of the cards viewed in the last day
     *   (`CountListingOpens`);
     * - the limiter buckets: `auth:user:<id>` (`TelegramSignIn::limitUser()`), `no-access:user:<id>`
     *   (`NoAccessController::countUser()`), `v1-translation:user:<id>` (`TranslationService::limiterKey()`), the named
     *   route limiters of `USER_LIMITERS`, the suffixed buckets of `SUFFIXED_USER_LIMITERS` and `owner-publish` per
     *   route;
     * - `requests:<id>` (`RequestLimiter`) and `requests:response:<id>` (`ResponseTime`, WP-85);
     * - the locks `radar:deliver:<id>` (`DeliverRadarItems`) and `radar:<id>` (`RadarService`, outside PostgreSQL);
     * - the bot's radar screens (WP-55): the poll marks `bot:fp:marks:<id>` and the open poll `bot:fp:open:<id>`
     *   (`FoundPoll`), and `bot:sb:latest:<id>:<radar id>` of the user's radars (`RadarRowMemo`). The shared radar-write
     *   bucket of the bot and the API (`RadarWriteLimit`) is the `v1-radars` bucket of `USER_LIMITERS`;
     * - the bucket of the radars' source calls (`RadarSourceBudget::key()`);
     * - the bot's daily language-model queries (WP-55): the bucket `bot:query:day:<id>` and its notice mark
     *   (`UserQueryAnswer::dailyKey()`, `dailyNoticeKey()`).
     *
     * The rest of the bot's chat-side state — the conversation, the router's limiter buckets, the query claims, the card
     * memos and the wizard's save keys — is `BotUserState::forget()`, a step of its own after this one (WP-56).
     *
     * @param  list<string>  $radars
     * @param  list<int>  $viewed
     */
    private function forgetCache(User $user, array $radars, array $viewed): void
    {
        $id = (int) $user->getKey();
        $today = CarbonImmutable::now();

        Cache::forget('access:decision:'.$id);

        foreach ([$today, $today->subDay()] as $day) {
            $key = ContactDisclosure::key($user, $day);
            Cache::forget($key);
            Cache::lock("{$key}:lock")->forceRelease();
        }

        Cache::forget(FoundAskPolicy::key($user));
        Cache::forget(RequestLimiter::key($user));
        Cache::forget(ResponseTime::key($id));

        foreach ($radars as $radar) {
            Cache::forget("radar:{$radar}:options");
            Cache::forget(RadarRowMemo::latestKey($id, $radar));
        }

        Cache::forget(FoundPoll::marksKey($id));
        Cache::forget(FoundPoll::openKey($id));

        foreach ($viewed as $number) {
            Cache::forget('listing-opens:user:'.$id.':'.$number);
        }

        Cache::forget(UserQueryAnswer::dailyNoticeKey($id));

        foreach (['listing-opens:user:'.$id, 'auth:user:'.$id, 'no-access:user:'.$id, TranslationService::limiterKey($user), UserQueryAnswer::dailyKey($id), RadarSourceBudget::key($id)] as $bucket) {
            RateLimiter::clear($bucket);
        }

        foreach (self::USER_LIMITERS as $limiter) {
            RateLimiter::clear(md5($limiter.'user:'.$id));
        }

        foreach (self::SUFFIXED_USER_LIMITERS as $limiter => $suffixes) {
            foreach ($suffixes as $suffix) {
                RateLimiter::clear(md5($limiter.'user:'.$id.$suffix));
            }
        }

        foreach (self::perRouteLimiterRoutes() as $route) {
            RateLimiter::clear(md5(self::PER_ROUTE_LIMITER.'user:'.$id.'|'.$route));
        }

        Cache::lock('radar:deliver:'.$id)->forceRelease();
        Cache::lock('radar:'.$id)->forceRelease();
    }

    /**
     * The names of the routes under `throttle:owner-publish`.
     *
     * @return list<string>
     */
    public static function perRouteLimiterRoutes(): array
    {
        $names = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getName() !== null && in_array('throttle:'.self::PER_ROUTE_LIMITER, $route->gatherMiddleware(), true)) {
                $names[] = $route->getName();
            }
        }

        return $names;
    }

    /**
     * The objects of the files no one else holds: the original and its derived directory. The disks do not throw, so a
     * delete they refuse is counted per disk and logged as one critical line with the disk and the count (and the hash
     * prefix when known), never a key.
     *
     * @param  list<MediaFile>  $files
     */
    private function deleteObjects(array $files, ?string $prefix): void
    {
        $failed = [];

        $originals = app(OwnerOriginals::class);

        foreach ($files as $file) {
            $failed[$file->disk] = ($failed[$file->disk] ?? 0) + DB::transaction(function () use ($file, $originals): int {
                $originals->lock($file->key);

                if ($file->contentIsRecorded()) {
                    return 0;
                }

                $disk = Storage::disk($file->disk);
                $original = $originals->namedByOwnerPhoto($file->disk, $file->key) || $disk->delete($file->key);

                return ($original ? 0 : 1) + ($disk->deleteDirectory(Config::string('media.paths.derived').'/'.$file->sha256) ? 0 : 1);
            });
        }

        foreach (array_filter($failed) as $disk => $count) {
            Log::critical('An erasure could not delete media objects.', [...($prefix !== null ? ['subject' => $prefix] : []), 'disk' => $disk, 'failed' => $count]);
        }
    }

    /**
     * The user's raw uploads not yet validated (`PresignController::uploadPrefix()`); nothing else ages them out (no
     * `media:prune-tmp` command exists yet). A delete the disk refuses is one critical line with the disk only.
     */
    private function deleteUploads(int $userId, ?string $prefix = null): void
    {
        $disk = Config::string('media.disks.tmp');

        if (! Storage::disk($disk)->deleteDirectory(Config::string('media.paths.uploads').'/'.MediaOwnerType::User->value.'/'.$userId)) {
            Log::critical('An erasure could not delete the raw uploads of its user.', [...($prefix !== null ? ['subject' => $prefix] : []), 'disk' => $disk]);
        }
    }

    /** Telescope's `Auth:<id>` tags of the erased user, when Telescope's tables exist on its connection. */
    private static function deleteTelescopeTags(int $userId): int
    {
        $connection = config('telescope.storage.database.connection');
        $connection = is_string($connection) && $connection !== '' ? $connection : null;

        if (! Schema::connection($connection)->hasTable('telescope_entries_tags')) {
            return 0;
        }

        return DB::connection($connection)->table('telescope_entries_tags')->where('tag', 'Auth:'.$userId)->delete();
    }

    /** @return array<string, array<string, mixed>> */
    private static function registry(): array
    {
        $tables = Config::get('erasure.tables');

        if (! is_array($tables) || ($tables[array_key_last($tables)]['strategy'] ?? null) !== 'last') {
            throw new LogicException('The erasure registry must end with the users row (strategy last).');
        }

        /** @var array<string, array<string, mixed>> $tables */
        return $tables;
    }
}

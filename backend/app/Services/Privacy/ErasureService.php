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
use App\Models\User;
use App\Services\Delivery\SqlState;
use App\Services\Listings\ContactDisclosure;
use App\Services\Listings\TranslationService;
use App\Services\Personal\VoteService;
use App\Services\Privacy\Contracts\CustomEraser;
use App\Services\Radar\FoundAskPolicy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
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
 *    Then it reads whether the user is blocked (DEC-116), the radar ids and the cards viewed in the last day (for the
 *    cache keys), walks `config('erasure.tables')` in order and upserts the ledger row `erasure_requests` (no Telegram
 *    id: the hash, the source, the times, `blocked_at`, the PostHog status and the distinct ids still to delete,
 *    encrypted). A user whose row is gone already (a second erasure) has every table swept again and the ledger left
 *    as it is.
 * 3. After the commit: the user's cache keys whose full name can be built are forgotten (`forgetCache()`), the ledger's
 *    copy outside the database is written (`ErasureLedger`; never by a replay), the media objects no one else holds and
 *    the user's raw uploads are deleted, `RequestPostHogPersonDeletion` is queued, `PurgeLateActionRows` is queued
 *    `erasure.second_pass_seconds` (60) later for the tables without a foreign key to `users`, `UserErased` is
 *    dispatched with the hash, and one log line carries the hash prefix, never an id.
 *
 * A returning Telegram user is a new user with nothing, except that a block survives the erasure (DEC-116): see
 * `UserResolver`.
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

    /** The route limiter whose bucket appends the route's name to the actor key. */
    public const string PER_ROUTE_LIMITER = 'owner-publish';

    /** The SQLSTATEs after which the transaction runs again. */
    private const array RETRY_STATES = ['40P01', '40001'];

    public function __construct(private readonly VoteService $votes, private readonly ErasureLedger $ledger) {}

    /**
     * @param  'bot'|'operator'|'api'  $source
     *
     * @throws ErasureKeyMissing
     */
    public function erase(User $user, string $source): ErasureReceipt
    {
        return $this->run($user, $source, null);
    }

    /**
     * Repeats an erasure of the ledger's copy on a restored database (`privacy:replay-erasures`): source `replay`, the
     * block mark as the copy recorded it, and no new copy.
     *
     * @throws ErasureKeyMissing
     */
    public function replay(User $user, bool $blockedAtErasure): ErasureReceipt
    {
        return $this->run($user, 'replay', $blockedAtErasure);
    }

    /**
     * Puts back the ledger row of an erasure whose subject the restored database does not hold (it signed up after the
     * dump): the row and its block mark, so DEC-116 holds after the restore. A row that exists keeps its values, except
     * that its block mark is set to the entry's (blocked at `$at`, or none). PostHog's deletion of such a subject was
     * asked for by the original erasure, whose queue a restore does not roll back; the row reads `done` without a time.
     *
     * @return bool whether a row was written or changed
     */
    public function restoreLedgerRow(string $subjectHash, bool $blocked, CarbonImmutable $at): bool
    {
        $at = $at->utc();
        $inserted = ErasureRequest::query()->insertOrIgnore([
            'subject_hash' => $subjectHash,
            'source' => 'replay',
            'requested_at' => $at,
            'db_erased_at' => $at,
            'blocked_at' => $blocked ? $at : null,
            'posthog_status' => PostHogDeletionStatus::Done->value,
            'posthog_pending' => null,
            'posthog_done_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted > 0) {
            return true;
        }

        $differs = ErasureRequest::query()->where('subject_hash', $subjectHash)->where(function (Builder $mark) use ($blocked): void {
            if ($blocked) {
                $mark->whereNull('blocked_at');
            } else {
                $mark->whereNotNull('blocked_at');
            }
        });

        return $differs->update(['blocked_at' => $blocked ? $at : null, 'updated_at' => now()]) > 0;
    }

    /**
     * The second pass (`PurgeLateActionRows`): the rows of an erased user that a write in flight added to the registered
     * tables without a foreign key to `users` — the action log (a deferred `POST /events`), the tokens (a sign-in that
     * read the user before the erasure) and the media references (an upload). Nothing while the user exists.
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

        $this->deleteObjects($files);

        return $rows;
    }

    /** @throws ErasureKeyMissing */
    private function run(User $user, string $source, ?bool $blockedOverride): ErasureReceipt
    {
        SubjectKey::ensureUsable();
        $hash = SubjectKey::hash($user);
        $userId = (int) $user->getKey();
        $distinctId = $user->analytics_distinct_id !== '' ? $user->analytics_distinct_id : null;
        $now = CarbonImmutable::now();

        /** @var array{tables: array<string, int>, existed: bool, blocked: bool, radars: list<string>, viewed: list<int>, files: list<MediaFile>} $result */
        $result = $this->transaction(fn (): array => $this->eraseRows($user, $hash, $source, $distinctId, $now, $blockedOverride));

        DB::afterCommit(fn () => $this->afterCommit($user, $userId, $hash, $source, $result));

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
                if ($attempt >= $attempts || ! in_array(SqlState::of($failure), self::RETRY_STATES, true)) {
                    throw $failure;
                }

                usleep(random_int(20_000, 80_000) * $attempt);
            }
        }
    }

    /**
     * Step 2 of the class, inside the transaction.
     *
     * @return array{tables: array<string, int>, existed: bool, blocked: bool, radars: list<string>, viewed: list<int>, files: list<MediaFile>}
     */
    private function eraseRows(User $user, string $hash, string $source, ?string $distinctId, CarbonImmutable $now, ?bool $blockedOverride): array
    {
        $userId = (int) $user->getKey();
        DB::table('radar_outbox')->where('user_id', $userId)->orderBy('id')->lockForUpdate()->pluck('id');
        $existed = DB::table('users')->where('id', $userId)->lockForUpdate()->value('id') !== null;
        $blocked = $blockedOverride ?? DB::table('access_grants')->where('user_id', $userId)->value('state') === AccessGrantState::Blocked->value;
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

        if ($existed || $blockedOverride !== null) {
            $this->writeLedgerRow($hash, $source, $now, $blocked, $existed ? $distinctId : null);
        }

        return ['tables' => $tables, 'existed' => $existed, 'blocked' => $blocked, 'radars' => $radars, 'viewed' => $viewed, 'files' => $files];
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

    /** The ledger row: inserted once per subject, then updated under its lock with this erasure's facts. */
    private function writeLedgerRow(string $hash, string $source, CarbonImmutable $now, bool $blocked, ?string $distinctId): void
    {
        ErasureRequest::query()->insertOrIgnore([
            'subject_hash' => $hash,
            'source' => $source,
            'requested_at' => $now->utc(),
            'db_erased_at' => $now->utc(),
            'posthog_status' => PostHogDeletionStatus::Pending->value,
            'created_at' => $now->utc(),
            'updated_at' => $now->utc(),
        ]);

        $row = ErasureRequest::query()->where('subject_hash', $hash)->lockForUpdate()->firstOrFail();
        $pending = $row->posthog_pending ?? [];

        if ($distinctId !== null && ! in_array($distinctId, $pending, true)) {
            $pending[] = $distinctId;
        }

        $row->forceFill([
            'source' => $source,
            'requested_at' => $now,
            'db_erased_at' => CarbonImmutable::now(),
            'blocked_at' => $blocked ? $now : null,
            ...($distinctId !== null ? ['posthog_status' => PostHogDeletionStatus::Pending, 'posthog_pending' => $pending, 'posthog_done_at' => null] : []),
        ])->save();
    }

    /**
     * Step 3 of the class.
     *
     * @param  array{tables: array<string, int>, existed: bool, blocked: bool, radars: list<string>, viewed: list<int>, files: list<MediaFile>}  $result
     */
    private function afterCommit(User $user, int $userId, string $hash, string $source, array $result): void
    {
        $prefix = substr($hash, 0, 12);

        try {
            $this->forgetCache($user, $result['radars'], $result['viewed']);
        } catch (Throwable $failure) {
            Log::warning('An erasure could not forget every cache key of its user.', ['subject' => $prefix, 'exception' => $failure::class]);
        }

        if ($source !== 'replay' && $result['existed']) {
            $this->ledger->record(ErasureLedger::KIND_USER, $hash, ErasureLedger::MODE_DELETE, $result['blocked']);
        }

        $this->deleteObjects($result['files']);
        $this->deleteUploads($userId, $prefix);

        if ($result['existed']) {
            RequestPostHogPersonDeletion::dispatch($hash);
        }

        PurgeLateActionRows::dispatch($userId)->delay(max(0, Config::integer('erasure.second_pass_seconds', 60)));
        UserErased::dispatch($hash, $source);

        Log::info('User erased.', ['subject' => $prefix, 'source' => $source, 'rows' => array_sum($result['tables'])]);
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
     * - the limiter buckets: `auth:user:<id>` (`TelegramSignIn::limitUser()`), `v1-translation:user:<id>`
     *   (`TranslationService::limiterKey()`), the named route limiters of `USER_LIMITERS` and `owner-publish` per route;
     * - the locks `radar:deliver:<id>` (`DeliverRadarItems`) and `radar:<id>` (`RadarService`, outside PostgreSQL).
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

        foreach ($radars as $radar) {
            Cache::forget("radar:{$radar}:options");
        }

        foreach ($viewed as $number) {
            Cache::forget('listing-opens:user:'.$id.':'.$number);
        }

        foreach (['listing-opens:user:'.$id, 'auth:user:'.$id, TranslationService::limiterKey($user)] as $bucket) {
            RateLimiter::clear($bucket);
        }

        foreach (self::USER_LIMITERS as $limiter) {
            RateLimiter::clear(md5($limiter.'user:'.$id));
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

    /** @param  list<MediaFile>  $files */
    private function deleteObjects(array $files): void
    {
        foreach ($files as $file) {
            if ($file->contentIsRecorded()) {
                continue;
            }

            $disk = Storage::disk($file->disk);
            $disk->delete($file->key);
            $disk->deleteDirectory(Config::string('media.paths.derived').'/'.$file->sha256);
        }
    }

    /** The user's raw uploads not yet validated (`PresignController::uploadPrefix()`), which `media:prune-tmp` would age out. */
    private function deleteUploads(int $userId, string $prefix): void
    {
        try {
            Storage::disk(Config::string('media.disks.tmp'))->deleteDirectory(Config::string('media.paths.uploads').'/'.MediaOwnerType::User->value.'/'.$userId);
        } catch (Throwable $failure) {
            Log::warning('An erasure could not delete the raw uploads of its user.', ['subject' => $prefix, 'exception' => $failure::class]);
        }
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

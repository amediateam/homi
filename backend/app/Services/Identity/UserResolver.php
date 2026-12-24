<?php

namespace App\Services\Identity;

use App\Enums\Access\AccessGrantState;
use App\Enums\Identity\BotChatState;
use App\Exceptions\Identity\NewUserRefused;
use App\Http\Middleware\CountListingOpens;
use App\Models\AccessGrant;
use App\Models\ErasureRequest;
use App\Models\RequestBlock;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Listings\ContactDisclosure;
use App\Services\Owner\OwnerModeration;
use App\Services\Privacy\SubjectKey;
use App\Services\Requests\ErasedSeekerLimits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns a verified Telegram launch into a HOMI user (WP-40). A known user is looked up first, so a returning sign-in
 * runs no INSERT: one that fails on the unique `telegram_user_id` makes PostgreSQL log the Telegram id on the database
 * host (SEC-REQ-047). The first contact creates the user — race-safe through `createOrFirst` on that unique column, so
 * two concurrent first sign-ins make one user (only the loser of such a race still runs the failing INSERT) — with its
 * launch facts and `first_start_param`, and its settings row with the defaults for the launch's language; every later
 * contact updates the flags, the language and `last_seen_at` in one save.
 *
 * `allows_write_to_pm` only raises `bot_chat_state` from `never` to `active`: a launch without it never downgrades the
 * state, and a launch with it never undoes a `blocked` that the bot saw in its own chat-member updates (WP-52), which
 * alone maintain that state; a raise drops the access gate's cached decision (`AccessGate::forget()`), because the
 * gate's `join` reads it. A launch without a language tag keeps the last one known. Nothing of the user's name,
 * username or photo is stored (SEC-REQ-004).
 *
 * `createForTelegramId()` is the one creator of Telegram users (an architecture test forbids writing `telegram_user_id`
 * anywhere else under `app/`; the bot's users of WP-5x come through it too), with the erasure ledger's two checks of a
 * first contact, both by the subject hash of its Telegram id in `erasure_requests` (no Telegram id is stored):
 *
 * - a block survives an erasure (DEC-116, WP-47): a ledger row with `blocked_at` gives the new user a `blocked` access
 *   grant without an admission, written in the transaction that creates the user, so the gate refuses him as any
 *   blocked user until an operator's `access:unblock`;
 * - a block of the contact requests survives an erasure (DEC-125, WP-85): a ledger row with `requests_blocked_at` gives
 *   the new user a `request_blocks` row (reason `CARRIED_REQUEST_BLOCK`, by `erasure`; the old reason is not kept) in
 *   the same transaction, until an operator's `requests:unblock`; the owners' marks the row carries are read by the
 *   several-owners warning itself (`SeekerMarks::carried()`), not copied;
 * - the day's limits survive an erasure (DEC-117): when the erasure (`db_erased_at`) was made earlier in the same
 *   Asia/Tashkent day, the new user's card opens of the day (`CountListingOpens::exhaustUntil()`) and its contact
 *   limits of the day (`ContactDisclosure::exhaustToday()`, soft and hard) count as used up until that day ends; an
 *   erasure of an earlier day changes nothing. The requests he sent that day and the owners who closed their flats to
 *   him are read by the hash at a request (`ErasedSeekerLimits`), not here.
 *
 * Outside `local` and `testing` a first contact is refused while `ERASURE_SUBJECT_KEY` is unusable (`NewUserRefused`,
 * `503 source_unavailable`, with one critical line at most once an hour per process): the ledger could not tell a
 * returning blocked subject. A known user signs in as before. A first contact while the ledger holds rows of another
 * key id logs one critical line: their subjects can no longer be found.
 */
final class UserResolver
{
    /** The reason of a request block an erasure carried over (DEC-125). */
    public const string CARRIED_REQUEST_BLOCK = 'carried over an erasure';

    /** When this process last reported ledger rows of another key (`reportForeignKeyRows()`). */
    private static ?int $foreignKeyLoggedAt = null;

    public function __construct(private readonly SettingsService $settings, private readonly AccessGate $gate) {}

    /**
     * Read-only lookup of a HOMI user by Telegram id without creating a row. When `$lock` is true, takes PostgreSQL
     * `FOR KEY SHARE` so ordinary updates (such as main-bot `last_seen_at`) proceed while erasure waits until commit (Y2).
     */
    public function findByTelegramId(#[\SensitiveParameter] int $id, bool $lock = false): ?User
    {
        $user = User::query()->where('telegram_user_id', $id);

        return ($lock ? $user->lock('for key share') : $user)->first();
    }

    public function fromInitData(TelegramInitData $data): User
    {
        $now = CarbonImmutable::now();

        $user = User::query()->where('telegram_user_id', $data->telegramUserId)->first() ?? $this->createForTelegramId($data->telegramUserId, [
            ...$this->launchFacts($data, $now),
            'language_code' => $data->languageCode,
            'bot_chat_state' => $data->allowsWriteToPm ? BotChatState::Active : BotChatState::Never,
            'first_start_param' => $data->startParam,
        ]);

        if ($user->wasRecentlyCreated) {
            $this->firstContact($user, $data);

            return $user;
        }

        $user->forceFill([
            ...$this->launchFacts($data, $now),
            'language_code' => $data->languageCode ?? $user->language_code,
        ]);

        if ($data->allowsWriteToPm && $user->bot_chat_state === BotChatState::Never) {
            $user->bot_chat_state = BotChatState::Active;
        }

        $user->save();

        if ($user->wasChanged('bot_chat_state')) {
            $this->gate->forget($user);
        }

        return $user;
    }

    /**
     * The actor of a bot update (WP-51): a known user is looked up first, so a returning user's update runs no INSERT,
     * and gets the update's premium and username flags, its language (a missing one keeps the last known) and
     * `last_seen_at` in one save; a first contact is created through `createForTelegramId()` with those values and
     * WP-40's settings defaults for the language. `has_photo` (updates carry no photo flag), `first_start_param` and
     * `bot_chat_state` (both WP-52) are never written here.
     *
     * @throws NewUserRefused outside `local` and `testing` while `ERASURE_SUBJECT_KEY` is unusable
     */
    public function fromBotUpdate(#[\SensitiveParameter] int $telegramUserId, ?string $languageCode, bool $isPremium, bool $hasUsername): User
    {
        $facts = ['is_premium' => $isPremium, 'has_username' => $hasUsername, 'last_seen_at' => CarbonImmutable::now()];
        $user = User::query()->where('telegram_user_id', $telegramUserId)->first()
            ?? $this->createForTelegramId($telegramUserId, [...$facts, 'language_code' => $languageCode]);

        if ($user->wasRecentlyCreated) {
            $this->settings->createDefaults($user, $languageCode);

            return $user;
        }

        $user->forceFill([...$facts, 'language_code' => $languageCode ?? $user->language_code])->save();

        return $user;
    }

    /**
     * The user of a Telegram id, created with the attributes on a first contact — race-safe through `createOrFirst` on the
     * unique `telegram_user_id`, so two concurrent first contacts make one user — blocked at once when its subject was
     * blocked at an erasure (DEC-116), with the day's limits used up when it erased its data earlier that Tashkent day
     * (DEC-117). An existing user is answered as it is. Settings are the caller's (`fromInitData()` creates them).
     *
     * @param  array<string, mixed>  $attributes  the columns of a new user besides its Telegram id
     *
     * @throws NewUserRefused outside `local` and `testing` while `ERASURE_SUBJECT_KEY` is unusable
     */
    public function createForTelegramId(#[\SensitiveParameter] int $telegramUserId, array $attributes = []): User
    {
        $create = fn (): User => User::unguarded(fn (): User => User::query()->createOrFirst(['telegram_user_id' => $telegramUserId], $attributes));
        $hash = SubjectKey::tryHashTelegramId($telegramUserId);

        if ($hash === null) {
            SubjectKey::reportUnusableForNewUsers();

            throw new NewUserRefused;
        }

        self::reportForeignKeyRows();
        $erasure = ErasureRequest::query()->where('subject_hash', $hash)->first(['blocked_at', 'requests_blocked_at', 'db_erased_at']);
        $blocked = $erasure?->blocked_at !== null;
        $requestsBlocked = $erasure?->requests_blocked_at !== null;

        $user = ! $blocked && ! $requestsBlocked ? $create() : DB::transaction(function () use ($create, $blocked, $requestsBlocked): User {
            $user = $create();

            if ($user->wasRecentlyCreated && $blocked) {
                AccessGrant::query()->upsert(
                    [['user_id' => $user->id, 'state' => AccessGrantState::Blocked->value, 'admitted_via' => null]],
                    ['user_id'],
                    ['state'],
                );
            }

            if ($user->wasRecentlyCreated && $requestsBlocked) {
                RequestBlock::query()->insertOrIgnore([
                    'user_id' => $user->id,
                    'reason' => self::CARRIED_REQUEST_BLOCK,
                    'by' => 'erasure',
                    'system_user' => OwnerModeration::systemUser(),
                    'created_at' => now(),
                ]);
            }

            return $user;
        });

        if ($user->wasRecentlyCreated && $erasure !== null && self::erasedToday($erasure->db_erased_at)) {
            self::exhaustToday($user);
        }

        return $user;
    }

    /**
     * DEC-117: the new user's card opens and contacts of the day count as used up. A cache that fails here never fails
     * the sign-in: one warning with the internal id, and the user is let in with whatever was seeded.
     */
    private static function exhaustToday(User $user): void
    {
        try {
            CountListingOpens::exhaustUntil($user, CarbonImmutable::now()->setTimezone(ContactDisclosure::TIMEZONE)->addDay()->startOfDay());
            app(ContactDisclosure::class)->exhaustToday($user);
        } catch (Throwable $failure) {
            Log::warning('The limits of the day could not be seeded for a user who erased his data today (DEC-117).', ['user_id' => $user->id, 'exception' => $failure::class]);
        }
    }

    /** Whether the erasure was made in the current Asia/Tashkent day (DEC-117). */
    private static function erasedToday(CarbonImmutable $erasedAt): bool
    {
        $today = CarbonImmutable::now()->setTimezone(ContactDisclosure::TIMEZONE)->format('Y-m-d');

        return $erasedAt->setTimezone(ContactDisclosure::TIMEZONE)->format('Y-m-d') === $today;
    }

    /** Lets the next first contact report the rows of another key again (tests). */
    public static function forgetForeignKeyLog(): void
    {
        self::$foreignKeyLoggedAt = null;
    }

    /**
     * A critical line while the ledger holds rows of another `ERASURE_SUBJECT_KEY`: their subjects hash differently now,
     * so their block (DEC-116) is not found; and one while limits kept over an erasure are of another key
     * (`ErasedSeekerLimits`). At most once an hour per process, as `SubjectKey::reportUnusableForNewUsers()`, so a
     * stream of new users does not flood the operator's alerts; neither table is read again within that hour.
     */
    private static function reportForeignKeyRows(): void
    {
        $now = CarbonImmutable::now()->getTimestamp();

        if (self::$foreignKeyLoggedAt !== null && $now - self::$foreignKeyLoggedAt < 3600) {
            return;
        }

        $keyId = SubjectKey::keyId();

        if ($keyId === null) {
            return;
        }

        if (ErasureRequest::query()->where('key_id', '!=', $keyId)->exists()) {
            self::$foreignKeyLoggedAt = $now;
            Log::critical('The erasure ledger holds rows of another ERASURE_SUBJECT_KEY: the block that survives an erasure (DEC-116) cannot find their subjects.');
        }

        if (ErasedSeekerLimits::keptUnderAnotherKey($keyId)) {
            self::$foreignKeyLoggedAt = $now;
            Log::critical('Limits kept over an erasure were made with another ERASURE_SUBJECT_KEY: they no longer hold for their seekers.');
        }
    }

    /** @return array{is_premium: bool, has_username: bool, has_photo: bool, last_seen_at: CarbonImmutable} */
    private function launchFacts(TelegramInitData $data, CarbonImmutable $now): array
    {
        return [
            'is_premium' => $data->isPremium,
            'has_username' => $data->hasUsername,
            'has_photo' => $data->hasPhoto,
            'last_seen_at' => $now,
        ];
    }

    /** The first contact creates the user's settings row with the defaults for the launch's language. */
    private function firstContact(User $user, TelegramInitData $data): void
    {
        $this->settings->createDefaults($user, $data->languageCode);
    }
}

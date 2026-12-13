<?php

namespace App\Services\Telegram;

use App\Casts\EncryptedJsonPayload;
use App\Enums\Telegram\ConversationKind;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Conversations\RadarWizard\SaveRadar;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The bot's chat-side state of one user outside the database (WP-56, decision 5 and L6), forgotten by the erasure of
 * WP-47 after its commit (`ErasureService::forgetCache()`, every source: the bot's «Удалить мои данные», `privacy:erase`
 * and the API). `UserErased` carries the subject hash only, so the reset runs inside the erasure, not on the event.
 *
 * `collect()` runs before the erasure's transaction, while the rows exist, and reads what only the rows tell:
 *
 * - the message ids of the chat's updates of the last hour (the ledger keeps a message's id after processing, never its
 *   content): the user's own messages name the query claims `bot:query:<id>:<message>` (`ParseUserQuery`, one hour);
 *   the bot's messages a button was pressed on name, through the delivered-card log, the listings of the card memos;
 * - the listing numbers of those cards: `bot:cd:latest:<id>:<number>:<fv, rt or ag>` (`CardRowMemo`, one hour) and the
 *   album locks `bot:album:<id>:<number>` (`ShowPhotos`);
 * - the session of an open radar wizard — or of the one «Удалить мои данные» replaced, which `PrivacyDeleteCallback`
 *   keeps in the conversation's data as `replaced_sid`: `bot:wz:lock|saved|saving:<id>:<sid>` (`SaveRadar`).
 *
 * `forget()` then drops those and every key whose full name the user id alone builds: the conversation
 * (`bot:conv:<bot>:<id>`, the conversation store), the limiter buckets of `UpdateLimits` (`bot:<id>:all`, `free_text`,
 * `voice`, `interactive` and their `:noticed` marks), the out-of-scope bucket and the radar-soon mark of the router,
 * the hand-off buckets (`ListingHandoff`), the first-radar tip stamp (`SendStarterList`) and the poll lock
 * (`FoundPoll`). WP-55's daily query bucket and its notice, the poll marks and the radar row memos are forgotten by
 * `ErasureService::forgetCache()` itself. A key that needs a suffix no row keeps (the session of a wizard saved and
 * closed before the erasure: `bot:wz:saved:<id>:<sid>`, 30 minutes) holds the internal id only, which is never reused,
 * and expires by itself.
 */
final class BotUserState
{
    /** The card operations with a latest-press memo (`CardRowMemo::superseded()`). */
    public const array CARD_OPS = ['fv', 'rt', 'ag'];

    /** The classes of `UpdateLimits` counted per user. */
    public const array LIMIT_CLASSES = ['all', 'free_text', 'voice', 'interactive'];

    /** Expiry of a running erasure claim. */
    public const int ERASURE_SECONDS = 300;

    /** How far back the chat's ledger is read: the longest life of a key that needs a message id (one hour). */
    private const int WINDOW_SECONDS = 3600;

    /**
     * @return array{messages: list<int>, numbers: list<int>, sids: list<string>}
     */
    public static function collect(User $user): array
    {
        $userId = (int) $user->getKey();
        $own = [];
        $pressed = [];

        if ($user->telegram_user_id !== null) {
            $rows = TelegramUpdate::query()->forUser((int) $user->telegram_user_id)
                ->where('created_at', '>=', now()->subSeconds(self::WINDOW_SECONDS))
                ->get();

            foreach ($rows as $row) {
                $payload = self::payload($row);
                $message = $payload['message'] ?? null;
                $pressedOn = $payload['callback_query']['message']['message_id'] ?? null;

                if (is_array($message) && is_int($message['message_id'] ?? null)) {
                    $own[] = $message['message_id'];
                }

                if (is_int($pressedOn)) {
                    $pressed[] = $pressedOn;
                }
            }
        }

        $numbers = $pressed === [] ? [] : DB::table('bot_listing_messages')->where('user_id', $userId)
            ->whereIn('message_id', array_values(array_unique($pressed)))
            ->distinct()->pluck('listing_number')->map(fn (mixed $number): int => (int) $number)->values()->all();

        $sids = [];
        $conversation = self::store($userId)?->current();

        if ($conversation !== null && in_array($conversation->kind, [ConversationKind::WizardNew, ConversationKind::WizardEdit], true)) {
            $sids[] = $conversation->sid;
        }

        $replaced = $conversation?->data['replaced_sid'] ?? null;

        if ($conversation?->kind === ConversationKind::PrivacyDelete && is_string($replaced) && $replaced !== '') {
            $sids[] = $replaced;
        }

        return ['messages' => array_values(array_unique($own)), 'numbers' => array_values($numbers), 'sids' => $sids];
    }

    /** @param  array{messages: list<int>, numbers: list<int>, sids: list<string>}  $collected */
    public static function forget(int $userId, array $collected): void
    {
        self::store($userId)?->forget();

        foreach (self::LIMIT_CLASSES as $class) {
            RateLimiter::clear("bot:{$userId}:{$class}");
            Cache::forget("bot:{$userId}:{$class}:noticed");
        }

        RateLimiter::clear("bot:{$userId}:out_of_scope");
        Cache::forget("bot:{$userId}:radar_soon");
        RateLimiter::clear('bot:handoff:minute:'.$userId);
        RateLimiter::clear('bot:handoff:day:'.$userId);
        Cache::forget('bot:wz:tip:'.$userId);
        Cache::lock(self::erasureKey($userId))->forceRelease();
        Cache::lock('bot:fp:lock:'.$userId)->forceRelease();

        foreach ($collected['messages'] as $message) {
            Cache::forget("bot:query:{$userId}:{$message}");
        }

        foreach ($collected['numbers'] as $number) {
            foreach (self::CARD_OPS as $op) {
                Cache::forget("bot:cd:latest:{$userId}:{$number}:{$op}");
            }

            Cache::lock("bot:album:{$userId}:{$number}")->forceRelease();
        }

        foreach ($collected['sids'] as $sid) {
            self::forgetWizard($userId, $sid);
        }
    }

    public static function forgetWizard(int $userId, string $sid): void
    {
        Cache::lock(SaveRadar::lockKey($userId, $sid))->forceRelease();
        Cache::forget("bot:wz:saved:{$userId}:{$sid}");
        Cache::forget("bot:wz:saving:{$userId}:{$sid}");
    }

    public static function startErasure(int $userId): ?string
    {
        $lock = Cache::lock(self::erasureKey($userId), self::ERASURE_SECONDS);

        return $lock->get() ? $lock->owner() : null;
    }

    public static function releaseErasure(int $userId, string $token): void
    {
        Cache::restoreLock(self::erasureKey($userId), $token)->release();
    }

    private static function erasureKey(int $userId): string
    {
        return 'bot:privacy:erasing:'.$userId;
    }

    /** The user's conversation store of the configured bot, or null while no bot is configured. */
    private static function store(int $userId): ?ConversationStore
    {
        if (app(TelegramBotIdentity::class)->id() <= 0) {
            return null;
        }

        return ConversationStore::for($userId);
    }

    /** @return array<array-key, mixed> the stored payload, or nothing when it is missing or does not decrypt */
    private static function payload(TelegramUpdate $row): array
    {
        $sealed = $row->getRawOriginal('payload');

        if (! is_string($sealed)) {
            return [];
        }

        try {
            return EncryptedJsonPayload::open($sealed);
        } catch (Throwable) {
            return [];
        }
    }
}

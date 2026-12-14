<?php

namespace App\Telegram\Support;

use App\Enums\Locale;
use App\Enums\Support\ChatState;
use App\Enums\Support\ThreadStatus;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Delivery\SupportSender;
use App\Services\Identity\LocaleResolver;
use App\Services\Identity\UserResolver;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Rendering\BotText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Handles private user messages and membership updates for the support bot. Upserts the thread in a short transaction
 * (locking `users` `FOR KEY SHARE` and verifying the ledger row exists, Y2), then runs every Bot API send outside any
 * transaction.
 */
final readonly class SupportUserFlow
{
    /** Message kinds relayed to operators; all other kinds receive `support.unsupported`. */
    private const array RELAYABLE = ['text', 'photo', 'document', 'voice', 'video'];

    /** Keeps per-update idempotency decisions across retries within the job's retry window. */
    private const int UPDATE_TTL = 3600;

    /** Cooldown between repeated `support.blocked` notices to a blocked thread. */
    private const int BLOCKED_NOTICE_TTL = 86_400;

    /** Hourly rate-limit window and cooldown for `support.too_many`. */
    private const int RATE_LIMIT_TTL = 3600;

    public function __construct(
        private SupportSender $sender,
        private SupportRelayService $relays,
        private UserResolver $users,
        private BotEvents $events,
    ) {}

    public function handle(SupportUpdate $incoming): void
    {
        $intake = $this->intakeThread($incoming);

        if ($intake === null) {
            return;
        }

        ['thread' => $thread, 'locale' => $locale, 'opened' => $opened, 'blocked' => $blocked] = $intake;

        if ($opened) {
            $this->recordEvent($thread->user_id, $incoming->row, 'bot_support_opened', $incoming->kind);
        }

        if ($blocked) {
            $this->limitedNotice($thread, $incoming->row, 'blocked', $locale->value, self::BLOCKED_NOTICE_TTL);

            return;
        }

        $allowed = Cache::remember(
            "support:admitted:{$incoming->row->id}",
            self::UPDATE_TTL,
            static fn (): bool => RateLimiter::hit("support:limit:{$thread->id}", self::RATE_LIMIT_TTL) <= Config::integer('telegram.support.limits.user_messages_per_hour'),
        );

        if (! $allowed) {
            $this->limitedNotice($thread, $incoming->row, 'too_many', $locale->value, self::RATE_LIMIT_TTL);

            return;
        }

        if ($incoming->command === 'start') {
            $listingNumber = $incoming->argument !== null ? (int) substr($incoming->argument, 2) : null;
            SupportThread::query()
                ->whereKey($thread->id)
                ->where('status', '!=', ThreadStatus::Blocked->value)
                ->update(['listing_number' => $listingNumber]);

            $this->say($incoming->row, $incoming->chatId, 'welcome', $locale->value);

            return;
        }

        if (! in_array($incoming->kind, self::RELAYABLE, true)) {
            $this->say($incoming->row, $incoming->chatId, 'unsupported', $locale->value);

            return;
        }

        $receiptKey = "support:gap:receipt:{$thread->id}";
        $receiptDue = $this->receiptDue($thread, $incoming->row, $receiptKey);
        $outcome = $this->relays->fanOut($thread, $incoming);

        if ($outcome->erased) {
            return;
        }

        if ($outcome->delivered) {
            $this->recordEvent($thread->user_id, $incoming->row, 'bot_support_message', $incoming->kind);
        }

        if ($outcome->deferred !== null) {
            throw $outcome->deferred;
        }

        if (! $outcome->delivered) {
            if ($outcome->badRequestOnly) {
                if (Cache::add("support:copy_refused:{$incoming->row->id}", true, self::UPDATE_TTL)) {
                    Log::info('support.copy_refused', ['thread_id' => $thread->id]);
                }

                return;
            }

            if ($outcome->noOperator && Cache::add("support:no_operator:{$incoming->row->id}", true, self::UPDATE_TTL)) {
                Log::error('support.no_operator', ['thread_id' => $thread->id]);
            }

            $this->say($incoming->row, $incoming->chatId, 'unavailable', $locale->value);

            return;
        }

        if ($receiptDue) {
            $this->say($incoming->row, $incoming->chatId, 'received', $locale->value);
            Cache::put($receiptKey, true, Config::integer('telegram.support.receipt_gap_hours') * 3600);
        }
    }

    public function membership(SupportUpdate $incoming): void
    {
        $state = match ($incoming->memberStatus) {
            'kicked', 'left' => ChatState::Blocked,
            'member' => ChatState::Active,
            default => null,
        };

        if ($state === null) {
            return;
        }

        DB::transaction(static function () use ($incoming, $state): void {
            $thread = SupportThread::query()->where('telegram_chat_id', $incoming->chatId)->lockForUpdate()->first();

            if ($thread !== null && $thread->locale !== null && TelegramUpdate::query()->whereKey($incoming->row->id)->lockForUpdate()->exists()) {
                $thread->chat_state = $state;
                $thread->save();
            }
        });
    }

    public function failed(SupportUpdate $incoming): void
    {
        $locale = (SupportThread::query()->where('telegram_chat_id', $incoming->chatId)->first()->locale
            ?? self::locale($this->users->findByTelegramId($incoming->chatId), $incoming->languageCode))->value;

        $this->say($incoming->row, $incoming->chatId, 'error', $locale);
    }

    /**
     * Short intake transaction (Y2): locks `users` `FOR KEY SHARE`, locks the existing thread and the ledger row so an
     * erasure that already committed recreates no thread, upserts/updates the thread and commits before any Bot API
     * call runs.
     *
     * @return array{thread: SupportThread, locale: Locale, opened: bool, blocked: bool}|null
     */
    private function intakeThread(SupportUpdate $incoming): ?array
    {
        return DB::transaction(function () use ($incoming): ?array {
            $user = $this->users->findByTelegramId($incoming->chatId, lock: true);
            $thread = SupportThread::query()->where('telegram_chat_id', $incoming->chatId)->lockForUpdate()->first();

            if (! TelegramUpdate::query()->whereKey($incoming->row->id)->lockForUpdate()->exists()) {
                return null;
            }

            $locale = self::locale($user, $incoming->languageCode);
            $opened = false;

            if ($thread === null) {
                $created = SupportThread::query()->insertOrIgnore([
                    'telegram_chat_id' => $incoming->chatId,
                    'user_id' => $user?->id,
                    'locale' => $locale->value,
                    'status' => ThreadStatus::Open->value,
                    'chat_state' => ChatState::Active->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $thread = SupportThread::query()->where('telegram_chat_id', $incoming->chatId)->lockForUpdate()->firstOrFail();
                $opened = $created === 1;
            }

            $blocked = $thread->status === ThreadStatus::Blocked;

            if ($blocked && $thread->locale === null) {
                $thread->timestamps = false;
                $thread->blocked_at = now();
            } else {
                $thread->last_user_message_at = now();
                $thread->chat_state = ChatState::Active;

                if (! $blocked) {
                    $thread->user_id = $user?->id;
                    $thread->locale = $locale;
                    $thread->status = ThreadStatus::Open;
                }
            }

            $thread->save();

            return ['thread' => $thread, 'locale' => $locale, 'opened' => $opened, 'blocked' => $blocked];
        });
    }

    /**
     * Receipt is due when no relayed user message (`purpose = 'message'`) exists within `receipt_gap_hours` (Y9), so a
     * prior `/start l_<n>` never suppresses the receipt for the first question.
     */
    private function receiptDue(SupportThread $thread, TelegramUpdate $row, string $receiptKey): bool
    {
        return Cache::remember("support:receipt_due:{$row->id}", self::UPDATE_TTL, static function () use ($thread, $row, $receiptKey): bool {
            if (Cache::has($receiptKey)) {
                return false;
            }

            $since = now()->subHours(Config::integer('telegram.support.receipt_gap_hours'));

            return ! SupportRelay::query()
                ->where('thread_id', $thread->id)
                ->where('purpose', 'message')
                ->where('created_at', '>', $since)
                ->where(static fn (Builder $query): Builder => $query
                    ->whereNull('source_update_id')
                    ->orWhere('source_update_id', '!=', $row->id))
                ->exists();
        });
    }

    private function limitedNotice(SupportThread $thread, TelegramUpdate $row, string $key, string $locale, int $seconds): void
    {
        $cooldown = "support:gap:{$key}:{$thread->id}";

        if (! Cache::has($cooldown)) {
            $this->say($row, $thread->telegram_chat_id, $key, $locale);
            Cache::put($cooldown, true, $seconds);
        }
    }

    /** @param  array<string, int|string>  $params */
    private function say(TelegramUpdate $row, #[\SensitiveParameter] int $chat, string $key, string $locale, array $params = []): void
    {
        try {
            $this->sender->message("{$row->id}:{$key}", $chat, BotText::get('support.'.$key, $params, $locale));
        } catch (ChatUnreachable) {
            SupportThread::query()
                ->where('telegram_chat_id', $chat)
                ->whereNotNull('chat_state')
                ->update(['chat_state' => ChatState::Blocked->value]);
        } catch (BadRequest) {
            // Definite client refusal on a status notice; nothing to retry.
        }
    }

    private function recordEvent(?int $userId, TelegramUpdate $row, string $name, string $kind): void
    {
        if ($userId === null || ! Cache::add("support:event:{$row->id}:{$name}", true, self::UPDATE_TTL)) {
            return;
        }

        $user = User::query()->find($userId);

        if ($user !== null) {
            $label = in_array($kind, ['text', 'photo', 'document', 'voice'], true) ? $kind : 'other';
            $this->events->scope($user, fn () => $this->events->add($user, $name, ['kind' => $label]));
        }
    }

    private static function locale(?User $user, ?string $language): Locale
    {
        if ($user === null) {
            return LocaleResolver::fromLanguageCode($language);
        }

        return $user->settings()->first()->locale ?? LocaleResolver::fromLanguageCode($user->language_code);
    }
}

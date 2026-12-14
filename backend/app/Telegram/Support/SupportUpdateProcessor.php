<?php

namespace App\Telegram\Support;

use App\Enums\Locale;
use App\Enums\Support\ChatState;
use App\Enums\Support\ThreadStatus;
use App\Exceptions\Delivery\SendDeferred;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Delivery\SupportSender;
use App\Services\Identity\LocaleResolver;
use App\Services\Identity\UserResolver;
use App\Services\Owner\PersonalWrites;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class SupportUpdateProcessor implements UpdateProcessor
{
    private const array RELAYABLE = ['text', 'photo', 'document', 'voice', 'video'];

    private const int UPDATE_TTL = 3600;

    public function __construct(
        private readonly SupportSender $sender,
        private readonly SupportOperators $operators,
        private readonly SupportRelayService $relays,
        private readonly UserResolver $users,
        private readonly BotEvents $events,
    ) {}

    public function process(#[\SensitiveParameter] array $update, TelegramUpdate $row): void
    {
        $this->sender->withinBudget(fn () => $this->handle($update, $row));
    }

    /** @param array<array-key, mixed> $update */
    private function handle(#[\SensitiveParameter] array $update, TelegramUpdate $row): void
    {
        $data = self::metadata($update);
        $chat = $data['chat']['id'] ?? null;
        $type = $data['chat']['type'] ?? null;

        if ($type === null || $chat === null || $chat === 0) {
            return;
        }

        if ($type !== 'private') {
            $this->sender->leave("{$row->id}:leave", $chat);

            return;
        }

        if ($chat < 1) {
            return;
        }

        $operator = in_array($chat, SupportOperators::configured(), true);
        $language = $data['from']['language_code'] ?? null;

        PersonalWrites::run(function () use ($data, $row, $chat, $operator, $language): void {
            if ($row->update_type === 'my_chat_member') {
                $this->membership($row, $chat, $operator, $data['new_chat_member']['status'] ?? null);

                return;
            }

            $id = $data['message_id'] ?? null;

            if ($id === null) {
                return;
            }

            $command = $data['command'] ?? null;
            $kind = $data['kind'] ?? 'other';
            if ($operator) {
                $this->operator($row, $chat, $id, $kind, $command, $data['reply_to_message']['message_id'] ?? null, $data['argument'] ?? null);

                return;
            }

            $this->withThreadLock(function () use ($row, $chat, $id, $kind, $command, $language, $data): void {
                $user = $this->users->findByTelegramId($chat, lock: true);

                if (! TelegramUpdate::query()->whereKey($row->id)->exists()) {
                    return;
                }

                $locale = self::locale($user, $language);
                $thread = SupportThread::query()->where('telegram_chat_id', $chat)->lockForUpdate()->first();

                if ($thread === null) {
                    $created = SupportThread::query()->insertOrIgnore([
                        'telegram_chat_id' => $chat, 'user_id' => $user?->id, 'locale' => $locale->value,
                        'status' => ThreadStatus::Open->value, 'chat_state' => ChatState::Active->value,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $thread = SupportThread::query()->where('telegram_chat_id', $chat)->lockForUpdate()->firstOrFail();

                    if ($created === 1) {
                        $this->event($thread, $row, 'bot_support_opened', $kind);
                    }
                }

                $this->userMessage($thread, $row, $id, $kind, $command, $data['argument'] ?? null, $locale, $user);
            });
        });
    }

    public function failed(#[\SensitiveParameter] array $update, TelegramUpdate $row, #[\SensitiveParameter] Throwable $e): void
    {
        $data = self::metadata($update);
        $chat = $data['chat']['id'] ?? null;

        if ($chat === null || $chat < 1 || ($data['chat']['type'] ?? null) !== 'private') {
            return;
        }

        try {
            $locale = in_array($chat, SupportOperators::configured(), true)
                ? SupportRelayService::operatorLocale()
                : (SupportThread::query()->where('telegram_chat_id', $chat)->first()->locale
                    ?? self::locale($this->users->findByTelegramId($chat), $data['from']['language_code'] ?? null))->value;

            $this->say($row, $chat, 'error', $locale);
        } catch (Throwable $failure) {
            Log::warning('support.failed_reply', ['exception_class' => $failure::class]);
        }
    }

    private function userMessage(SupportThread $thread, TelegramUpdate $row, int $message, string $kind, ?string $command, ?string $argument, Locale $locale, ?User $user): void
    {
        $chat = $thread->telegram_chat_id;
        $blocked = $thread->status === ThreadStatus::Blocked;
        $receiptKey = "support:gap:receipt:{$thread->id}";
        $receiptDue = Cache::remember("support:receipt_due:{$row->id}", self::UPDATE_TTL, static fn (): bool => ! Cache::has($receiptKey) && ($thread->last_user_message_at === null
                || $thread->last_user_message_at->lte(now()->subHours(Config::integer('telegram.support.receipt_gap_hours')))));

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

        if ($blocked) {
            $this->limitedNotice($thread, $row, 'blocked', $locale->value, 86400);

            return;
        }

        $allowed = Cache::remember("support:admitted:{$row->id}", self::UPDATE_TTL, static fn (): bool => RateLimiter::hit("support:limit:{$thread->id}", 3600) <= Config::integer('telegram.support.limits.user_messages_per_hour'));

        if (! $allowed) {
            $this->limitedNotice($thread, $row, 'too_many', $locale->value, 3600);

            return;
        }

        if ($command === 'start') {
            if ($argument !== null) {
                $thread->listing_number = (int) substr($argument, 2);
                $thread->save();
            }

            $this->say($row, $chat, 'welcome', $locale->value);

            return;
        }

        if (! in_array($kind, self::RELAYABLE, true)) {
            $this->say($row, $chat, 'unsupported', $locale->value);

            return;
        }

        $outcome = $this->relays->fanOut($thread, $row, $chat, $message);

        if ($outcome['delivered']) {
            $this->event($thread, $row, 'bot_support_message', $kind);
        }

        if ($outcome['deferred'] !== null) {
            throw $outcome['deferred'];
        }

        if (! $outcome['delivered']) {
            if (Cache::add("support:no_operator:{$row->id}", true, self::UPDATE_TTL)) {
                Log::error('support.no_operator', ['thread_id' => $thread->id]);
            }

            $this->say($row, $chat, 'unavailable', $locale->value);

            return;
        }

        if ($receiptDue) {
            $this->say($row, $chat, 'received', $locale->value);
            Cache::put($receiptKey, true, Config::integer('telegram.support.receipt_gap_hours') * 3600);
        }
    }

    private function operator(TelegramUpdate $row, #[\SensitiveParameter] int $chat, int $message, string $kind, ?string $command, ?int $reply, ?string $argument): void
    {
        $locale = SupportRelayService::operatorLocale();
        $this->operators->mark($chat, ChatState::Active, seen: true);

        if ($reply === null && in_array($command, ['start', 'help'], true)) {
            $this->say($row, $chat, 'operator.hello', $locale);

            return;
        }

        $relay = $reply === null ? null : SupportRelay::query()->where('operator_chat_id', $chat)
            ->where('operator_message_id', $reply)->first();

        if ($relay === null) {
            if ($command === 'unblock' && $argument !== null) {
                $this->unblockErasedThread($row, $chat, (int) substr($argument, 2), $locale);

                return;
            }

            $this->say($row, $chat, 'operator.hint', $locale);

            return;
        }

        $this->withThreadLock(function () use ($row, $chat, $message, $kind, $command, $relay, $locale): void {
            $thread = SupportThread::query()->whereKey($relay->thread_id)->lockForUpdate()->first();

            if ($thread === null || ! SupportRelay::query()->whereKey($relay->id)->exists()) {
                $this->say($row, $chat, 'operator.hint', $locale);

                return;
            }

            if (in_array($command, ['close', 'block', 'unblock', 'who'], true)) {
                $this->staffAction($thread, $row, $chat, $command, $locale);

                return;
            }

            if ($thread->status === ThreadStatus::Blocked) {
                $this->say($row, $chat, 'operator.blocked', $locale, ['number' => $thread->id]);

                return;
            }

            $this->answer($thread, $row, $chat, $message, $kind, $locale);
        });
    }

    /** Erasure leaves the block in place but removes every relay an operator could reply to. */
    private function unblockErasedThread(TelegramUpdate $row, #[\SensitiveParameter] int $operator, int $number, string $locale): void
    {
        $this->withThreadLock(function () use ($row, $operator, $number, $locale): void {
            $thread = SupportThread::query()->whereKey($number)->where('status', ThreadStatus::Blocked)
                ->whereNull('locale')->lockForUpdate()->first();

            if ($thread === null) {
                $this->say($row, $operator, 'operator.hint', $locale);

                return;
            }

            $this->say($row, $operator, 'operator.unblocked', $locale, ['number' => $number]);
            $thread->delete();
        });
    }

    private function staffAction(SupportThread $thread, TelegramUpdate $row, #[\SensitiveParameter] int $chat, string $command, string $locale): void
    {
        if ($command === 'who') {
            $this->sender->message("{$row->id}:who", $chat, $this->relays->header($thread));

            return;
        }

        $status = match ($command) {
            'block' => ThreadStatus::Blocked,
            'unblock' => ThreadStatus::Open,
            default => ThreadStatus::Closed,
        };
        $text = match ($command) {
            'block' => 'operator.blocked',
            'unblock' => 'operator.unblocked',
            default => 'operator.closed',
        };

        if ($command === 'close' && $thread->status === ThreadStatus::Blocked) {
            $this->say($row, $chat, 'operator.blocked', $locale, ['number' => $thread->id]);

            return;
        }

        $this->say($row, $chat, $text, $locale, ['number' => $thread->id]);
        $thread->status = $status;
        $thread->blocked_at = $status === ThreadStatus::Blocked ? now() : null;
        $thread->save();
    }

    private function answer(SupportThread $thread, TelegramUpdate $row, #[\SensitiveParameter] int $chat, int $message, string $kind, string $locale): void
    {
        if ($thread->chat_state === ChatState::Blocked) {
            $this->say($row, $chat, 'operator.user_unreachable', $locale);

            return;
        }

        try {
            $sent = $this->sender->copy("{$row->id}:answer", $thread->telegram_chat_id, $chat, $message);
        } catch (ChatUnreachable) {
            $thread->chat_state = ChatState::Blocked;
            $thread->save();
            $this->say($row, $chat, 'operator.user_unreachable', $locale);

            return;
        }

        if ($sent === null) {
            $this->say($row, $chat, 'error', $locale);

            return;
        }

        $answerKey = "support:answer:{$row->id}";

        if (! Cache::has($answerKey)) {
            $thread->last_operator_message_at = now();
            $thread->chat_state = ChatState::Active;
            $thread->save();
            DB::afterCommit(static fn (): bool => Cache::put($answerKey, true, self::UPDATE_TTL));
            $this->event($thread, $row, 'bot_support_answered', $kind);
        }

        $outcome = $this->relays->fanOut($thread, $row, $chat, $message, answering: $chat);

        if ($outcome['deferred'] !== null) {
            throw $outcome['deferred'];
        }
    }

    private function membership(TelegramUpdate $row, #[\SensitiveParameter] int $chat, bool $operator, ?string $status): void
    {
        $state = match ($status) {
            'kicked', 'left' => ChatState::Blocked,
            'member' => ChatState::Active,
            default => null,
        };

        if ($state === null) {
            return;
        }

        if ($operator) {
            $this->operators->mark($chat, $state, seen: true);

            return;
        }

        DB::transaction(function () use ($row, $chat, $state): void {
            $thread = SupportThread::query()->where('telegram_chat_id', $chat)->lockForUpdate()->first();

            if ($thread !== null && $thread->locale !== null && TelegramUpdate::query()->whereKey($row->id)->exists()) {
                $thread->chat_state = $state;
                $thread->save();
            }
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

    /** @param array<string, int|string> $params */
    private function say(TelegramUpdate $row, #[\SensitiveParameter] int $chat, string $key, string $locale, array $params = []): void
    {
        try {
            $this->sender->message("{$row->id}:{$key}", $chat, BotText::get('support.'.$key, $params, $locale));
        } catch (ChatUnreachable) {
            SupportThread::query()->where('telegram_chat_id', $chat)->whereNotNull('chat_state')->update(['chat_state' => ChatState::Blocked->value]);
        }
    }

    /** @param \Closure(): void $process */
    private function withThreadLock(\Closure $process): void
    {
        $failure = DB::transaction(static function () use ($process): SendDeferred|TelegramException|null {
            try {
                $process();
            } catch (SendDeferred|TelegramException $failure) {
                return $failure;
            }

            return null;
        });

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function event(SupportThread $thread, TelegramUpdate $row, string $name, string $kind): void
    {
        $id = $thread->user_id;

        if ($id === null) {
            return;
        }

        DB::afterCommit(function () use ($id, $row, $name, $kind): void {
            if (! Cache::add("support:event:{$row->id}:{$name}", true, self::UPDATE_TTL)) {
                return;
            }

            $user = User::query()->find($id);

            if ($user !== null) {
                $label = in_array($kind, ['text', 'photo', 'document', 'voice'], true) ? $kind : 'other';
                $this->events->scope($user, fn () => $this->events->add($user, $name, ['kind' => $label]));
            }
        });
    }

    private static function locale(?User $user, ?string $language): Locale
    {
        if ($user === null) {
            return LocaleResolver::fromLanguageCode($language);
        }

        return $user->settings()->first()->locale ?? LocaleResolver::fromLanguageCode($user->language_code);
    }

    /**
     * @param  array<array-key, mixed>  $update
     * @return array{
     *     chat?: array{id?: int, type?: string}, message_id?: int, reply_to_message?: array{message_id: int},
     *     kind?: string, command?: string, argument?: string, from?: array{language_code: string},
     *     new_chat_member?: array{status: string}
     * }
     */
    private static function metadata(#[\SensitiveParameter] array $update): array
    {
        /** @var array{chat?: array{id?: int, type?: string}, message_id?: int, reply_to_message?: array{message_id: int}, kind?: string, command?: string, argument?: string, from?: array{language_code: string}, new_chat_member?: array{status: string}} $data */
        $data = $update['message'] ?? $update['my_chat_member'] ?? [];

        return $data;
    }
}

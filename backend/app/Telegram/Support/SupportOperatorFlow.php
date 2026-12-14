<?php

namespace App\Telegram\Support;

use App\Enums\Support\ChatState;
use App\Enums\Support\ThreadStatus;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Delivery\SupportSender;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Handles private operator replies, staff commands (`/close`, `/block`, `/unblock`, `/unblock t_<n>`, `/who`) and
 * membership updates for the support bot. Keeps every Bot API call outside database transactions (Y2), updates operator
 * reachability on errors and successful sends (Y6), allows `/unblock t_<n>` on any blocked thread (Y7) and logs staff
 * actions (Y8).
 */
final readonly class SupportOperatorFlow
{
    /** Keeps per-update idempotency markers across retries within the job's retry window. */
    private const int UPDATE_TTL = 3600;

    public function __construct(
        private SupportSender $sender,
        private SupportOperators $operators,
        private SupportRelayService $relays,
        private BotEvents $events,
    ) {}

    public function handle(SupportUpdate $incoming): void
    {
        $locale = SupportRelayService::operatorLocale();
        $this->operators->mark($incoming->chatId, ChatState::Active, seen: true);

        if ($incoming->replyToMessageId === null && in_array($incoming->command, ['start', 'help'], true)) {
            $this->say($incoming->row, $incoming->chatId, 'operator.hello', $locale);

            return;
        }

        $doneKey = "support:staff_done:{$incoming->row->id}";
        $done = Cache::get($doneKey);

        if (is_array($done) && is_string($done['key'] ?? null) && is_int($done['number'] ?? null)) {
            $this->say($incoming->row, $incoming->chatId, $done['key'], $locale, ['number' => $done['number']]);

            return;
        }

        $relay = $incoming->replyToMessageId === null
            ? null
            : SupportRelay::query()
                ->where('operator_chat_id', $incoming->chatId)
                ->where('operator_message_id', $incoming->replyToMessageId)
                ->first();

        if ($relay === null) {
            if ($incoming->command === 'unblock' && $incoming->argument !== null) {
                $this->unblockByNumber($incoming, (int) substr($incoming->argument, 2), $locale, $doneKey);

                return;
            }

            $this->say($incoming->row, $incoming->chatId, 'operator.hint', $locale);

            return;
        }

        if (in_array($incoming->command, ['close', 'block', 'unblock', 'who'], true)) {
            $this->staffAction($incoming, $relay, $incoming->command, $locale, $doneKey);

            return;
        }

        $this->answer($incoming, $relay, $locale);
    }

    public function membership(SupportUpdate $incoming): void
    {
        $state = match ($incoming->memberStatus) {
            'kicked', 'left' => ChatState::Blocked,
            'member' => ChatState::Active,
            default => null,
        };

        if ($state !== null) {
            $this->operators->mark($incoming->chatId, $state, seen: true);
        }
    }

    public function failed(SupportUpdate $incoming): void
    {
        $this->say($incoming->row, $incoming->chatId, 'error', SupportRelayService::operatorLocale());
    }

    /**
     * Unblocks any blocked thread by thread number (Y7): deletes a minimized row left after erasure and reopens a full
     * blocked row whose relays may have aged out after 90 days.
     */
    private function unblockByNumber(SupportUpdate $incoming, int $number, string $locale, string $doneKey): void
    {
        $unblocked = DB::transaction(static function () use ($number): bool {
            $thread = SupportThread::query()
                ->whereKey($number)
                ->where('status', ThreadStatus::Blocked)
                ->lockForUpdate()
                ->first();

            if ($thread === null) {
                return false;
            }

            if ($thread->locale === null) {
                $thread->delete();
            } else {
                $thread->status = ThreadStatus::Open;
                $thread->blocked_at = null;
                $thread->save();
            }

            return true;
        });

        if (! $unblocked) {
            $this->say($incoming->row, $incoming->chatId, 'operator.hint', $locale);

            return;
        }

        Cache::put($doneKey, ['key' => 'operator.unblocked', 'number' => $number], self::UPDATE_TTL);
        $this->logStaffAction($incoming, 'unblock', $number);
        $this->say($incoming->row, $incoming->chatId, 'operator.unblocked', $locale, ['number' => $number]);
    }

    private function staffAction(SupportUpdate $incoming, SupportRelay $relay, string $command, string $locale, string $doneKey): void
    {
        if ($command === 'who') {
            $thread = SupportThread::query()->whereKey($relay->thread_id)->first();

            if ($thread === null) {
                $this->say($incoming->row, $incoming->chatId, 'operator.hint', $locale);

                return;
            }

            $this->sendOperatorText("{$incoming->row->id}:who", $incoming->chatId, $this->relays->header($thread));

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

        $outcome = DB::transaction(static function () use ($relay, $command, $status, $text): ?array {
            $thread = SupportThread::query()->whereKey($relay->thread_id)->lockForUpdate()->first();

            if ($thread === null || ! SupportRelay::query()->whereKey($relay->id)->exists()) {
                return null;
            }

            if ($command === 'close' && $thread->status === ThreadStatus::Blocked) {
                return ['key' => 'operator.blocked', 'number' => $thread->id, 'changed' => false];
            }

            $thread->status = $status;
            $thread->blocked_at = $status === ThreadStatus::Blocked ? now() : null;
            $thread->save();

            return ['key' => $text, 'number' => $thread->id, 'changed' => true];
        });

        if ($outcome === null) {
            $this->say($incoming->row, $incoming->chatId, 'operator.hint', $locale);

            return;
        }

        if ($outcome['changed']) {
            Cache::put($doneKey, ['key' => $outcome['key'], 'number' => $outcome['number']], self::UPDATE_TTL);
            $this->logStaffAction($incoming, $command, $outcome['number']);
        }

        $this->say($incoming->row, $incoming->chatId, $outcome['key'], $locale, ['number' => $outcome['number']]);
    }

    private function answer(SupportUpdate $incoming, SupportRelay $relay, string $locale): void
    {
        $thread = SupportThread::query()->whereKey($relay->thread_id)->first();

        if ($thread === null || $thread->locale === null || ! SupportRelay::query()->whereKey($relay->id)->exists()) {
            $this->say($incoming->row, $incoming->chatId, 'operator.hint', $locale);

            return;
        }

        if ($thread->status === ThreadStatus::Blocked) {
            $this->say($incoming->row, $incoming->chatId, 'operator.blocked', $locale, ['number' => $thread->id]);

            return;
        }

        if ($thread->chat_state === ChatState::Blocked) {
            $this->say($incoming->row, $incoming->chatId, 'operator.user_unreachable', $locale);

            return;
        }

        try {
            $sent = $this->sender->copy("{$incoming->row->id}:answer", $thread->telegram_chat_id, $incoming->chatId, (int) $incoming->messageId);
        } catch (ChatUnreachable) {
            SupportThread::query()
                ->whereKey($thread->id)
                ->whereNotNull('chat_state')
                ->update(['chat_state' => ChatState::Blocked->value]);
            $this->say($incoming->row, $incoming->chatId, 'operator.user_unreachable', $locale);

            return;
        } catch (BadRequest) {
            $sent = null;
        }

        if ($sent === null) {
            $this->say($incoming->row, $incoming->chatId, 'error', $locale);

            return;
        }

        $answerKey = "support:answer:{$incoming->row->id}";

        if (! Cache::has($answerKey)) {
            $recorded = DB::transaction(static function () use ($thread): ?array {
                $live = SupportThread::query()->whereKey($thread->id)->lockForUpdate()->first();

                if ($live === null || $live->locale === null) {
                    return null;
                }

                $live->last_operator_message_at = now();
                $live->chat_state = ChatState::Active;
                $live->save();

                return ['user_id' => $live->user_id];
            });

            Cache::put($answerKey, true, self::UPDATE_TTL);

            if ($recorded === null) {
                return;
            }

            if ($recorded['user_id'] !== null) {
                $this->recordEvent($recorded['user_id'], $incoming->row, 'bot_support_answered', $incoming->kind);
            }
        }

        $outcome = $this->relays->fanOut($thread, $incoming, answering: $incoming->chatId);

        if ($outcome->deferred !== null) {
            throw $outcome->deferred;
        }
    }

    private function logStaffAction(SupportUpdate $incoming, string $action, int $threadId): void
    {
        if (Cache::add("support:staff_action:{$incoming->row->id}", true, self::UPDATE_TTL)) {
            Log::info('support.staff_action', [
                'action' => $action,
                'thread_id' => $threadId,
                'operator' => $incoming->chatId,
            ]);
        }
    }

    /** @param  array<string, int|string>  $params */
    private function say(TelegramUpdate $row, #[\SensitiveParameter] int $chat, string $key, string $locale, array $params = []): void
    {
        $this->sendOperatorText("{$row->id}:{$key}", $chat, BotText::get('support.'.$key, $params, $locale));
    }

    /** Updates reachability when sending staff text and ignores a definite client refusal. */
    private function sendOperatorText(string $step, #[\SensitiveParameter] int $chat, string $text): void
    {
        try {
            $sent = $this->sender->message($step, $chat, $text);

            if ($sent !== null) {
                $this->operators->mark($chat, ChatState::Active);
            }
        } catch (ChatUnreachable) {
            $this->operators->mark($chat, ChatState::Blocked);
        } catch (BadRequest) {
        }
    }

    private function recordEvent(int $userId, TelegramUpdate $row, string $name, string $kind): void
    {
        if (! Cache::add("support:event:{$row->id}:{$name}", true, self::UPDATE_TTL)) {
            return;
        }

        $user = User::query()->find($userId);

        if ($user !== null) {
            $label = in_array($kind, ['text', 'photo', 'document', 'voice'], true) ? $kind : 'other';
            $this->events->scope($user, fn () => $this->events->add($user, $name, ['kind' => $label]));
        }
    }
}

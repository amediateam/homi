<?php

namespace App\Telegram\Support;

use App\Enums\Support\ChatState;
use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Owner\PersonalDataWriteFailed;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Services\Delivery\SqlState;
use App\Services\Delivery\SupportSender;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotText;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Relays user messages and operator answers to reachable operators outside any database transaction, persists each
 * relay row in its own short transaction that stops quietly if the thread was erased (Y2), updates operator
 * reachability on errors and successful sends (Y6), and formats operator headers.
 */
final readonly class SupportRelayService
{
    /** Keeps the per-update header decision stable across retries within the job's window. */
    private const int HEADER_DUE_TTL = 3600;

    public function __construct(private SupportSender $sender, private SupportOperators $operators) {}

    /**
     * Fans a message or operator answer out to every reachable operator outside any database transaction. A generic
     * `TelegramException` has already been counted by `SupportSender`, so the loop continues so other destinations can
     * still be reached. `ChatUnreachable` marks the operator blocked. Track refused copies (Y5) and refused headers
     * (R3) separately. A missing thread stops the fan-out quietly (Y2).
     */
    public function fanOut(SupportThread $thread, SupportUpdate $incoming, ?int $answering = null): SupportFanOutResult
    {
        $deferred = null;
        $delivered = false;
        $erased = false;
        $unreachable = 0;
        $refusedCopies = 0;
        $refusedHeaders = 0;
        $copy = $answering === null ? 'message' : 'answer_echo';
        $reachable = $this->operators->reachable($answering);

        foreach ($reachable as $chat) {
            try {
                if ($answering !== null) {
                    $notice = BotText::get('support.operator.answered', ['number' => $thread->id], self::operatorLocale());
                    $noticeOutcome = $this->record($thread, $incoming->row, $chat, 'answer_notice', fn (string $step): ?int => $this->sender->message($step, $chat, $notice));

                    if ($noticeOutcome === null) {
                        $erased = true;
                        break;
                    }
                } elseif ($this->headerDue($thread, $incoming->row, $chat)) {
                    $header = $this->header($thread);
                    $headerOutcome = $this->record($thread, $incoming->row, $chat, 'header', fn (string $step): ?int => $this->sender->message($step, $chat, $header));

                    if ($headerOutcome === null) {
                        $erased = true;
                        break;
                    }
                }

                $sent = $this->record(
                    $thread,
                    $incoming->row,
                    $chat,
                    $copy,
                    fn (string $step): ?int => $this->sender->copy($step, $chat, $incoming->chatId, (int) $incoming->messageId),
                );

                if ($sent === null) {
                    $erased = true;
                    break;
                }

                if ($sent) {
                    $delivered = true;
                }

                continue;
            } catch (ChatUnreachable) {
                $this->operators->mark($chat, ChatState::Blocked);
                $unreachable++;
            } catch (BadRequest $failure) {
                if ($failure->method === 'copyMessage') {
                    $refusedCopies++;
                } elseif ($answering === null && $failure->method === 'sendMessage') {
                    $refusedHeaders++;
                }
            } catch (SendDeferred $delay) {
                if ($deferred === null || $delay->retryIn < $deferred->retryIn) {
                    $deferred = $delay;
                }
            } catch (TelegramException) {
            }

            if (! $this->threadExists($thread->id)) {
                $erased = true;
                break;
            }
        }

        if (! $erased && ! $delivered && $answering === null) {
            $delivered = SupportRelay::query()->where('thread_id', $thread->id)
                ->where('source_update_id', $incoming->row->id)->where('purpose', $copy)->exists();
        }

        $notDelivered = ! $erased && ! $delivered && $deferred === null;
        $badRequestOnly = $notDelivered && $refusedCopies > 0 && $refusedCopies === count($reachable);
        $headerRefused = $notDelivered && $refusedHeaders > 0 && $refusedHeaders === count($reachable) - $unreachable;
        $noOperator = $notDelivered && $unreachable === count($reachable);

        return new SupportFanOutResult(
            delivered: $delivered,
            deferred: $erased ? null : $deferred,
            erased: $erased,
            noOperator: $noOperator,
            badRequestOnly: $badRequestOnly,
            headerRefused: $headerRefused,
        );
    }

    public function header(SupportThread $thread): string
    {
        $locale = self::operatorLocale();
        $who = $thread->user_id === null
            ? BotText::plain('support.operator.guest', locale: $locale)
            : BotText::plain('support.operator.user', ['id' => $thread->user_id], $locale);
        $listing = $thread->listing_number === null
            ? ''
            : BotText::plain('support.operator.listing', ['listing_number' => $thread->listing_number], $locale);

        return BotText::get('support.operator.header', [
            'number' => $thread->id, 'locale' => $thread->locale->value ?? '—', 'who' => $who, 'listing' => $listing,
        ], $locale);
    }

    public static function operatorLocale(): string
    {
        return Config::string('telegram.support.operator_locale');
    }

    private function headerDue(SupportThread $thread, TelegramUpdate $row, #[\SensitiveParameter] int $chat): bool
    {
        return Cache::remember("support:header_due:{$row->id}:{$chat}", self::HEADER_DUE_TTL, function () use ($thread, $chat): bool {
            $since = now()->subMinutes(Config::integer('telegram.support.header_gap_minutes'));

            return ! Cache::has($this->headerKey($thread, $chat)) && ! SupportRelay::query()->where('thread_id', $thread->id)
                ->where('operator_chat_id', $chat)->where('created_at', '>', $since)->exists();
        });
    }

    private function headerKey(SupportThread $thread, #[\SensitiveParameter] int $chat): string
    {
        return "support:gap:header:{$thread->id}:{$chat}";
    }

    /**
     * Runs one outbound call outside any transaction and writes the relay row in its own short transaction. Returns
     * `true` when already or newly recorded, `false` when the send outcome was ambiguous, or `null` when the thread was
     * erased so the caller can stop the fan-out quietly.
     *
     * @param  Closure(string): (?int)  $send
     */
    private function record(SupportThread $thread, TelegramUpdate $row, #[\SensitiveParameter] int $chat, string $purpose, Closure $send): ?bool
    {
        $metadata = ['thread_id' => $thread->id, 'source_update_id' => $row->id, 'operator_chat_id' => $chat, 'purpose' => $purpose];

        if (SupportRelay::query()->where($metadata)->exists()) {
            return true;
        }

        $sent = $send("{$row->id}:{$purpose}");

        if ($sent === null) {
            return $this->threadExists($thread->id) ? false : null;
        }

        $stored = $this->storeRelay($thread->id, $metadata + ['operator_message_id' => $sent]);
        $this->operators->mark($chat, ChatState::Active);

        if (! $stored) {
            return null;
        }

        Cache::put($this->headerKey($thread, $chat), true, Config::integer('telegram.support.header_gap_minutes') * 60);

        return true;
    }

    private function threadExists(int $threadId): bool
    {
        return SupportThread::query()->whereKey($threadId)->whereNotNull('locale')->exists();
    }

    /**
     * Persists a single relay row inside a short transaction after confirming the thread still exists and was not
     * minimized by erasure (Y2). A missing thread or a foreign-key violation after erasure returns `false`.
     *
     * @param  array{thread_id: int, source_update_id: int, operator_chat_id: int, purpose: string, operator_message_id: int}  $attributes
     */
    private function storeRelay(int $threadId, array $attributes): bool
    {
        try {
            return DB::transaction(static function () use ($threadId, $attributes): bool {
                $live = SupportThread::query()->whereKey($threadId)->lock('for key share')->first();

                if ($live === null || $live->locale === null) {
                    return false;
                }

                SupportRelay::query()->insertOrIgnore($attributes + ['created_at' => now()]);

                return true;
            });
        } catch (QueryException|PersonalDataWriteFailed $failure) {
            $state = SqlState::of($failure);

            if ($state === '23503' || ($state === '23000' && ! SupportThread::query()->whereKey($threadId)->exists())) {
                return false;
            }

            throw $failure;
        }
    }
}

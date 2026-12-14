<?php

namespace App\Telegram\Support;

use App\Enums\Support\ChatState;
use App\Exceptions\Delivery\SendDeferred;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Services\Delivery\SupportSender;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotText;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

final readonly class SupportRelayService
{
    public function __construct(private SupportSender $sender, private SupportOperators $operators) {}

    /** @return array{delivered: bool, deferred: SendDeferred|null} */
    public function fanOut(SupportThread $thread, TelegramUpdate $row, #[\SensitiveParameter] int $source, int $message, ?int $answering = null): array
    {
        $deferred = null;
        $delivered = false;
        $copy = $answering === null ? 'message' : 'answer_echo';

        foreach ($this->operators->reachable($answering) as $chat) {
            try {
                if ($answering !== null) {
                    $notice = BotText::get('support.operator.answered', ['number' => $thread->id], self::operatorLocale());
                    $this->record($thread, $row, $chat, 'answer_notice', fn (string $step): ?int => $this->sender->message($step, $chat, $notice));
                } elseif ($this->headerDue($thread, $row, $chat)) {
                    $header = $this->header($thread);
                    $this->record($thread, $row, $chat, 'header', fn (string $step): ?int => $this->sender->message($step, $chat, $header));
                }

                $sent = $this->record($thread, $row, $chat, $copy, fn (string $step): ?int => $this->sender->copy($step, $chat, $source, $message));
                $delivered = $sent || $delivered;
            } catch (ChatUnreachable) {
                $this->operators->mark($chat, ChatState::Blocked);
            } catch (SendDeferred $delay) {
                if ($deferred === null || $delay->retryIn < $deferred->retryIn) {
                    $deferred = $delay;
                }
            } catch (TelegramException) {
                // The sender has already counted the refusal. Other destinations may still be reachable.
                continue;
            }
        }

        if (! $delivered && $answering === null) {
            $delivered = SupportRelay::query()->where('thread_id', $thread->id)
                ->where('source_update_id', $row->id)->where('purpose', $copy)->exists();
        }

        return ['delivered' => $delivered, 'deferred' => $deferred];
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
        return Cache::remember("support:header_due:{$row->id}:{$chat}", 3600, function () use ($thread, $chat): bool {
            $since = now()->subMinutes(Config::integer('telegram.support.header_gap_minutes'));

            return ! Cache::has($this->headerKey($thread, $chat)) && ! SupportRelay::query()->where('thread_id', $thread->id)
                ->where('operator_chat_id', $chat)->where('created_at', '>', $since)->exists();
        });
    }

    private function headerKey(SupportThread $thread, #[\SensitiveParameter] int $chat): string
    {
        return "support:gap:header:{$thread->id}:{$chat}";
    }

    /** @param Closure(string): (?int) $send */
    private function record(SupportThread $thread, TelegramUpdate $row, #[\SensitiveParameter] int $chat, string $purpose, Closure $send): bool
    {
        $metadata = ['thread_id' => $thread->id, 'source_update_id' => $row->id, 'operator_chat_id' => $chat, 'purpose' => $purpose];

        if (SupportRelay::query()->where($metadata)->exists()) {
            return true;
        }

        $sent = $send("{$row->id}:{$purpose}");

        if ($sent === null) {
            return false;
        }

        SupportRelay::query()->create($metadata + ['operator_message_id' => $sent]);
        Cache::put($this->headerKey($thread, $chat), true, Config::integer('telegram.support.header_gap_minutes') * 60);

        return true;
    }
}

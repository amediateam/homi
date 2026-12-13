<?php

namespace App\Jobs\Notices;

use App\Enums\NoticeKind;
use App\Enums\RedactionCause;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BotNotice;
use App\Models\User;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Owner\PersonalWrites;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\MessageCantBeEdited;
use App\Telegram\Client\Exceptions\MessageNotFound;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RequestMessageRenderer;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Redacts a seeker's text in an owner's chat (P6, P17–P19). It works from the `erasing` row alone — its chat id,
 * message id and `redaction_cause` — because the request and both users may be gone (P18). The text is the cause's
 * (`RedactionCause::textKey()`) in the owner's locale, else the bot's default locale. Once Telegram accepts the edit,
 * or answers that the message is unchanged, cannot be edited or is not found, the row is deleted, unless its cause
 * changed during the edit: the redactor then queued another job, which writes the new wording.
 * `$userId` is the pacer's key only (`BotNotice::pacingKey()`), never a chat id.
 */
final class EraseBotNotice implements PacedTelegramJob, ShouldQueue
{
    use Queueable;

    private ?TelegramBot $bot = null;

    public function __construct(public readonly string $noticeId, public readonly int $userId)
    {
        $this->onQueue('notifications');
    }

    /** @return list<WithoutOverlapping|PaceTelegramSends> */
    public function middleware(): array
    {
        return [
            self::lock($this->noticeId),
            new PaceTelegramSends($this->userId, repeatableEdit: true),
        ];
    }

    public static function lock(string $noticeId): WithoutOverlapping
    {
        return (new WithoutOverlapping("bot-notice:{$noticeId}"))->shared()->releaseAfter(5)->expireAfter(120);
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    public function handle(): void
    {
        $notice = BotNotice::query()->where('status', BotNotice::ERASING)->find($this->noticeId);
        if ($notice === null || $notice->chat_id === null || $notice->message_id === null || $notice->kind !== NoticeKind::RequestNew) {
            return;
        }

        $owner = $notice->user_id === null ? null : User::query()->find($notice->user_id);
        $locale = $owner === null ? BotLocale::fromLanguageCode(null) : BotLocale::for($owner, null);
        $text = BotText::get(($notice->redaction_cause ?? RedactionCause::Erased)->textKey(), [], $locale);
        $bot = $this->bot ?? throw new LogicException('A paced Telegram bot is required.');
        try {
            $bot->editMessageText([
                ...RequestMessageRenderer::payload($text), 'chat_id' => $notice->chat_id, 'message_id' => $notice->message_id,
            ]);
        } catch (MessageNotModified|MessageCantBeEdited|MessageNotFound) {
            // Telegram has no remaining edit to apply to this copy.
        }

        $done = BotNotice::query()->whereKey($notice->id)->where('status', BotNotice::ERASING);
        $cause = $notice->redaction_cause;
        if ($cause === null) {
            $done->whereNull('redaction_cause');
        } else {
            $done->where('redaction_cause', $cause->value);
        }
        PersonalWrites::run(fn (): int => $done->delete());
    }

    /** @param array<string, mixed> $payload */
    public static function edit(TelegramBot $bot, NoticeKind $kind, #[\SensitiveParameter] array $payload): void
    {
        try {
            $bot->editMessageText($payload);
        } catch (MessageNotModified) {
            return;
        } catch (BadRequest) {
            Log::warning('bot.notice.edit_refused', ['kind' => $kind->value, 'count' => 1]);
        }
    }
}

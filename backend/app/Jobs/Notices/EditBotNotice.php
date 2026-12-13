<?php

namespace App\Jobs\Notices;

use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BotNotice;
use App\Models\User;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Notices\NoticeRenderer;
use App\Telegram\Client\TelegramBot;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use LogicException;

final class EditBotNotice implements PacedTelegramJob, ShouldQueue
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
        $messageId = BotNotice::query()->find($this->noticeId, ['message_id'])?->message_id;

        return [
            EraseBotNotice::lock($this->userId, $messageId ?? 0),
            new PaceTelegramSends($this->userId, repeatableEdit: true),
        ];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    public function handle(NoticeRenderer $renderer): void
    {
        $notice = BotNotice::query()->where('user_id', $this->userId)->where('status', 'sent')->find($this->noticeId);
        $user = User::query()->find($this->userId);

        if ($notice === null || $notice->chat_id === null || $notice->message_id === null || $user === null) {
            return;
        }

        $payload = $renderer->forEdit($notice, $user);
        if ($payload !== null) {
            EraseBotNotice::edit($this->bot ?? throw new LogicException('A paced Telegram bot is required.'), $notice->kind, [
                ...$payload, 'chat_id' => $notice->chat_id, 'message_id' => $notice->message_id,
            ]);
        }
    }
}

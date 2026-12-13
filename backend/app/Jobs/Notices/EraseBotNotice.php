<?php

namespace App\Jobs\Notices;

use App\Enums\NoticeKind;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\User;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Telegram\Client\Exceptions\BadRequest;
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

final class EraseBotNotice implements PacedTelegramJob, ShouldQueue
{
    use Queueable;

    private ?TelegramBot $bot = null;

    public function __construct(public readonly int $userId, public readonly int $messageId, public readonly NoticeKind $kind)
    {
        $this->onQueue('notifications');
    }

    /** @return list<WithoutOverlapping|PaceTelegramSends> */
    public function middleware(): array
    {
        return [
            self::lock($this->userId, $this->messageId),
            new PaceTelegramSends($this->userId, repeatableEdit: true),
        ];
    }

    public static function lock(int $userId, int $messageId): WithoutOverlapping
    {
        return (new WithoutOverlapping("bot-notice:{$userId}:{$messageId}"))->shared()->releaseAfter(5)->expireAfter(120);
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
        $user = User::query()->find($this->userId);
        if ($user === null || $user->telegram_user_id === null || $this->kind !== NoticeKind::RequestNew) {
            return;
        }

        $text = BotText::get('requests.owner.erased', [], BotLocale::for($user, null));
        self::edit($this->bot ?? throw new LogicException('A paced Telegram bot is required.'), $this->kind, [
            ...RequestMessageRenderer::payload($text), 'chat_id' => $user->telegram_user_id, 'message_id' => $this->messageId,
        ]);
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

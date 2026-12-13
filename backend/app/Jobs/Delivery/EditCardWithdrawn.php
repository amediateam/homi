<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BotListingMessage;
use App\Services\Delivery\CardEditor;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\TelegramBot;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use LogicException;

final class EditCardWithdrawn implements PacedTelegramJob, ShouldQueue
{
    use Queueable;

    private ?TelegramBot $bot = null;

    public function __construct(public readonly int $copyId, public readonly int $userId, public readonly string $cause)
    {
        $this->onQueue('notifications');
    }

    /** @return list<WithoutOverlapping|PaceTelegramSends> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->copyId))->releaseAfter(5)->expireAfter(120),
            new PaceTelegramSends($this->userId, repeatableEdit: true),
        ];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    public function handle(CardEditor $editor): void
    {
        $copy = BotListingMessage::query()->whereKey($this->copyId)->where('user_id', $this->userId)->first();
        $takedown = $this->cause === 'takedown';

        if ($copy === null || $copy->chat_id === null || $copy->message_id === null || $copy->origin === CardOrigin::Digest
            || ($copy->state !== CardMessageState::Sent && ! ($takedown && $copy->state === CardMessageState::EditedWithdrawn))) {
            return;
        }

        $state = $takedown ? CardMessageState::EditedTakedown : CardMessageState::EditedWithdrawn;

        try {
            $editor->edit($this->bot ?? throw new LogicException('A paced Telegram bot is required.'), $copy, $copy->chat_id, $copy->message_id, $takedown);
        } catch (MessageNotModified) {
            $this->finish($copy, $state);

            return;
        } catch (BadRequest) {
            $state = CardMessageState::EditFailed;
        } catch (ChatUnreachable $failure) {
            $this->finish($copy, CardMessageState::EditFailed);

            throw $failure;
        }

        $this->finish($copy, $state);
    }

    private function finish(BotListingMessage $copy, CardMessageState $state): void
    {
        $copy->update(['state' => $state, 'edited_at' => now()]);
    }
}

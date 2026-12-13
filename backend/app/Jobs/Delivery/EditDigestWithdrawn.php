<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BotDigestSnapshot;
use App\Models\BotListingMessage;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Delivery\DigestComposer;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\TelegramBot;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use LogicException;

final class EditDigestWithdrawn implements PacedTelegramJob, ShouldBeEncrypted, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 86400;

    private ?TelegramBot $bot = null;

    public function __construct(private readonly int $chatId, private readonly int $messageId)
    {
        $this->onQueue('notifications');
    }

    public function uniqueId(): string
    {
        return hash('sha256', $this->chatId.':'.$this->messageId);
    }

    /** @return list<WithoutOverlapping|PaceTelegramSends> */
    public function middleware(): array
    {
        $lock = (new WithoutOverlapping($this->uniqueId()))->releaseAfter(5)->expireAfter(120);
        $copy = $this->copies()->first(['user_id']);

        return $copy === null ? [$lock] : [$lock, new PaceTelegramSends($copy->user_id, repeatableEdit: true)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    public function handle(): void
    {
        $rows = $this->copies()
            ->whereIn('state', [CardMessageState::WithdrawPending, CardMessageState::EditedWithdrawn, CardMessageState::EditedTakedown])
            ->get(['id', 'user_id', 'listing_number', 'state']);

        $pending = $rows->filter(fn (BotListingMessage $row): bool => $row->state === CardMessageState::WithdrawPending)->modelKeys();

        if ($pending === []) {
            return;
        }

        $snapshot = BotDigestSnapshot::query()->where('chat_id', $this->chatId)->where('message_id', $this->messageId)->where('user_id', $rows->firstOrFail()->user_id)->first();

        if ($snapshot === null) {
            $this->finish($pending, CardMessageState::EditFailed);

            return;
        }

        $rendered = DigestComposer::renderSnapshot($snapshot->body, $snapshot->locale, array_fill_keys($rows->pluck('listing_number')->all(), true));
        $bot = $this->bot ?? throw new LogicException('A paced Telegram bot is required.');
        $state = CardMessageState::EditedWithdrawn;

        try {
            $bot->editMessageText([
                'chat_id' => $this->chatId,
                'message_id' => $this->messageId,
                'text' => $rendered['text'],
                'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => $rendered['keyboard'],
            ]);
        } catch (MessageNotModified) {
            $this->finish($pending, $state);

            return;
        } catch (BadRequest) {
            $state = CardMessageState::EditFailed;
        } catch (ChatUnreachable $failure) {
            $this->finish($pending, CardMessageState::EditFailed);

            throw $failure;
        }

        $this->finish($pending, $state);
    }

    /** @return Builder<BotListingMessage> */
    private function copies(): Builder
    {
        return BotListingMessage::query()
            ->where('chat_id', $this->chatId)
            ->where('message_id', $this->messageId)
            ->where('origin', CardOrigin::Digest);
    }

    /** @param array<array-key, mixed> $ids */
    private function finish(array $ids, CardMessageState $state): void
    {
        BotListingMessage::query()->whereKey($ids)->where('state', CardMessageState::WithdrawPending)
            ->update(['state' => $state, 'edited_at' => now()]);
    }
}

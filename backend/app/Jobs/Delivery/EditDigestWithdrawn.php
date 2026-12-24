<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BotDigestSnapshot;
use App\Models\BotListingMessage;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Delivery\DigestComposer;
use App\Services\Listings\TakedownListingSource;
use App\Services\Owner\PersonalWrites;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\MessageCantBeEdited;
use App\Telegram\Client\Exceptions\MessageNotFound;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\TelegramBot;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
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
        $copy = PersonalWrites::run(fn (): ?BotListingMessage => $this->copies()->first(['user_id']));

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

    /**
     * Re-renders the digest from its snapshot (B6, G8): every row in `withdraw_pending`, `edited_withdrawn`,
     * `edited_takedown` or `edit_failed` is shown withdrawn and loses its button. The new body is written back to the
     * snapshot before the edit, so a withdrawn row's text is gone from the database whatever Telegram answers. Each
     * pending row then ends as its listing's takedown mark says (G4): `edited_takedown` or `edited_withdrawn`, or
     * `edit_failed` when Telegram refused the edit or the message has no snapshot. A failed query is mapped: it binds the
     * chat id, which the `failed_jobs` row would keep.
     */
    public function handle(): void
    {
        PersonalWrites::run(fn () => $this->edit());
    }

    private function edit(): void
    {
        $rows = $this->copies()
            ->whereIn('state', [CardMessageState::WithdrawPending, CardMessageState::EditedWithdrawn, CardMessageState::EditedTakedown, CardMessageState::EditFailed])
            ->get(['id', 'user_id', 'listing_number', 'state']);

        $pending = $rows->filter(fn (BotListingMessage $row): bool => $row->state === CardMessageState::WithdrawPending);

        if ($pending->isEmpty()) {
            return;
        }

        $snapshot = BotDigestSnapshot::query()->where('chat_id', $this->chatId)->where('message_id', $this->messageId)->where('user_id', $rows->firstOrFail()->user_id)->first();

        if ($snapshot === null) {
            $this->finish($pending->modelKeys(), CardMessageState::EditFailed);

            return;
        }

        $withdrawn = array_fill_keys($rows->pluck('listing_number')->all(), true);
        $rendered = DigestComposer::renderSnapshot($snapshot->body, $snapshot->locale, $withdrawn);
        $snapshot->forceFill(['body' => DigestComposer::withoutWithdrawn($snapshot->body, $withdrawn)])->save();
        $bot = $this->bot ?? throw new LogicException('A paced Telegram bot is required.');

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
            $this->finishByMark($pending);

            return;
        } catch (MessageCantBeEdited|MessageNotFound) {
            $this->finish($pending->modelKeys(), CardMessageState::EditFailed);

            return;
        } catch (BadRequest $refused) {
            Log::warning('delivery.withdrawn_edit_refused', ['exception_class' => $refused::class]);
            $this->finish($pending->modelKeys(), CardMessageState::EditFailed);

            return;
        } catch (ChatUnreachable $failure) {
            $this->finish($pending->modelKeys(), CardMessageState::EditFailed);

            throw $failure;
        }

        $this->finishByMark($pending);
    }

    /** @param  Collection<int, BotListingMessage>  $pending */
    private function finishByMark(Collection $pending): void
    {
        $takenDown = $pending->filter(fn (BotListingMessage $row): bool => TakedownListingSource::isTakenDown($row->listing_number));

        $this->finish($takenDown->modelKeys(), CardMessageState::EditedTakedown);
        $this->finish($pending->except($takenDown->modelKeys())->modelKeys(), CardMessageState::EditedWithdrawn);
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
        if ($ids === []) {
            return;
        }

        BotListingMessage::query()->whereKey($ids)->where('state', CardMessageState::WithdrawPending->value)
            ->update(['state' => $state->value, 'edited_at' => now()]);
    }
}

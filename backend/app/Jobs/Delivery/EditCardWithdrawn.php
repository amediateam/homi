<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BotListingMessage;
use App\Services\Delivery\CardEditor;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Listings\TakedownListingSource;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\MessageCantBeEdited;
use App\Telegram\Client\Exceptions\MessageNotFound;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\TelegramBot;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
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

    /**
     * Edits the logged message as the takedown mark decides (G4): a taken-down listing gets the placeholder edit
     * (`edited_takedown`) from `sent`, `edited_withdrawn` or `edit_failed`; a listing that is not marked gets the
     * source edit (`edited_withdrawn`) from `sent` only, and a takedown job whose mark was cleared before it ran does
     * nothing. A phone reply or an album photo is edited only for a takedown (G1). Outcomes: `MessageNotModified` is
     * done; `MessageCantBeEdited` and `MessageNotFound` end `edit_failed` quietly; any other `BadRequest` ends
     * `edit_failed` with a warning carrying its class (G3); a takedown that fell back to the caption ends `edit_failed`
     * (G2). The row is updated only while it is still in the state read here.
     */
    public function handle(CardEditor $editor): void
    {
        $copy = BotListingMessage::query()->whereKey($this->copyId)->where('user_id', $this->userId)->first();

        if ($copy === null || $copy->chat_id === null || $copy->message_id === null || $copy->origin === CardOrigin::Digest) {
            return;
        }

        $takedown = TakedownListingSource::isTakenDown($copy->listing_number);
        $from = $takedown
            ? [CardMessageState::Sent, CardMessageState::EditedWithdrawn, CardMessageState::EditFailed]
            : [CardMessageState::Sent];

        if (($this->cause === 'takedown' && ! $takedown) || (! $takedown && $copy->origin->isCompanion()) || ! in_array($copy->state, $from, true)) {
            return;
        }

        $read = $copy->state;
        $state = $takedown ? CardMessageState::EditedTakedown : CardMessageState::EditedWithdrawn;

        try {
            $placed = $editor->edit($this->bot ?? throw new LogicException('A paced Telegram bot is required.'), $copy, $takedown);
        } catch (MessageNotModified) {
            $this->finish($copy, $read, $state);

            return;
        } catch (MessageCantBeEdited|MessageNotFound) {
            $this->finish($copy, $read, CardMessageState::EditFailed);

            return;
        } catch (BadRequest $refused) {
            Log::warning('delivery.withdrawn_edit_refused', ['exception_class' => $refused::class]);
            $this->finish($copy, $read, CardMessageState::EditFailed);

            return;
        } catch (ChatUnreachable $failure) {
            $this->finish($copy, $read, CardMessageState::EditFailed);

            throw $failure;
        }

        $this->finish($copy, $read, $placed ? $state : CardMessageState::EditFailed);
    }

    private function finish(BotListingMessage $copy, CardMessageState $read, CardMessageState $state): void
    {
        BotListingMessage::query()->whereKey($copy->id)->where('state', $read->value)
            ->update(['state' => $state->value, 'edited_at' => now()]);
    }
}

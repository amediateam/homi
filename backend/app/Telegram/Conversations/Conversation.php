<?php

namespace App\Telegram\Conversations;

use App\Enums\Telegram\ConversationKind;

/**
 * The state of one conversation (WP-51, "Conversation store"): its kind, the `sid` every one of its buttons carries,
 * the message it edits (BR-BOT-016; null until the message that starts it is sent, see `SendMessage::forConversation()`),
 * its step, the owning package's draft (ids and enum values only), the free-form input it waits for (`amount`,
 * `contact`) and, in edit mode, the radar it edits. A handler changes `messageId`, `step`, `data` and `awaiting` and
 * saves them with `ConversationStore::update()`. `ledgerRow` is the ledger row (the update) that began it, so a retry of
 * that update's job gets the same conversation back from `ConversationStore::begin()`.
 */
final class Conversation
{
    /** What `awaiting` may be — the one pattern of `HandlerRegistry::input()` and of the store. */
    public const string AWAITING = '/^[a-z_]{1,32}$/D';

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly ConversationKind $kind,
        public readonly string $sid,
        public ?int $messageId,
        public ?string $step = null,
        public array $data = [],
        public ?string $awaiting = null,
        public readonly ?string $editRadar = null,
        public int $updatedAt = 0,
        public readonly ?int $ledgerRow = null,
    ) {}

    /** @return array{kind: string, sid: string, message_id: int|null, step: string|null, data: array<string, mixed>, awaiting: string|null, edit_radar: string|null, updated_at: int, ledger_row: int|null} */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'sid' => $this->sid,
            'message_id' => $this->messageId,
            'step' => $this->step,
            'data' => $this->data,
            'awaiting' => $this->awaiting,
            'edit_radar' => $this->editRadar,
            'updated_at' => $this->updatedAt,
            'ledger_row' => $this->ledgerRow,
        ];
    }

    /** @param  array<array-key, mixed>  $stored */
    public static function fromArray(array $stored): ?self
    {
        $kind = is_string($stored['kind'] ?? null) ? ConversationKind::tryFrom($stored['kind']) : null;

        if ($kind === null || ! is_string($stored['sid'] ?? null) || ! (is_int($stored['message_id'] ?? null) || ($stored['message_id'] ?? null) === null) || ! is_array($stored['data'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $stored['data'];

        return new self(
            kind: $kind,
            sid: $stored['sid'],
            messageId: $stored['message_id'],
            step: is_string($stored['step'] ?? null) ? $stored['step'] : null,
            data: $data,
            awaiting: is_string($stored['awaiting'] ?? null) ? $stored['awaiting'] : null,
            editRadar: is_string($stored['edit_radar'] ?? null) ? $stored['edit_radar'] : null,
            updatedAt: is_int($stored['updated_at'] ?? null) ? $stored['updated_at'] : 0,
            ledgerRow: is_int($stored['ledger_row'] ?? null) ? $stored['ledger_row'] : null,
        );
    }
}

<?php

namespace App\Telegram\Support;

use App\Models\TelegramUpdate;

/**
 * Parsed, redacted support update metadata passed between the support dispatcher, flows and relay service (Y18).
 */
final readonly class SupportUpdate
{
    public function __construct(
        public TelegramUpdate $row,
        #[\SensitiveParameter] public int $chatId,
        public string $chatType,
        public ?int $messageId,
        public string $kind,
        public ?string $command,
        public ?string $argument,
        public ?int $replyToMessageId,
        public ?string $languageCode,
        public ?string $memberStatus,
    ) {}

    /** @param  array<array-key, mixed>  $update */
    public static function fromPayload(#[\SensitiveParameter] array $update, TelegramUpdate $row): ?self
    {
        /** @var array{
         *     chat?: array{id?: int, type?: string},
         *     message_id?: int,
         *     reply_to_message?: array{message_id: int},
         *     kind?: string,
         *     command?: string,
         *     argument?: string,
         *     from?: array{language_code: string},
         *     new_chat_member?: array{status: string}
         * } $data */
        $data = $update['message'] ?? $update['my_chat_member'] ?? [];
        $chatId = $data['chat']['id'] ?? null;
        $chatType = $data['chat']['type'] ?? null;

        if ($chatType === null || $chatId === null || $chatId === 0) {
            return null;
        }

        return new self(
            row: $row,
            chatId: $chatId,
            chatType: $chatType,
            messageId: $data['message_id'] ?? null,
            kind: $data['kind'] ?? 'other',
            command: $data['command'] ?? null,
            argument: $data['argument'] ?? null,
            replyToMessageId: $data['reply_to_message']['message_id'] ?? null,
            languageCode: $data['from']['language_code'] ?? null,
            memberStatus: $data['new_chat_member']['status'] ?? null,
        );
    }

    public function isPrivate(): bool
    {
        return $this->chatType === 'private';
    }

    public function isMembership(): bool
    {
        return $this->row->update_type === 'my_chat_member';
    }

    /** True for a `my_chat_member` update reporting that the support bot left or was kicked from a chat (Y3). */
    public function isGroupLeave(): bool
    {
        return $this->isMembership() && in_array($this->memberStatus, ['left', 'kicked'], true);
    }
}

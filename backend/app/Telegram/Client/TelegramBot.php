<?php

namespace App\Telegram\Client;

use App\Enums\Telegram\TelegramBotKey;

/**
 * The Bot API methods HOMI's bot uses (WP-50, BR-API-141, `04` §1), typed by their answers, over `TelegramClient`.
 * Parameters are arrays shaped as the Bot API names them, so a new Bot API field needs no release here; files go as
 * the second argument of the methods that upload (`photo`, or the names an `attach://<name>` value refers to).
 *
 * | Group | Methods | First used by |
 * | ----- | ------- | ------------- |
 * | Messages | `sendMessage`, `sendPhoto`, `sendRichMessage`, `sendMediaGroup`, `sendSticker`, `sendVenue`, `deleteMessage` | WP-51, WP-53, WP-57, WP-66 |
 * | Copying | `copyMessage` | WP-59 |
 * | Edits | `editMessageText`, `editMessageCaption`, `editMessageMedia`, `editMessageReplyMarkup` | WP-51, WP-53, WP-57 |
 * | Callbacks and reactions | `answerCallbackQuery`, `setMessageReaction` | WP-51, WP-55 |
 * | Files | `getFile`, `downloadFile` | WP-55 |
 * | Stickers | `getStickerSet` | WP-51 |
 * | Chats | `leaveChat` | WP-52 |
 * | Commands and menu | `setMyCommands`, `getMyCommands`, `deleteMyCommands`, `setChatMenuButton`, `getChatMenuButton` | WP-52, WP-56, WP-58 |
 * | Profile | `getMe`, `getMyName`, `setMyName`, `getMyDescription`, `setMyDescription`, `getMyShortDescription`, `setMyShortDescription` | WP-50, WP-58 |
 * | Webhook | `setWebhook`, `getWebhookInfo`, `deleteWebhook` | WP-50 |
 * | Sharing | `savePreparedInlineMessage` | WP-43 |
 *
 * Bound as a singleton (`fromConfig()`). It holds no token: the client reads it at each call, and a serialised bot
 * (a job that holds one) keeps only its bot selector and resolves its client again. Every failure is a `TelegramException` of the
 * client; an answer of an unexpected type (an object where `true` is documented) is one too.
 */
final readonly class TelegramBot
{
    public function __construct(private TelegramClient $client) {}

    public static function fromConfig(TelegramBotKey $bot = TelegramBotKey::Main): self
    {
        $client = app(TelegramClient::class);

        return new self($bot === TelegramBotKey::Main ? $client : $client->forBot($bot));
    }

    /** The client underneath, for a method this class does not wrap yet. */
    public function client(): TelegramClient
    {
        return $this->client;
    }

    /** @return array<string, mixed> the selector of the client to resolve on unserialisation */
    public function __serialize(): array
    {
        return ['bot' => $this->client->bot->value];
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        $this->client = self::fromConfig(TelegramBotKey::fromSerialized($data))->client;
    }

    /** Copy an existing message without pulling its content into HOMI. */
    public function copyMessage(#[\SensitiveParameter] int $chatId, #[\SensitiveParameter] int $fromChatId, int $messageId): int
    {
        $result = $this->object('copyMessage', ['chat_id' => $chatId, 'from_chat_id' => $fromChatId, 'message_id' => $messageId]);
        $id = $result['message_id'] ?? null;

        if (! is_int($id) || $id <= 0) {
            throw new TelegramException('copyMessage', 'the answer has no positive integer message_id');
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the sent Message
     */
    public function sendMessage(#[\SensitiveParameter] array $params): array
    {
        return $this->object('sendMessage', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string|array{contents: string, filename?: string}>  $files
     * @return array<array-key, mixed> the sent Message
     */
    public function sendPhoto(#[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files = []): array
    {
        return $this->object('sendPhoto', $params, $files);
    }

    /**
     * @param  array<string, mixed>  $params  `rich_message` built by `RichBlocks` (WP-66)
     * @param  array<string, string|array{contents: string, filename?: string}>  $files
     * @return array<array-key, mixed> the sent Message
     */
    public function sendRichMessage(#[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files = []): array
    {
        return $this->object('sendRichMessage', $params, $files);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string|array{contents: string, filename?: string}>  $files
     * @return array<array-key, mixed> the sent Messages
     */
    public function sendMediaGroup(#[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files = []): array
    {
        return $this->object('sendMediaGroup', $params, $files);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string|array{contents: string, filename?: string}>  $files
     * @return array<array-key, mixed> the sent Message
     */
    public function sendSticker(#[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files = []): array
    {
        return $this->object('sendSticker', $params, $files);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the sent Message
     */
    public function sendVenue(#[\SensitiveParameter] array $params): array
    {
        return $this->object('sendVenue', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function deleteMessage(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('deleteMessage', $params);
    }

    /**
     * @param  array<string, mixed>  $params  `text`, or `rich_message` for a rich copy (WP-66)
     * @param  array<string, string|array{contents: string, filename?: string}>  $files  the photos of a `rich_message`
     * @return array<array-key, mixed>|true the edited Message, or `true` for an inline message
     */
    public function editMessageText(#[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files = []): array|bool
    {
        return $this->edited('editMessageText', $params, $files);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>|true the edited Message, or `true` for an inline message
     */
    public function editMessageCaption(#[\SensitiveParameter] array $params): array|bool
    {
        return $this->edited('editMessageCaption', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string|array{contents: string, filename?: string}>  $files
     * @return array<array-key, mixed>|true the edited Message, or `true` for an inline message
     */
    public function editMessageMedia(#[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files = []): array|bool
    {
        return $this->edited('editMessageMedia', $params, $files);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>|true the edited Message, or `true` for an inline message
     */
    public function editMessageReplyMarkup(#[\SensitiveParameter] array $params): array|bool
    {
        return $this->edited('editMessageReplyMarkup', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function answerCallbackQuery(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('answerCallbackQuery', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function setMessageReaction(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('setMessageReaction', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the File, with its `file_path`
     */
    public function getFile(#[\SensitiveParameter] array $params): array
    {
        return $this->object('getFile', $params);
    }

    /**
     * The bytes of a file by the `file_path` of `getFile`; with `$maxBytes`, at most `$maxBytes + 1` of them, the
     * transfer closed there (`TelegramClient::downloadFile()`).
     */
    public function downloadFile(string $filePath, ?int $maxBytes = null): string
    {
        return $this->client->downloadFile($filePath, $maxBytes);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the StickerSet
     */
    public function getStickerSet(#[\SensitiveParameter] array $params): array
    {
        return $this->object('getStickerSet', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function leaveChat(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('leaveChat', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function setMyCommands(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('setMyCommands', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the BotCommands
     */
    public function getMyCommands(#[\SensitiveParameter] array $params = []): array
    {
        return $this->object('getMyCommands', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function deleteMyCommands(#[\SensitiveParameter] array $params = []): bool
    {
        return $this->flag('deleteMyCommands', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function setChatMenuButton(#[\SensitiveParameter] array $params = []): bool
    {
        return $this->flag('setChatMenuButton', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the MenuButton
     */
    public function getChatMenuButton(#[\SensitiveParameter] array $params = []): array
    {
        return $this->object('getChatMenuButton', $params);
    }

    /** @return array<array-key, mixed> the bot's User */
    public function getMe(): array
    {
        return $this->object('getMe', []);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the BotName
     */
    public function getMyName(#[\SensitiveParameter] array $params = []): array
    {
        return $this->object('getMyName', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function setMyName(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('setMyName', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the BotDescription
     */
    public function getMyDescription(#[\SensitiveParameter] array $params = []): array
    {
        return $this->object('getMyDescription', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function setMyDescription(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('setMyDescription', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the BotShortDescription
     */
    public function getMyShortDescription(#[\SensitiveParameter] array $params = []): array
    {
        return $this->object('getMyShortDescription', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function setMyShortDescription(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('setMyShortDescription', $params);
    }

    /** @param  array<string, mixed>  $params */
    public function setMySettings(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('setMySettings', $params);
    }

    /** @param  array<string, mixed>  $params  `url`, `secret_token`, `allowed_updates`, … */
    public function setWebhook(#[\SensitiveParameter] array $params): bool
    {
        return $this->flag('setWebhook', $params);
    }

    /** @return array<array-key, mixed> the WebhookInfo */
    public function getWebhookInfo(): array
    {
        return $this->object('getWebhookInfo', []);
    }

    /** @param  array<string, mixed>  $params */
    public function deleteWebhook(#[\SensitiveParameter] array $params = []): bool
    {
        return $this->flag('deleteWebhook', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the PreparedInlineMessage
     */
    public function savePreparedInlineMessage(#[\SensitiveParameter] array $params): array
    {
        return $this->object('savePreparedInlineMessage', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string|array{contents: string, filename?: string}>  $files
     * @return array<array-key, mixed>
     */
    private function object(string $method, #[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files = []): array
    {
        $result = $this->client->call($method, $params, $files);

        return is_array($result) ? $result : throw new TelegramException($method, 'a result that is not an object or a list');
    }

    /** @param  array<string, mixed>  $params */
    private function flag(string $method, #[\SensitiveParameter] array $params): bool
    {
        $result = $this->client->call($method, $params);

        return is_bool($result) ? $result : throw new TelegramException($method, 'a result that is not true or false');
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string|array{contents: string, filename?: string}>  $files
     * @return array<array-key, mixed>|true
     */
    private function edited(string $method, #[\SensitiveParameter] array $params, #[\SensitiveParameter] array $files = []): array|bool
    {
        $result = $this->client->call($method, $params, $files);

        return is_array($result) || $result === true ? $result : throw new TelegramException($method, 'a result that is not a message or true');
    }
}

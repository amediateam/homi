<?php

namespace App\Telegram\Updates;

use App\Enums\Telegram\UpdateKind;
use App\Services\Identity\TelegramInitDataVerifier;

/**
 * The router's read-only view of one stored update (WP-51): the update as the ledger stored it, redacted by
 * `UpdateRedactor::beforeStore()` (no names, no username, a contact as its phone hash). It reads the kind, the chat,
 * the sender's flags and a command; it never exposes a name, and the router logs none of its values except the update
 * id and the kind.
 *
 * A command is the whole start of a message text: `/` and 1 to 32 characters of `[a-z_]`, then the end, whitespace, or
 * `@` and this bot's username (compared without case). Another bot's username, any other character in the name
 * (`/start2`, a Cyrillic look-alike, upper case) or a command only inside the text make the message plain text.
 *
 * An update sent by a bot (`from.is_bot`) is `Ignored`, and the language tag is read by the initData verifier's rule
 * (`TelegramInitDataVerifier::languageCodeOf()`), so no value longer than `users.language_code` reaches the database.
 */
final class IncomingUpdate
{
    /**
     * The content keys of a message a user wrote or sent (WP-52, section 7 rows 3 and 4); a message with none of them is
     * a service message (`write_access_allowed`, `pinned_message`, …).
     */
    private const array USER_CONTENT = [
        'text', 'photo', 'sticker', 'animation', 'video', 'video_note', 'audio', 'document', 'location', 'venue', 'poll',
        'dice', 'voice', 'contact',
    ];

    private const string COMMAND = '~^/([a-z_]{1,32})(?:@([A-Za-z0-9_]{1,64}))?(?:\s+(.*))?$~sD';

    /** @var array{name: string, payload: string}|null|false false until read */
    private array|null|false $command = false;

    /** @param  array<array-key, mixed>  $update */
    private function __construct(private readonly array $update, private readonly ?string $botUsername) {}

    /** @param  array<array-key, mixed>  $update */
    public static function fromArray(#[\SensitiveParameter] array $update, ?string $botUsername): self
    {
        return new self($update, $botUsername);
    }

    public function kind(): UpdateKind
    {
        if ($this->fromId() === null) {
            return UpdateKind::Ignored;
        }

        // A bot sender is ignored, except a membership update of a group or channel: a group's anonymous admin adds the
        // bot as `GroupAnonymousBot` (`is_bot`), and the group handler must still see it to leave (WP-52, section 7).
        if (($this->from()['is_bot'] ?? false) === true) {
            return is_array($this->update['my_chat_member'] ?? null) && in_array($this->chatType(), ['group', 'supergroup', 'channel'], true)
                ? UpdateKind::ChatMember
                : UpdateKind::Ignored;
        }

        if ($this->callback() !== null) {
            return UpdateKind::Callback;
        }

        if (is_array($this->update['my_chat_member'] ?? null)) {
            return UpdateKind::ChatMember;
        }

        $message = $this->message();

        return match (true) {
            $message === null => UpdateKind::Ignored,
            $this->command() !== null => UpdateKind::Command,
            is_string($message['text'] ?? null) => UpdateKind::Text,
            is_array($message['voice'] ?? null) => UpdateKind::Voice,
            is_array($message['contact'] ?? null) => UpdateKind::Contact,
            default => UpdateKind::OtherMessage,
        };
    }

    public function updateId(): ?int
    {
        return is_int($this->update['update_id'] ?? null) ? $this->update['update_id'] : null;
    }

    /** `private`, `group`, `supergroup` or `channel`; null when the update has no chat (a button of an inline message). */
    public function chatType(): ?string
    {
        $type = $this->chat()['type'] ?? null;

        return is_string($type) ? $type : null;
    }

    public function chatId(): ?int
    {
        $id = $this->chat()['id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /** The message of a message update, or the pressed message of a callback. */
    public function messageId(): ?int
    {
        $message = $this->message() ?? $this->callbackMessage();
        $id = $message['message_id'] ?? null;

        return is_int($id) ? $id : null;
    }

    public function fromId(): ?int
    {
        $id = $this->from()['id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /** The sender's language tag by the rule of the initData verifier (at most eight characters), else null. */
    public function languageCode(): ?string
    {
        return TelegramInitDataVerifier::languageCodeOf($this->from()['language_code'] ?? null);
    }

    public function isPremium(): bool
    {
        return ($this->from()['is_premium'] ?? false) === true;
    }

    /** Whether the sender has a username: the redactor's `has_username` flag, or a username in an unredacted update. */
    public function hasUsername(): bool
    {
        $from = $this->from();

        return ($from['has_username'] ?? false) === true || (is_string($from['username'] ?? null) && $from['username'] !== '');
    }

    /**
     * Whether the message was forwarded: its forward fields, or — in the update as the ledger stored it, where
     * `UpdateRedactor` replaced them (WP-50) — `is_forwarded`.
     */
    public function isForwarded(): bool
    {
        $message = $this->message() ?? [];

        return ($message['is_forwarded'] ?? false) === true
            || isset($message['forward_origin']) || isset($message['forward_from']) || isset($message['forward_from_chat']) || isset($message['forward_date']);
    }

    /** Whether the message was sent through an inline bot (`via_bot`, WP-56 S17). */
    public function viaBot(): bool
    {
        return isset(($this->message() ?? [])['via_bot']);
    }

    /**
     * The shared contact of a message update as the ledger stored it (WP-50; WP-56 S10): whether it is the sender's own
     * (`is_own`: its `user_id` was the sender's id — the id itself is not stored) and the keyed hash of its number
     * (`phone_hmac`, null when it had no digit or is not a hash); null for any other update. The number itself, the
     * contact's name and its Telegram id never reach a handler.
     *
     * @return array{is_own: bool, phone_hmac: string|null}|null
     */
    public function contact(): ?array
    {
        $contact = $this->message()['contact'] ?? null;

        if (! is_array($contact)) {
            return null;
        }

        $hmac = $contact['phone_hmac'] ?? null;

        return [
            'is_own' => ($contact['is_own'] ?? false) === true,
            'phone_hmac' => is_string($hmac) && preg_match('/^[0-9a-f]{64}$/D', $hmac) === 1 ? $hmac : null,
        ];
    }

    /** @return array<array-key, mixed>|null Null only when the ledger stored no cabinet marker. */
    public function cabinetContact(): ?array
    {
        $contact = $this->message()['contact'] ?? null;

        if (! is_array($contact) || ! array_key_exists('cabinet', $contact)) {
            return null;
        }

        return is_array($contact['cabinet']) ? $contact['cabinet'] : [];
    }

    /** The text of a message update, or null. */
    public function text(): ?string
    {
        $text = $this->message()['text'] ?? null;

        return is_string($text) ? $text : null;
    }

    /**
     * The voice of a message update (WP-55, BOT-056): its `file_id`, its duration in seconds, its size in bytes when
     * Telegram gave one, and its MIME type (`audio/ogg` when none was given); null for any other update or a voice
     * without a `file_id`.
     *
     * @return array{file_id: string, duration: int, file_size: int|null, mime_type: string}|null
     */
    public function voice(): ?array
    {
        $voice = $this->message()['voice'] ?? null;

        if (! is_array($voice) || ! is_string($voice['file_id'] ?? null) || $voice['file_id'] === '') {
            return null;
        }

        $mime = $voice['mime_type'] ?? null;

        return [
            'file_id' => $voice['file_id'],
            'duration' => is_int($voice['duration'] ?? null) ? max(0, $voice['duration']) : 0,
            'file_size' => is_int($voice['file_size'] ?? null) ? $voice['file_size'] : null,
            'mime_type' => is_string($mime) && preg_match('~^audio/[a-z0-9.+-]{1,40}$~D', $mime) === 1 ? $mime : 'audio/ogg',
        ];
    }

    /** Whether the message carries something a user wrote or sent (`USER_CONTENT`), not only a service field. */
    public function hasUserContent(): bool
    {
        return array_intersect_key($this->message() ?? [], array_flip(self::USER_CONTENT)) !== [];
    }

    /** The bot's new status in a `my_chat_member` update (`member`, `kicked`, …), else null. */
    public function memberStatus(): ?string
    {
        $status = $this->update['my_chat_member']['new_chat_member']['status'] ?? null;

        return is_string($status) ? $status : null;
    }

    /** Whether the bot's new status in a `my_chat_member` update carries `is_member: true` (a `restricted` member). */
    public function isMember(): bool
    {
        return ($this->update['my_chat_member']['new_chat_member']['is_member'] ?? null) === true;
    }

    /** Whether the pressed message of a callback is a photo (a card sent with its cover, WP-53). */
    public function callbackMessageIsPhoto(): bool
    {
        return is_array($this->callbackMessage()['photo'] ?? null);
    }

    /**
     * Whether the pressed message of a callback is a rich message (WP-66); null when Telegram gave neither its text, its
     * photo nor its blocks (an inaccessible message), so the caller asks the delivered-card log.
     */
    public function callbackMessageIsRich(): ?bool
    {
        $message = $this->callbackMessage() ?? [];

        return match (true) {
            $this->callbackRichMessage() !== null => true,
            isset($message['text']), isset($message['photo']) => false,
            default => null,
        };
    }

    /** @return array<array-key, mixed>|null the `RichMessage` of the pressed message, null when it has none (WP-66) */
    public function callbackRichMessage(): ?array
    {
        $rich = $this->callbackMessage()['rich_message'] ?? null;

        return is_array($rich) ? $rich : null;
    }

    /**
     * The `callback_data` of the pressed message's inline keyboard; null when Telegram gave no keyboard.
     *
     * @return list<string>|null
     */
    public function callbackMessageButtons(): ?array
    {
        $rows = $this->callbackMessage()['reply_markup']['inline_keyboard'] ?? null;

        if (! is_array($rows)) {
            return null;
        }

        $found = [];

        foreach ($rows as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                $data = is_array($button) ? ($button['callback_data'] ?? null) : null;

                if (is_string($data)) {
                    $found[] = $data;
                }
            }
        }

        return $found;
    }

    public function callbackQueryId(): ?string
    {
        $id = $this->callback()['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function callbackData(): ?string
    {
        $data = $this->callback()['data'] ?? null;

        return is_string($data) ? $data : null;
    }

    /**
     * The command of this bot that starts the message text, with the rest of the text trimmed as its payload.
     *
     * @return array{name: string, payload: string}|null
     */
    public function command(): ?array
    {
        if ($this->command !== false) {
            return $this->command;
        }

        $text = $this->message()['text'] ?? null;
        $this->command = null;

        if (is_string($text) && preg_match(self::COMMAND, $text, $match) === 1) {
            $addressee = $match[2] ?? '';

            if ($addressee === '' || ($this->botUsername !== null && strcasecmp($addressee, $this->botUsername) === 0)) {
                $this->command = ['name' => $match[1], 'payload' => trim($match[3] ?? '')];
            }
        }

        return $this->command;
    }

    /** @return array<array-key, mixed>|null */
    private function message(): ?array
    {
        $message = $this->update['message'] ?? null;

        return is_array($message) ? $message : null;
    }

    /** @return array<array-key, mixed>|null */
    private function callback(): ?array
    {
        $callback = $this->update['callback_query'] ?? null;

        return is_array($callback) ? $callback : null;
    }

    /** @return array<array-key, mixed>|null */
    private function callbackMessage(): ?array
    {
        $message = $this->callback()['message'] ?? null;

        return is_array($message) ? $message : null;
    }

    /** @return array<array-key, mixed> */
    private function chat(): array
    {
        $chat = $this->message()['chat'] ?? $this->callbackMessage()['chat'] ?? $this->update['my_chat_member']['chat'] ?? null;

        return is_array($chat) ? $chat : [];
    }

    /** @return array<array-key, mixed> */
    private function from(): array
    {
        $from = $this->message()['from'] ?? $this->callback()['from'] ?? $this->update['my_chat_member']['from'] ?? null;

        return is_array($from) ? $from : [];
    }
}

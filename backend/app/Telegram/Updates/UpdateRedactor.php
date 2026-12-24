<?php

namespace App\Telegram\Updates;

use App\Services\Identity\LocaleResolver;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Support\SupportOperators;

/**
 * What the update ledger keeps of an update (WP-50, KV-TG-003; BR-BOT-055, BR-BOT-081, BR-BOT-085, SEC-REQ-036).
 *
 * `beforeStore()` runs before the insert:
 * - every object that describes a user or a chat (`from`, `chat`, `sender_chat`, `via_bot`, `user`, `sender_user`,
 *   `left_chat_member`, each of `new_chat_members`, at any depth: inside `reply_to_message`, `callback_query.message`,
 *   `my_chat_member`, a `text_mention` entity) is rebuilt from an allow-list — `id`, `type`, `is_bot`, `language_code`,
 *   `is_premium` — plus `has_username`;
 * - the forward fields (`forward_origin`, `forward_from`, `forward_from_chat`, `forward_sender_name`, …) become
 *   `is_forwarded: true`;
 * - a `contact` becomes `{is_own, phone_hmac}`: whether its `user_id` is the id of the message's own `from` (WP-56,
 *   security review S10: no third party's Telegram id is stored) and the number only as its keyed hash — no id, no
 *   name, no vCard;
 * - a last pass drops every name-like key left anywhere (`first_name`, `last_name`, `username`, `title`, `vcard`,
 *   `phone_number`, `new_chat_title`, signatures), so a field this list does not know cannot carry a name into the
 *   ledger.
 *
 * `afterProcessing()` runs when the job has processed the update, and rebuilds it from an allow-list (security review
 * L2): a message keeps its ids, dates, chat, sender, sender chat, the forward and topic flags, its media group and a
 * `kind` naming the content it had (`text`, `photo`, `contact`, …) without the content; a callback keeps `id`, `from`,
 * its message rebuilt the same way, `inline_message_id` and `chat_instance`; a membership change keeps `chat`, `from`,
 * `date` and the old and new member's `status` and `user`. Keyboards, links, invite links, payments, passport data and
 * every other field are gone, whether they were known when this was written or not.
 *
 * An update that failed for good keeps its redacted form, text included, but `withoutAdClick()` takes the click of a
 * Meta ad out of it (WP-63): the row outlives the click.
 *
 * The pepper of the contact hash is read only when `beforeStore()` runs (no pepper, no stored update), so an update
 * that is malformed or of an ignored type is answered without it.
 */
final readonly class UpdateRedactor
{
    /** Keys whose value is one user or chat object. */
    private const array PERSON_KEYS = ['from', 'chat', 'sender_chat', 'via_bot', 'user', 'sender_user', 'sender_business_bot', 'left_chat_member'];

    /** Keys whose value is a list of user objects. */
    private const array PERSON_LIST_KEYS = ['new_chat_members'];

    /** The fields of a user or chat object that are kept. */
    private const array PERSON_FIELDS = ['id', 'type', 'is_bot', 'language_code', 'is_premium'];

    /** The fields that say where a forwarded message came from; replaced by `is_forwarded`. */
    private const array FORWARD_KEYS = ['forward_origin', 'forward_from', 'forward_from_chat', 'forward_from_message_id', 'forward_sender_name', 'forward_signature', 'forward_date'];

    /** Keys never stored, at any depth. */
    private const array BANNED_KEYS = ['first_name', 'last_name', 'username', 'usernames', 'active_usernames', 'title', 'vcard', 'phone_number', 'sender_user_name', 'author_signature', 'forward_signature', 'forward_sender_name', 'bio', 'new_chat_title'];

    /** The update types whose object is a message. */
    private const array MESSAGE_TYPES = ['message', 'edited_message', 'channel_post', 'edited_channel_post', 'business_message', 'edited_business_message'];

    /** The update types whose object is a membership change. */
    private const array MEMBER_TYPES = ['my_chat_member', 'chat_member'];

    /** The integer fields of a processed message, in their order. */
    private const array MESSAGE_INTEGERS = ['message_id', 'message_thread_id', 'date', 'edit_date'];

    /** The user and chat objects of a processed message, in their order. */
    private const array MESSAGE_PERSONS = ['chat', 'from', 'sender_chat'];

    /** The flags of a processed message, in their order. */
    private const array MESSAGE_FLAGS = ['is_topic_message', 'is_automatic_forward', 'has_protected_content'];

    /** The click part of an ad's start payload (`StartPayloadParser`), whatever stands around it. */
    private const string AD_CLICK = '/--c[a-z0-9]{16}/i';

    /** The support bot commands allowed into the ledger payload before processing. */
    private const array SUPPORT_COMMANDS = ['start', 'help', 'close', 'block', 'unblock', 'who'];

    /** The Telegram chat types allowed in a support ledger payload. */
    private const array SUPPORT_CHAT_TYPES = ['private', 'group', 'supergroup', 'channel'];

    /** The `my_chat_member.new_chat_member.status` values allowed in a support ledger payload. */
    private const array SUPPORT_MEMBER_STATUSES = ['creator', 'administrator', 'member', 'restricted', 'left', 'kicked'];

    /** The content keys a message's `kind` is named after: the first of them the message has. */
    private const array KINDS = [
        'text', 'animation', 'audio', 'document', 'paid_media', 'photo', 'sticker', 'story', 'video', 'video_note',
        'voice', 'checklist', 'contact', 'dice', 'game', 'poll', 'venue', 'location', 'invoice', 'successful_payment',
        'refunded_payment', 'passport_data', 'web_app_data', 'users_shared', 'chat_shared', 'write_access_allowed',
        'new_chat_members', 'left_chat_member', 'new_chat_title', 'new_chat_photo', 'delete_chat_photo',
        'group_chat_created', 'supergroup_chat_created', 'channel_chat_created', 'migrate_to_chat_id',
        'migrate_from_chat_id', 'pinned_message', 'giveaway', 'giveaway_winners',
    ];

    /** @param  PhoneHmac|null  $phones  the contact hash; null reads the configured pepper on each `beforeStore()` */
    public function __construct(private ?PhoneHmac $phones = null) {}

    /**
     * @param  array<array-key, mixed>  $update
     * @return array<array-key, mixed>
     *
     * @throws \RuntimeException when the phone pepper is not configured
     */
    public function beforeStore(#[\SensitiveParameter] array $update): array
    {
        return $this->dropBanned($this->redact($update, $this->phones ?? PhoneHmac::fromConfig()));
    }

    /**
     * Allow-listed support payload kept before processing: source ids, closed chat/member enums, reduced locale,
     * message kind and an allow-listed command/argument. Never keeps text, captions, names or file metadata.
     *
     * @param  array<array-key, mixed>  $update
     * @return array{
     *     update_id?: int,
     *     message?: array{
     *         chat?: array{id?: int, type?: string},
     *         message_id?: int,
     *         reply_to_message?: array{message_id: int},
     *         kind: string,
     *         from?: array{language_code: string},
     *         command?: string,
     *         argument?: string,
     *     },
     *     my_chat_member?: array{
     *         chat?: array{id?: int, type?: string},
     *         new_chat_member?: array{status: string},
     *     },
     * }
     */
    public function beforeSupportStore(#[\SensitiveParameter] array $update, string $type, ?string $username): array
    {
        if ($type !== 'message') {
            return $this->supportMetadata($update, $type, fromStored: false);
        }

        $out = is_int($update['update_id'] ?? null) ? ['update_id' => $update['update_id']] : [];
        $source = is_array($update['message'] ?? null) ? $update['message'] : [];
        $message = $this->supportMessageMetadata($source, fromStored: false);
        $languageCode = is_array($source['from'] ?? null) ? ($source['from']['language_code'] ?? null) : null;

        if (is_string($languageCode) && trim($languageCode) !== '') {
            $message['from'] = ['language_code' => LocaleResolver::fromLanguageCode($languageCode)->value];
        }

        $command = IncomingUpdate::fromArray($update, $username)->command();

        if ($command !== null && in_array($command['name'], self::SUPPORT_COMMANDS, true)) {
            $message['command'] = $command['name'];

            if ($command['name'] === 'start' && preg_match('/^l_[1-9][0-9]{0,18}$/D', $command['payload']) === 1
                && filter_var(substr($command['payload'], 2), FILTER_VALIDATE_INT) !== false) {
                $message['argument'] = $command['payload'];
            }

            if ($command['name'] === 'unblock' && ($message['chat']['type'] ?? null) === 'private'
                && in_array($message['chat']['id'] ?? null, SupportOperators::configured(), true)
                && preg_match('/^t_[1-9][0-9]{0,18}$/D', $command['payload']) === 1
                && filter_var(substr($command['payload'], 2), FILTER_VALIDATE_INT) !== false) {
                $message['argument'] = $command['payload'];
            }
        }

        $out['message'] = $message;

        return $out;
    }

    /**
     * After support processing (or closure of an abandoned row), strips command, argument and language_code while
     * preserving the non-PII ids, closed enums and stored kind.
     *
     * @param  array<array-key, mixed>  $update
     * @return array{
     *     update_id?: int,
     *     message?: array{
     *         chat?: array{id?: int, type?: string},
     *         message_id?: int,
     *         reply_to_message?: array{message_id: int},
     *         kind: string,
     *     },
     *     my_chat_member?: array{
     *         chat?: array{id?: int, type?: string},
     *         new_chat_member?: array{status: string},
     *     },
     * }
     */
    public function afterSupportProcessing(#[\SensitiveParameter] array $update, string $type): array
    {
        return $this->supportMetadata($update, $type, fromStored: true);
    }

    /**
     * Extracts the allow-listed metadata common to support updates before and after processing.
     *
     * @param  array<array-key, mixed>  $update
     * @return array{
     *     update_id?: int,
     *     message?: array{
     *         chat?: array{id?: int, type?: string},
     *         message_id?: int,
     *         reply_to_message?: array{message_id: int},
     *         kind: string,
     *     },
     *     my_chat_member?: array{
     *         chat?: array{id?: int, type?: string},
     *         new_chat_member?: array{status: string},
     *     },
     * }
     */
    private function supportMetadata(#[\SensitiveParameter] array $update, string $type, bool $fromStored): array
    {
        $out = is_int($update['update_id'] ?? null) ? ['update_id' => $update['update_id']] : [];

        if ($type === 'message') {
            $source = is_array($update['message'] ?? null) ? $update['message'] : [];
            $out['message'] = $this->supportMessageMetadata($source, $fromStored);

            return $out;
        }

        if ($type === 'my_chat_member') {
            $source = is_array($update['my_chat_member'] ?? null) ? $update['my_chat_member'] : [];
            $out['my_chat_member'] = $this->supportMemberMetadata($source);
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @return array{
     *     chat?: array{id?: int, type?: string},
     *     message_id?: int,
     *     reply_to_message?: array{message_id: int},
     *     kind: string,
     * }
     */
    private function supportMessageMetadata(array $source, bool $fromStored): array
    {
        $metadata = [];
        $chat = $this->supportChat($source);

        if ($chat !== []) {
            $metadata['chat'] = $chat;
        }

        $messageId = $source['message_id'] ?? null;

        if (is_int($messageId) && $messageId > 0) {
            $metadata['message_id'] = $messageId;
        }

        $replyId = is_array($source['reply_to_message'] ?? null) ? ($source['reply_to_message']['message_id'] ?? null) : null;

        if (is_int($replyId) && $replyId > 0) {
            $metadata['reply_to_message'] = ['message_id' => $replyId];
        }

        $metadata['kind'] = $fromStored ? $this->storedSupportKind($source) : $this->kindOf($source);

        return $metadata;
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @return array{
     *     chat?: array{id?: int, type?: string},
     *     new_chat_member?: array{status: string},
     * }
     */
    private function supportMemberMetadata(array $source): array
    {
        $metadata = [];
        $chat = $this->supportChat($source);

        if ($chat !== []) {
            $metadata['chat'] = $chat;
        }

        $status = is_array($source['new_chat_member'] ?? null) ? ($source['new_chat_member']['status'] ?? null) : null;

        if (is_string($status) && in_array($status, self::SUPPORT_MEMBER_STATUSES, true)) {
            $metadata['new_chat_member'] = ['status' => $status];
        }

        return $metadata;
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @return array{id?: int, type?: string}
     */
    private function supportChat(array $source): array
    {
        $rawChat = is_array($source['chat'] ?? null) ? $source['chat'] : [];
        $chat = [];

        if (is_int($rawChat['id'] ?? null)) {
            $chat['id'] = $rawChat['id'];
        }

        $chatType = $rawChat['type'] ?? null;

        if (is_string($chatType) && in_array($chatType, self::SUPPORT_CHAT_TYPES, true)) {
            $chat['type'] = $chatType;
        }

        return $chat;
    }

    /**
     * Resolves the stored kind of an already-redacted support message payload without letting unredacted keys vanish.
     *
     * @param  array<array-key, mixed>  $source
     */
    private function storedSupportKind(array $source): string
    {
        $detected = $this->kindOf($source);

        if ($detected !== 'other') {
            return $detected;
        }

        $kind = $source['kind'] ?? null;

        return is_string($kind) && in_array($kind, self::KINDS, true) ? $kind : 'other';
    }

    /**
     * @param  array<array-key, mixed>  $update
     * @return array<array-key, mixed>
     */
    public function afterProcessing(#[\SensitiveParameter] array $update): array
    {
        $out = [];

        foreach ($update as $key => $value) {
            if ($key === 'update_id') {
                if (is_int($value)) {
                    $out['update_id'] = $value;
                }

                continue;
            }

            if (! is_string($key) || ! is_array($value)) {
                continue;
            }

            $out[$key] = match (true) {
                in_array($key, self::MESSAGE_TYPES, true) => $this->processedMessage($value),
                $key === 'callback_query' => $this->processedCallback($value),
                in_array($key, self::MEMBER_TYPES, true) => $this->processedMember($value),
                default => [],
            };
        }

        return $out;
    }

    /**
     * The update without the click part of an ad link's start payload, in any of its strings (the text of `/start`, a
     * quoted message, the address of a link): what a failed row of the main bot keeps.
     *
     * @param  array<array-key, mixed>  $update
     * @return array<array-key, mixed>
     */
    public function withoutAdClick(#[\SensitiveParameter] array $update): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_array($value) => $this->withoutAdClick($value),
            is_string($value) => preg_replace(self::AD_CLICK, '', $value) ?? '',
            default => $value,
        }, $update);
    }

    /**
     * @param  array<array-key, mixed>  $message
     * @return array<string, mixed>
     */
    private function processedMessage(array $message): array
    {
        $out = [];

        foreach (self::MESSAGE_INTEGERS as $key) {
            if (is_int($message[$key] ?? null)) {
                $out[$key] = $message[$key];
            }
        }

        foreach (self::MESSAGE_PERSONS as $key) {
            if (is_array($message[$key] ?? null)) {
                $out[$key] = $this->person($message[$key]);
            }
        }

        if (($message['is_forwarded'] ?? false) === true || array_intersect_key($message, array_flip(self::FORWARD_KEYS)) !== []) {
            $out['is_forwarded'] = true;
        }

        foreach (self::MESSAGE_FLAGS as $key) {
            if (is_bool($message[$key] ?? null)) {
                $out[$key] = $message[$key];
            }
        }

        if (is_string($message['media_group_id'] ?? null)) {
            $out['media_group_id'] = $message['media_group_id'];
        }

        $out['kind'] = $this->kindOf($message);

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $callback
     * @return array<string, mixed>
     */
    private function processedCallback(array $callback): array
    {
        $out = [];

        if (is_string($callback['id'] ?? null)) {
            $out['id'] = $callback['id'];
        }

        if (is_array($callback['from'] ?? null)) {
            $out['from'] = $this->person($callback['from']);
        }

        if (is_array($callback['message'] ?? null)) {
            $out['message'] = $this->processedMessage($callback['message']);
        }

        foreach (['inline_message_id', 'chat_instance'] as $key) {
            if (is_string($callback[$key] ?? null)) {
                $out[$key] = $callback[$key];
            }
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $change
     * @return array<string, mixed>
     */
    private function processedMember(array $change): array
    {
        $out = [];

        foreach (['chat', 'from'] as $key) {
            if (is_array($change[$key] ?? null)) {
                $out[$key] = $this->person($change[$key]);
            }
        }

        if (is_int($change['date'] ?? null)) {
            $out['date'] = $change['date'];
        }

        foreach (['old_chat_member', 'new_chat_member'] as $key) {
            $member = $change[$key] ?? null;

            if (is_array($member)) {
                $out[$key] = array_filter([
                    'status' => is_string($member['status'] ?? null) ? $member['status'] : null,
                    'user' => is_array($member['user'] ?? null) ? $this->person($member['user']) : null,
                ], fn (mixed $value): bool => $value !== null);
            }
        }

        return $out;
    }

    /** @param  array<array-key, mixed>  $message */
    private function kindOf(array $message): string
    {
        foreach (array_keys($message) as $key) {
            if (in_array($key, self::KINDS, true)) {
                return (string) $key;
            }
        }

        return 'other';
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private function redact(#[\SensitiveParameter] array $node, PhoneHmac $phones): array
    {
        $out = [];
        $forwarded = false;

        foreach ($node as $key => $value) {
            if (in_array($key, self::FORWARD_KEYS, true)) {
                $forwarded = true;

                continue;
            }

            if (! is_array($value)) {
                $out[$key] = $value;

                continue;
            }

            $out[$key] = match (true) {
                in_array($key, self::PERSON_KEYS, true) => $this->person($value),
                in_array($key, self::PERSON_LIST_KEYS, true) => array_map(fn (mixed $item): mixed => is_array($item) ? $this->person($item) : null, $value),
                $key === 'contact' => $this->contact($value, $phones, is_array($node['from'] ?? null) ? ($node['from']['id'] ?? null) : null),
                default => $this->redact($value, $phones),
            };
        }

        if ($forwarded) {
            $out['is_forwarded'] = true;
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $person
     * @return array<string, mixed>
     */
    private function person(array $person): array
    {
        $kept = array_intersect_key($person, array_flip(self::PERSON_FIELDS));
        $kept = array_filter($kept, fn (mixed $value): bool => is_scalar($value));
        $kept['has_username'] = ($person['has_username'] ?? false) === true || (is_string($person['username'] ?? null) && $person['username'] !== '');

        return $kept;
    }

    /**
     * @param  array<array-key, mixed>  $contact
     * @return array{is_own: bool, phone_hmac: string|null}
     */
    private function contact(#[\SensitiveParameter] array $contact, PhoneHmac $phones, mixed $fromId): array
    {
        $e164 = PhoneHmac::normalise(is_string($contact['phone_number'] ?? null) ? $contact['phone_number'] : '');

        return [
            'is_own' => is_int($contact['user_id'] ?? null) && is_int($fromId) && $contact['user_id'] === $fromId,
            'phone_hmac' => $e164 === '' ? null : $phones->hashNormalised($e164),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private function dropBanned(array $node): array
    {
        foreach ($node as $key => $value) {
            if (in_array($key, self::BANNED_KEYS, true)) {
                unset($node[$key]);
            } elseif (is_array($value)) {
                $node[$key] = $this->dropBanned($value);
            }
        }

        return $node;
    }
}

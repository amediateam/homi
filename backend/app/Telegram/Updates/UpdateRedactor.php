<?php

namespace App\Telegram\Updates;

use App\Services\Telegram\PhoneHmac;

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
 * - a `contact` becomes `{user_id, phone_hmac}`: the number only as its keyed hash, no name, no vCard;
 * - a last pass drops every name-like key left anywhere (`first_name`, `last_name`, `username`, `title`, `vcard`,
 *   `phone_number`, `new_chat_title`, signatures), so a field this list does not know cannot carry a name into the
 *   ledger.
 *
 * `afterProcessing()` runs when the job has processed the update: it removes the texts, captions, entities, media,
 * places, contacts, replies and link previews at any depth and the callback's `data`. Ids, types and dates stay.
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

    /** What the processed update loses, at any depth. */
    private const array CONTENT_KEYS = [
        'text', 'caption', 'entities', 'caption_entities', 'voice', 'audio', 'contact', 'location', 'venue',
        'reply_to_message', 'photo', 'document', 'sticker', 'video', 'video_note', 'animation',
        'quote', 'external_reply', 'pinned_message', 'poll', 'web_app_data', 'link_preview_options',
    ];

    public function __construct(private PhoneHmac $phones) {}

    /**
     * @param  array<array-key, mixed>  $update
     * @return array<array-key, mixed>
     */
    public function beforeStore(#[\SensitiveParameter] array $update): array
    {
        return $this->dropBanned($this->redact($update));
    }

    /**
     * @param  array<array-key, mixed>  $update
     * @return array<array-key, mixed>
     */
    public function afterProcessing(#[\SensitiveParameter] array $update): array
    {
        $update = $this->dropContent($update);

        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            unset($update['callback_query']['data']);
        }

        return $update;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private function redact(array $node): array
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
                $key === 'contact' => $this->contact($value),
                default => $this->redact($value),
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
        $kept['has_username'] = is_string($person['username'] ?? null) && $person['username'] !== '';

        return $kept;
    }

    /**
     * @param  array<array-key, mixed>  $contact
     * @return array{user_id: int|null, phone_hmac: string|null}
     */
    private function contact(#[\SensitiveParameter] array $contact): array
    {
        $phone = is_string($contact['phone_number'] ?? null) ? $contact['phone_number'] : '';

        return [
            'user_id' => is_int($contact['user_id'] ?? null) ? $contact['user_id'] : null,
            'phone_hmac' => PhoneHmac::normalise($phone) === '' ? null : $this->phones->hash($phone),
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

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private function dropContent(array $node): array
    {
        foreach ($node as $key => $value) {
            if (in_array($key, self::CONTENT_KEYS, true)) {
                unset($node[$key]);
            } elseif (is_array($value)) {
                $node[$key] = $this->dropContent($value);
            }
        }

        return $node;
    }
}

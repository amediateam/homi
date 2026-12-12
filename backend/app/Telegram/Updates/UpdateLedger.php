<?php

namespace App\Telegram\Updates;

use App\Casts\EncryptedJsonPayload;
use App\Enums\Telegram\UpdateKind;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Owner\PersonalWrites;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The update ledger (WP-50, KV-TG-002, SEC-REQ-009): one row per (`bot_id`, `update_id`), so one update has one effect
 * however often Telegram delivers it.
 *
 * `accept()` ignores a type outside `telegram.webhook.allowed_updates`; otherwise it redacts the update
 * (`UpdateRedactor::beforeStore()`), encrypts it with the ledger key (`EncryptedJsonPayload::seal()`), and inserts it
 * with `insertOrIgnore` on the unique pair. For a private contact (WP-88), the winning insert, the cabinet
 * interception and any outcome marker are committed together. The request whose insert wrote the row queues the job, after the commit;
 * every other delivery is a `Duplicate`, which queues the job again only while the row is still `received`. An
 * exception (a missing token, key or pepper, a database that does not answer) is not caught: the webhook answers 5xx
 * and Telegram delivers the update again later. A failed query is rethrown by `PersonalWrites` with its placeholders
 * only, because its bindings hold Telegram ids.
 *
 * Counts `telegram_updates_processed_total{type,result}` with `ignored` (a type outside the list) and `duplicate` (a
 * repeated delivery), after the decision is made; the job counts `done`, `ignored` and `failed`. The `type` label is
 * the update's type when it is a Bot API update type (`TYPES`), else `other`: the key comes from the request body, and
 * no request decides the labels of a metric.
 */
final readonly class UpdateLedger
{
    /** The update types of the Bot API (the fields of `Update`); any other key is labelled `other`. */
    public const array TYPES = [
        'message', 'edited_message', 'channel_post', 'edited_channel_post', 'business_connection', 'business_message',
        'edited_business_message', 'deleted_business_messages', 'message_reaction', 'message_reaction_count',
        'inline_query', 'chosen_inline_result', 'callback_query', 'shipping_query', 'pre_checkout_query',
        'purchased_paid_media', 'poll', 'poll_answer', 'my_chat_member', 'chat_member', 'chat_join_request', 'chat_boost',
        'removed_chat_boost',
    ];

    public function __construct(
        private TelegramBotIdentity $bot,
        private UpdateRedactor $redactor,
        private BotMetrics $metrics,
        private ContactInterceptor $contacts,
    ) {}

    /**
     * @param  array<array-key, mixed>  $update  a decoded update with a positive integer `update_id`
     *
     * @throws InvalidArgumentException when the update has no positive integer `update_id`
     * @throws RuntimeException when the bot token, the ledger key or the phone pepper is not configured
     */
    public function accept(#[\SensitiveParameter] array $update): LedgerResult
    {
        $updateId = $update['update_id'] ?? null;

        if (! is_int($updateId) || $updateId <= 0) {
            throw new InvalidArgumentException('An update has a positive integer update_id.');
        }

        $botId = $this->bot->id();

        if ($botId === 0) {
            throw new RuntimeException('The bot token (TELEGRAM_BOT_TOKEN) is not configured: the ledger cannot key an update.');
        }

        $type = self::typeOf($update);

        if ($type === null || ! in_array($type, self::allowedTypes(), true)) {
            $this->count($type, 'ignored');

            return LedgerResult::Ignored;
        }

        $now = now();
        $row = [
            'bot_id' => $botId,
            'update_id' => $updateId,
            'update_type' => $type,
            'chat_id' => self::chatOf($type, $update),
            'from_user_id' => self::senderOf($type, $update),
            'status' => TelegramUpdateStatus::Received->value,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $contact = $type === 'message' ? ($update['message']['contact'] ?? null) : null;

        if (is_array($contact) && ($update['message']['chat']['type'] ?? null) === 'private' && $row['from_user_id'] !== null
            && $row['from_user_id'] > 0 && $row['from_user_id'] === $row['chat_id']) {
            $inserted = $this->acceptContact($row, $update, $contact, $row['from_user_id']);
        } else {
            $inserted = $this->insert($row, $this->redactor->beforeStore($update));
        }

        if ($inserted === 0) {
            $this->requeueIfWaiting($botId, $updateId);
            $this->count($type, 'duplicate');

            return LedgerResult::Duplicate;
        }

        ProcessTelegramUpdateJob::dispatch($botId, $updateId)->afterCommit();

        return LedgerResult::Stored;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<array-key, mixed>  $update
     * @param  array<array-key, mixed>  $contact
     */
    private function acceptContact(array $row, #[\SensitiveParameter] array $update, #[\SensitiveParameter] array $contact, int $sender): int
    {
        $e164 = PhoneHmac::normalise(is_string($contact['phone_number'] ?? null) ? $contact['phone_number'] : '');

        try {
            $payload = $this->redactor->beforeStore($update, $e164);
            $incoming = IncomingUpdate::fromArray($payload, null);
            $contactId = $contact['user_id'] ?? null;
            if (! is_int($contactId) || ($contactId === $sender && ($incoming->isForwarded() || $incoming->viaBot()))) {
                $contactId = null;
            }

            if ($incoming->kind() !== UpdateKind::Contact) {
                return $this->insert($row, $payload);
            }

            [$inserted, $result] = PersonalWrites::run(fn (): array => DB::transaction(
                fn (): array => $this->insertContact($row, $payload, $sender, $contactId, $e164),
            ));
        } finally {
            unset($e164);
        }

        if ($inserted === 1) {
            $this->metrics->increment('cabinet_contact_total', ['result' => $result->result ?? 'no_window']);

            if ($result?->seconds !== null) {
                $this->metrics->gauge('cabinet_contact_seconds', $result->seconds);
            }
        }

        return $inserted;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<array-key, mixed>  $payload
     * @return array{int, CabinetContactResult|null}
     */
    private function insertContact(array $row, array $payload, int $sender, #[\SensitiveParameter] ?int $contactId, #[\SensitiveParameter] string $e164): array
    {
        $inserted = $this->insert($row, $payload);

        if ($inserted === 0) {
            return [0, null];
        }

        $result = $this->contacts->intercept($sender, $contactId, $e164);

        if ($result !== null) {
            $payload['message']['contact']['cabinet'] = $result->marker();
            TelegramUpdate::query()->where('bot_id', $row['bot_id'])->where('update_id', $row['update_id'])
                ->update(['payload' => EncryptedJsonPayload::seal($payload)]);
        }

        return [1, $result];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<array-key, mixed>  $payload
     */
    private function insert(array $row, array $payload): int
    {
        $row['payload'] = EncryptedJsonPayload::seal($payload);

        return PersonalWrites::run(fn (): int => TelegramUpdate::query()->insertOrIgnore($row));
    }

    /**
     * A repeated delivery of a row that is still `received` queues its job again (security review L1): the first
     * delivery's insert may have committed while its dispatch threw or its process died, and Telegram, which saw a 5xx,
     * delivers the update again. The row is re-armed — `created_at` becomes now — because the new job has ten minutes of
     * its own: `telegram:close-abandoned` and the per-chat wait count from `created_at`, and must not give the row up
     * while that job can still run (re-review L3). A second job of a row that does have one is harmless: the claim lets
     * one run at a time, and a failing job leaves a row another has claimed. A row that is `processing`, `done` or
     * `failed` gets nothing.
     */
    private function requeueIfWaiting(int $botId, int $updateId): void
    {
        $rearmed = PersonalWrites::run(fn (): int => TelegramUpdate::query()
            ->where('bot_id', $botId)
            ->where('update_id', $updateId)
            ->where('status', TelegramUpdateStatus::Received->value)
            ->update(['created_at' => now(), 'updated_at' => now()]));

        if ($rearmed === 1) {
            ProcessTelegramUpdateJob::dispatch($botId, $updateId)->afterCommit();
        }
    }

    /** The `type` label of an update type: the type when the Bot API knows it, else `other`. */
    public static function typeLabel(?string $type): string
    {
        return $type !== null && in_array($type, self::TYPES, true) ? $type : 'other';
    }

    private function count(?string $type, string $result): void
    {
        $this->metrics->increment('telegram_updates_processed_total', ['type' => self::typeLabel($type), 'result' => $result]);
    }

    /**
     * The update's type: its first key other than `update_id`.
     *
     * @param  array<array-key, mixed>  $update
     */
    public static function typeOf(#[\SensitiveParameter] array $update): ?string
    {
        foreach (array_keys($update) as $key) {
            if ($key !== 'update_id') {
                return is_string($key) && strlen($key) <= 32 ? $key : null;
            }
        }

        return null;
    }

    /**
     * The chat the update belongs to: `message.chat.id`, `callback_query.message.chat.id` or `my_chat_member.chat.id`.
     *
     * @param  array<array-key, mixed>  $update
     */
    public static function chatOf(string $type, #[\SensitiveParameter] array $update): ?int
    {
        $chat = match ($type) {
            'message', 'my_chat_member' => $update[$type]['chat']['id'] ?? null,
            'callback_query' => $update['callback_query']['message']['chat']['id'] ?? null,
            default => null,
        };

        return is_int($chat) ? $chat : null;
    }

    /**
     * The Telegram id of the user the update comes from: `from.id` of its message, callback or membership change.
     *
     * @param  array<array-key, mixed>  $update
     */
    public static function senderOf(string $type, #[\SensitiveParameter] array $update): ?int
    {
        $sender = in_array($type, ['message', 'callback_query', 'my_chat_member'], true) ? ($update[$type]['from']['id'] ?? null) : null;

        return is_int($sender) ? $sender : null;
    }

    /** @return list<string> */
    private static function allowedTypes(): array
    {
        $types = Config::get('telegram.webhook.allowed_updates');

        return is_array($types) ? array_values(array_filter($types, is_string(...))) : [];
    }
}

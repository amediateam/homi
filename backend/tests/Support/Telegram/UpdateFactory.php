<?php

namespace Tests\Support\Telegram;

use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Testing\TestResponse;

/**
 * Builds Telegram updates as the Bot API delivers them to the webhook (WP-50, KV-QA-003), and posts them with the test
 * secret to the test hook host of `phpunit.xml`. Everything is synthetic: user ids start at 10 000 001, the default
 * contact number is `+998000000001`, and the names exist only so that the redaction has something to remove.
 *
 * One instance is one conversation: its `update_id` rises with every update it builds, and `fromUser()` / `inGroup()`
 * set the sender and the chat of the updates that follow.
 */
final class UpdateFactory
{
    /** The `TELEGRAM_WEBHOOK_SECRET` of `phpunit.xml`. */
    public const string SECRET = 'test-webhook-secret-0123456789-ABCDEFGHIJ';

    /** The synthetic support bot id for support webhook tests. */
    public const int SUPPORT_BOT_ID = 987654321;

    /** The synthetic support token for support webhook tests. */
    public const string SUPPORT_TOKEN = '987654321:TEST-homi-support-token';

    /** The synthetic support secret for support webhook tests (no run of 7 digits). */
    public const string SUPPORT_SECRET = 'support-webhook-synthetic-secret-ABCDEF';

    /** The synthetic support webhook URL for support webhook tests. */
    public const string SUPPORT_URL = 'https://hook.homi.test/telegram/support/webhook';

    /** The host of the `TELEGRAM_WEBHOOK_URL` of `phpunit.xml`. */
    public const string HOST = 'hook.homi.test';

    public const string PATH = '/telegram/webhook';

    /** The first synthetic Telegram user id. */
    public const int FIRST_USER_ID = 10_000_001;

    /** The synthetic number of `contact()`. */
    public const string PHONE = '+998000000001';

    /** The synthetic group of `inGroup()`. */
    public const int GROUP_ID = -1_000_000_001;

    private int $updateId;

    private int $messageId = 1;

    private int $date;

    /** @var array<string, mixed> */
    private array $user;

    private ?int $groupId = null;

    private string $groupType = 'supergroup';

    public function __construct(int $firstUpdateId = 500_000_001, ?int $date = null)
    {
        $this->updateId = $firstUpdateId;
        $this->date = $date ?? 1_790_000_000;
        $this->fromUser();
    }

    /** Sets the sender of the updates that follow (a private chat with that user unless `inGroup()`). */
    public function fromUser(int $id = self::FIRST_USER_ID, string $languageCode = 'ru', ?string $username = null, bool $premium = false): self
    {
        $this->user = array_filter([
            'id' => $id,
            'is_bot' => false,
            'first_name' => 'Synthetic',
            'last_name' => 'Tester',
            'username' => $username,
            'language_code' => $languageCode,
            'is_premium' => $premium ?: null,
        ], fn (mixed $value): bool => $value !== null);

        return $this;
    }

    /**
     * Makes the current sender a known user, as his first message would (`UserResolver::fromBotUpdate()`): a button
     * pressed by a Telegram id no user has makes no user since WP-56 (security review S13), so a test that starts with a
     * press needs the user first.
     */
    public function known(): User
    {
        return app(UserResolver::class)->fromBotUpdate((int) $this->user['id'], is_string($this->user['language_code'] ?? null) ? $this->user['language_code'] : null, ($this->user['is_premium'] ?? false) === true, isset($this->user['username']));
    }

    /** The updates that follow come from a group chat instead of the private chat. */
    public function inGroup(int $groupId = self::GROUP_ID, string $type = 'supergroup'): self
    {
        $this->groupId = $groupId;
        $this->groupType = $type;

        return $this;
    }

    /** @return array<string, mixed> */
    public function command(string $command = '/start', ?string $payload = null): array
    {
        $text = $payload === null ? $command : $command.' '.$payload;

        return $this->message([
            'text' => $text,
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => strlen($command)]],
        ]);
    }

    /** @return array<string, mixed> */
    public function text(string $text = 'Synthetic message text'): array
    {
        return $this->message(['text' => $text]);
    }

    /** @return array<string, mixed> */
    public function callback(string $data = 'noop:1', ?int $messageId = null): array
    {
        return $this->update('callback_query', [
            'id' => (string) ($this->updateId * 10),
            'from' => $this->user,
            'message' => [
                'message_id' => $messageId ?? $this->messageId++,
                'from' => ['id' => 900_000_001, 'is_bot' => true, 'first_name' => 'HOMI', 'username' => 'homi_test_bot'],
                'chat' => $this->chat(),
                'date' => $this->date,
                'text' => 'A message of the bot with a button',
            ],
            'chat_instance' => '-1234567890123456789',
            'data' => $data,
        ]);
    }

    /**
     * A callback of a button under an inline message (sent through inline mode): it has no `message`, so no chat.
     *
     * @return array<string, mixed>
     */
    public function inlineCallback(string $data = 'noop:1'): array
    {
        return $this->update('callback_query', [
            'id' => (string) ($this->updateId * 10),
            'from' => $this->user,
            'inline_message_id' => 'synthetic-inline-message-'.$this->updateId,
            'chat_instance' => '-1234567890123456780',
            'data' => $data,
        ]);
    }

    /**
     * A contact shared through the `request_contact` button: it belongs to the sender unless `$userId` says otherwise.
     *
     * @return array<string, mixed>
     */
    public function contact(?int $userId = null, string $phone = self::PHONE): array
    {
        return $this->message(['contact' => [
            'phone_number' => $phone,
            'first_name' => 'Synthetic',
            'last_name' => 'Contact',
            'user_id' => $userId ?? $this->user['id'],
            'vcard' => "BEGIN:VCARD\nFN:Synthetic Contact\nTEL:{$phone}\nEND:VCARD",
        ]]);
    }

    /**
     * Someone else's contact forwarded by the sender, with a named origin.
     *
     * @return array<string, mixed>
     */
    public function forwardedContact(string $phone = '+998000000002'): array
    {
        $owner = ['id' => self::FIRST_USER_ID + 500, 'is_bot' => false, 'first_name' => 'Forwarded', 'last_name' => 'Owner', 'username' => 'forwarded_owner'];

        return $this->message([
            'forward_origin' => ['type' => 'user', 'date' => $this->date - 60, 'sender_user' => $owner],
            'forward_from' => $owner,
            'forward_date' => $this->date - 60,
            'contact' => ['phone_number' => $phone, 'first_name' => 'Forwarded', 'last_name' => 'Owner', 'user_id' => $owner['id']],
        ]);
    }

    /** @return array<string, mixed> */
    public function voice(): array
    {
        return $this->message(['voice' => ['file_id' => 'synthetic-voice-file', 'file_unique_id' => 'v1', 'duration' => 3, 'mime_type' => 'audio/ogg']]);
    }

    /**
     * A service message: the user let the bot write to him from the Mini App (`requestWriteAccess`, TMA-033).
     *
     * @return array<string, mixed>
     */
    public function writeAccessAllowed(): array
    {
        return $this->message(['write_access_allowed' => ['from_request' => true]]);
    }

    /** @return array<string, mixed> */
    public function photo(?string $caption = null): array
    {
        return $this->message(array_filter([
            'photo' => [['file_id' => 'synthetic-photo-file', 'file_unique_id' => 'p1', 'width' => 90, 'height' => 90]],
            'caption' => $caption,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * A message with the given content fields (`['sticker' => […]]`, `['pinned_message' => […]]`), for the kinds that
     * have no helper of their own.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function content(array $fields): array
    {
        return $this->message($fields);
    }

    /**
     * The bot's own membership changed. `$isMember` is the `is_member` flag of a `restricted` status; `$anonymous` makes
     * the sender a group's anonymous admin (`GroupAnonymousBot`, `is_bot: true`).
     *
     * @return array<string, mixed>
     */
    public function myChatMember(string $status = 'kicked', ?bool $isMember = null, bool $anonymous = false): array
    {
        $bot = ['id' => 900_000_001, 'is_bot' => true, 'first_name' => 'HOMI', 'username' => 'homi_test_bot'];
        $from = $anonymous ? ['id' => 1_087_968_824, 'is_bot' => true, 'first_name' => 'Group', 'username' => 'GroupAnonymousBot'] : $this->user;

        return $this->update('my_chat_member', [
            'chat' => $this->chat(),
            'from' => $from,
            'date' => $this->date,
            'old_chat_member' => ['status' => 'member', 'user' => $bot],
            'new_chat_member' => ['status' => $status, 'user' => $bot] + ($status === 'kicked' ? ['until_date' => 0] : [])
                + ($isMember === null ? [] : ['is_member' => $isMember]),
        ]);
    }

    /** @return array<string, mixed> */
    public function editedMessage(string $text = 'Synthetic edited text'): array
    {
        return $this->update('edited_message', $this->messageBody(['text' => $text, 'edit_date' => $this->date + 5]));
    }

    /** @return array<string, mixed> */
    public function inlineQuery(string $query = 'synthetic'): array
    {
        return $this->update('inline_query', ['id' => (string) $this->updateId, 'from' => $this->user, 'query' => $query, 'offset' => '']);
    }

    /** @return array<string, mixed> */
    public function chatMember(string $status = 'member'): array
    {
        return $this->update('chat_member', [
            'chat' => $this->chat(),
            'from' => $this->user,
            'date' => $this->date,
            'old_chat_member' => ['status' => 'left', 'user' => $this->user],
            'new_chat_member' => ['status' => $status, 'user' => $this->user],
        ]);
    }

    /**
     * Posts an update to the webhook as Telegram does: JSON, the secret header, the hook host. A null secret sends no
     * header. A raw string body, or a `Content-Type` header, is sent without a `Content-Length`.
     *
     * @param  array<array-key, mixed>|string  $update  an update, any JSON value, or a raw body
     * @param  array<string, string>  $headers
     */
    public function post(array|string $update, ?string $secret = self::SECRET, string $host = self::HOST, array $headers = []): TestResponse
    {
        return $this->postTo(self::PATH, $update, $secret, $host, $headers);
    }

    /**
     * @param  array<array-key, mixed>|string  $update
     * @param  array<string, string>  $headers
     */
    public function postSupport(array|string $update, ?string $secret = self::SUPPORT_SECRET, string $host = self::HOST, array $headers = []): TestResponse
    {
        return $this->postTo(TelegramBotIdentity::SUPPORT_PATH, $update, $secret, $host, $headers);
    }

    /**
     * @param  array<array-key, mixed>|string  $update
     * @param  array<string, string>  $headers
     */
    private function postTo(string $path, array|string $update, ?string $secret, string $host, array $headers): TestResponse
    {
        $headers = array_merge($secret === null ? [] : ['X-Telegram-Bot-Api-Secret-Token' => $secret], $headers);
        $url = 'https://'.$host.$path;

        if (is_string($update) || isset($headers['Content-Type'])) {
            $server = ['CONTENT_TYPE' => $headers['Content-Type'] ?? 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            unset($headers['Content-Type']);

            foreach ($headers as $name => $value) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }

            if (! is_string($update)) {
                $update = json_encode($update, JSON_THROW_ON_ERROR);
            }

            return test()->call('POST', $url, [], [], [], $server, $update);
        }

        return test()->postJson($url, $update, $headers);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function message(array $fields): array
    {
        return $this->update('message', $this->messageBody($fields));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function messageBody(array $fields): array
    {
        return ['message_id' => $this->messageId++, 'from' => $this->user, 'chat' => $this->chat(), 'date' => $this->date] + $fields;
    }

    /** @return array<string, mixed> */
    private function chat(): array
    {
        if ($this->groupId !== null) {
            return ['id' => $this->groupId, 'type' => $this->groupType, 'title' => 'Synthetic group'];
        }

        return array_filter([
            'id' => $this->user['id'],
            'type' => 'private',
            'first_name' => $this->user['first_name'],
            'last_name' => $this->user['last_name'],
            'username' => $this->user['username'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function update(string $type, array $body): array
    {
        return ['update_id' => $this->updateId++, $type => $body];
    }
}

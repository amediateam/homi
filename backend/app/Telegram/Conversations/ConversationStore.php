<?php

namespace App\Telegram\Conversations;

use App\Enums\Telegram\ConversationKind;
use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * The one conversation of a user with this environment's bot (WP-51, "Conversation store"; Q-BOT-018): a JSON payload
 * under `bot:conv:{bot_id}:{telegram_user_id}` in the cache store `telegram.conversation.store`, living
 * `telegram.conversation.ttl` seconds after its last write. `begin()` replaces any current conversation with a new
 * `sid`, so the buttons of the old one no longer `matches()`: a superseded, expired or lost conversation all read as
 * outdated. `update()` refreshes the TTL and writes only while the conversation is still the current one. A draft
 * holds ids and enum values only (`[A-Za-z0-9_-]` strings, numbers, booleans): a name, a phone or a message text is
 * refused. Two presses of one user are serialised by the per-chat order of WP-50, so no lock is taken.
 */
final class ConversationStore
{
    private const string VALUE = '/^[A-Za-z0-9_-]{1,32}$/D';

    private const string SID_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    private function __construct(private readonly Repository $cache, private readonly string $key, private readonly int $ttl) {}

    public static function for(#[\SensitiveParameter] int $telegramUserId, ?int $botId = null): self
    {
        $store = Config::get('telegram.conversation.store');
        $ttl = Config::get('telegram.conversation.ttl');

        return new self(
            Cache::store(is_string($store) && $store !== '' ? $store : null),
            'bot:conv:'.($botId ?? app(TelegramBotIdentity::class)->id()).':'.$telegramUserId,
            is_int($ttl) && $ttl > 0 ? $ttl : 1800,
        );
    }

    /**
     * Starts a conversation of the kind, replacing the current one.
     *
     * @param  array<string, mixed>  $data
     */
    public function begin(ConversationKind $kind, int $messageId, array $data = [], ?string $editRadar = null): Conversation
    {
        $conversation = new Conversation($kind, self::sid(), $messageId, null, $data, null, $editRadar);
        $this->write($conversation);

        return $conversation;
    }

    public function current(): ?Conversation
    {
        $stored = $this->cache->get($this->key);
        $decoded = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($decoded) ? Conversation::fromArray($decoded) : null;
    }

    /** Saves the conversation and refreshes its TTL; false (and nothing written) when another one replaced it. */
    public function update(Conversation $conversation): bool
    {
        if (! $this->matches($conversation->sid)) {
            return false;
        }

        $this->write($conversation);

        return true;
    }

    public function forget(): void
    {
        $this->cache->forget($this->key);
    }

    /** Whether the sid is the current conversation's: false when it was replaced, expired or lost. */
    public function matches(string $sid): bool
    {
        $current = $this->current();

        return $current !== null && hash_equals($current->sid, $sid);
    }

    private function write(Conversation $conversation): void
    {
        self::guard($conversation->data);

        if ($conversation->step !== null) {
            self::guard([$conversation->step]);
        }

        if ($conversation->awaiting !== null) {
            self::guard([$conversation->awaiting]);
        }

        $conversation->updatedAt = now()->getTimestamp();
        $this->cache->put($this->key, json_encode($conversation->toArray(), JSON_THROW_ON_ERROR), $this->ttl);
    }

    /** @param  array<array-key, mixed>  $values */
    private static function guard(array $values): void
    {
        foreach ($values as $value) {
            $valid = match (true) {
                is_array($value) => true,
                is_int($value), is_float($value), is_bool($value), $value === null => true,
                is_string($value) => preg_match(self::VALUE, $value) === 1,
                default => false,
            };

            if (! $valid) {
                throw new InvalidArgumentException('A conversation holds ids and enum values only, never a text.');
            }

            if (is_array($value)) {
                self::guard($value);
            }
        }
    }

    private static function sid(): string
    {
        $sid = '';

        for ($i = 0; $i < 6; $i++) {
            $sid .= self::SID_ALPHABET[random_int(0, 35)];
        }

        return $sid;
    }
}

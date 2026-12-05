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
 * under `bot:conv:{bot_id}:{user_id}` (the internal user id, never the Telegram id) in the cache store
 * `telegram.conversation.store`, living
 * `telegram.conversation.ttl` seconds (at most a day) after its last write. `begin()` replaces any current conversation
 * with a new `sid`, so the buttons of the old one no longer `matches()`: a superseded, expired or lost conversation all
 * read as outdated. A store opened for a ledger row (`BotContext::conversation()`) begins at most one conversation per
 * row: when the current one was begun by the same row (a retry of the update's job), `begin()` returns it unchanged,
 * with its `sid`, message and draft, so the buttons already sent stay valid. `update()` refreshes the TTL and writes
 * only while the conversation is still the current one.
 *
 * A draft holds ids and enum values only, checked on every write: its keys and string values are `[A-Za-z0-9_-]{1,32}`
 * with no run of nine digits once `-` and `_` are dropped (a phone, also `90-123-45-67`), numbers, booleans and nulls are taken as they are, and a nested array is a list
 * of such values (no keys of its own). A name, a phone or a message text — as a value, as a key or nested — is refused
 * with an exception, before anything is written. `awaiting` follows `Conversation::AWAITING`, the radar of edit mode is
 * a ULID. Two presses of one user are serialised by the per-chat order of WP-50, so no lock is taken.
 */
final class ConversationStore
{
    private const string VALUE = '/^[A-Za-z0-9_-]{1,32}$/D';

    /** The longest time a conversation lives after its last write, whatever the configuration says. */
    private const int MAX_TTL = 86400;

    private const string ULID = '/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/Di';

    private const string SID_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    private function __construct(
        private readonly Repository $cache,
        private readonly string $key,
        private readonly int $ttl,
        private readonly ?int $ledgerRowId,
    ) {}

    /**
     * @param  int|null  $ledgerRowId  the ledger row whose update is handled, so `begin()` is idempotent across retries
     *
     * @throws InvalidArgumentException for a user or bot id that is not positive (a key without one would be shared)
     */
    public static function for(int $userId, ?int $botId = null, ?int $ledgerRowId = null): self
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('A conversation belongs to a stored user.');
        }

        $botId ??= app(TelegramBotIdentity::class)->id();

        if ($botId <= 0) {
            throw new InvalidArgumentException('A conversation belongs to a configured bot.');
        }

        $store = Config::get('telegram.conversation.store');
        $ttl = Config::get('telegram.conversation.ttl');

        return new self(
            Cache::store(is_string($store) && $store !== '' ? $store : null),
            'bot:conv:'.$botId.':'.$userId,
            is_int($ttl) && $ttl > 0 ? min($ttl, self::MAX_TTL) : 1800,
            $ledgerRowId,
        );
    }

    /**
     * Starts a conversation of the kind, replacing the current one — unless this store's ledger row began the current
     * one, which is then returned unchanged.
     *
     * @param  array<string, mixed>  $data
     */
    public function begin(ConversationKind $kind, ?int $messageId, array $data = [], ?string $editRadar = null): Conversation
    {
        if ($this->ledgerRowId !== null) {
            $current = $this->current();

            if ($current !== null && $current->ledgerRow === $this->ledgerRowId) {
                return $current;
            }
        }

        $conversation = new Conversation($kind, self::sid(), $messageId, null, $data, null, $editRadar, ledgerRow: $this->ledgerRowId);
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
        self::guardDraft($conversation->data);

        if ($conversation->step !== null && ! self::isId($conversation->step)) {
            throw new InvalidArgumentException('The step of a conversation is an id.');
        }

        if ($conversation->awaiting !== null && preg_match(Conversation::AWAITING, $conversation->awaiting) !== 1) {
            throw new InvalidArgumentException('The awaited input of a conversation is [a-z_]{1,32}.');
        }

        if ($conversation->editRadar !== null && preg_match(self::ULID, $conversation->editRadar) !== 1) {
            throw new InvalidArgumentException('The radar of edit mode is a ULID.');
        }

        $conversation->updatedAt = now()->getTimestamp();
        $this->cache->put($this->key, json_encode($conversation->toArray(), JSON_THROW_ON_ERROR), $this->ttl);
    }

    /** @param  array<array-key, mixed>  $data */
    private static function guardDraft(array $data): void
    {
        foreach ($data as $key => $value) {
            if (! is_string($key) || ! self::isId($key)) {
                throw new InvalidArgumentException('A key of a conversation draft is an id, never a text.');
            }

            self::guardValue($value);
        }
    }

    private static function guardValue(mixed $value): void
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                throw new InvalidArgumentException('A nested value of a conversation draft is a list, without keys.');
            }

            foreach ($value as $item) {
                self::guardValue($item);
            }

            return;
        }

        $valid = match (true) {
            is_int($value), is_float($value), is_bool($value), $value === null => true,
            is_string($value) => self::isId($value),
            default => false,
        };

        if (! $valid) {
            throw new InvalidArgumentException('A conversation holds ids and enum values only, never a text.');
        }
    }

    /** An id or enum value: `[A-Za-z0-9_-]{1,32}` without nine digits in a row once the separators are dropped. */
    private static function isId(string $value): bool
    {
        return preg_match(self::VALUE, $value) === 1 && preg_match('/\d{9}/', str_replace(['-', '_'], '', $value)) !== 1;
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

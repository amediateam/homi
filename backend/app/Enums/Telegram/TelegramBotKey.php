<?php

namespace App\Enums\Telegram;

/**
 * Which Telegram bot owns a webhook request, ledger update, metric series or Bot API call (WP-59).
 */
enum TelegramBotKey: string
{
    case Main = 'main';
    case Support = 'support';

    /** Parses a bot key from a route default, CLI option or serialised payload, or null when invalid. */
    public static function tryFromMixed(mixed $value): ?self
    {
        return match (true) {
            $value instanceof self => $value,
            is_string($value) => self::tryFrom($value),
            default => null,
        };
    }

    /**
     * The bot of a serialized client or `TelegramBot`. A payload made before WP-59 has no `bot` key and is the main
     * bot's; a key that is present but names no bot refuses, so a damaged payload never sends through the main bot.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromSerialized(array $data): self
    {
        if (! array_key_exists('bot', $data)) {
            return self::Main;
        }

        return self::tryFromMixed($data['bot'])
            ?? throw new \UnexpectedValueException('The serialized Telegram client names no known bot.');
    }

    public function isSupport(): bool
    {
        return $this === self::Support;
    }
}

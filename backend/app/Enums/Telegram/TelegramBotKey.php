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

    public function isSupport(): bool
    {
        return $this === self::Support;
    }
}

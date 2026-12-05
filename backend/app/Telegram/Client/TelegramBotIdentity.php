<?php

namespace App\Telegram\Client;

use Illuminate\Support\Facades\Config;

/**
 * Who HOMI's bot of this environment is (WP-50), read from the configuration of the moment: the bot id is the digits
 * of `telegram.bot.token` before the colon, which is public (it is the bot's Telegram user id), never the secret part
 * after it. A blank or malformed token gives `0`, so the webhook limiter's key never throws; `UpdateLedger::accept()`
 * refuses bot id `0` instead.
 */
final class TelegramBotIdentity
{
    /** A token as Telegram issues it: the bot id, a colon and the secret. */
    private const string TOKEN_FORMAT = '/^([1-9]\d{0,18}):[A-Za-z0-9_-]+$/D';

    public function id(): int
    {
        $token = Config::get('telegram.bot.token');

        if (! is_string($token) || preg_match(self::TOKEN_FORMAT, $token, $match) !== 1) {
            return 0;
        }

        $id = filter_var($match[1], FILTER_VALIDATE_INT);

        return is_int($id) ? $id : 0;
    }

    /** The bot's public username without `@`, or null when it is not configured. */
    public function username(): ?string
    {
        $username = Config::get('telegram.bot.username');

        if (! is_string($username)) {
            return null;
        }

        $username = ltrim(trim($username), '@');

        return $username === '' ? null : $username;
    }
}

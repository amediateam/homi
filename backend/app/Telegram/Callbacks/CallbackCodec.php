<?php

namespace App\Telegram\Callbacks;

use InvalidArgumentException;

/**
 * The one grammar of the bot's `callback_data` (WP-51): `k1:<action>[:<arg>]{0,4}`, an action of `[a-z]{2,4}`, each
 * argument `[A-Za-z0-9_-]{1,26}`, the whole string at most 64 bytes (the Bot API's limit). One regular expression
 * checks the whole string before it is split, so no value of an update reaches a handler unless it is the grammar.
 * `k1` is the grammar's version: any other version decodes to null and the button is outdated. Listing numbers,
 * dictionary ids and amounts travel in base 36, a radar as its ULID.
 */
final class CallbackCodec
{
    public const string VERSION = 'k1';

    public const int MAX_BYTES = 64;

    private const string GRAMMAR = '/^k1:([a-z]{2,4})((?::[A-Za-z0-9_-]{1,26}){0,4})$/D';

    private const string DIGITS = '0123456789abcdefghijklmnopqrstuvwxyz';

    private const string BASE36 = '/^(?:0|[1-9a-z][0-9a-z]{0,12})$/D';

    /** @throws InvalidArgumentException when the result would not decode */
    public static function encode(string $action, string ...$args): string
    {
        $data = implode(':', [self::VERSION, $action, ...$args]);
        $decoded = self::decode($data);

        if ($decoded === null || $decoded->action !== $action || $decoded->args !== array_values($args)) {
            throw new InvalidArgumentException('The callback data does not match the grammar k1 or is longer than 64 bytes.');
        }

        return $data;
    }

    public static function decode(string $data): ?CallbackPayload
    {
        if (strlen($data) > self::MAX_BYTES || preg_match(self::GRAMMAR, $data, $match) !== 1) {
            return null;
        }

        $args = $match[2] === '' ? [] : explode(':', substr($match[2], 1));

        return new CallbackPayload($match[1], $args);
    }

    public static function toBase36(int $number): string
    {
        if ($number < 0) {
            throw new InvalidArgumentException('Only a number of zero or more is written in base 36.');
        }

        $digits = '';

        do {
            $digits = self::DIGITS[$number % 36].$digits;
            $number = intdiv($number, 36);
        } while ($number > 0);

        return $digits;
    }

    /** The number of a canonical base-36 value (lower case, no leading zero) that fits an integer, else null. */
    public static function fromBase36(string $value): ?int
    {
        if (preg_match(self::BASE36, $value) !== 1) {
            return null;
        }

        $number = 0;

        foreach (str_split($value) as $digit) {
            $next = (int) strpos(self::DIGITS, $digit);

            if ($number > intdiv(PHP_INT_MAX - $next, 36)) {
                return null;
            }

            $number = $number * 36 + $next;
        }

        return $number;
    }
}

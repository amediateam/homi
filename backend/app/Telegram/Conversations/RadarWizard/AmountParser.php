<?php

namespace App\Telegram\Conversations\RadarWizard;

/**
 * The typed amount of the budget step (WP-54; BOT-043, Q-BOT-024 closed by specification): one whole number of
 * dollars, greater than 0 and at most `bot.amount.max_usd`, and nothing else in the message — `650`, `85000`. Digits
 * are ASCII only, and at most 15 are read, so no text overflows an integer.
 *
 * With `extended` (`bot.dev029`, DEV-029, off; tests `todo`) a currency sign, grouping spaces and the multipliers
 * `k`/`к`, `m`/`млн`/`mln` are also read: `650$`, `$650`, `85 000`, `85k`, `1,2 млн`, `1.2m`.
 */
final class AmountParser
{
    public static function parse(string $text, int $max, bool $extended = false): ?int
    {
        $amount = $extended ? self::extended($text) : self::legacy($text);

        return $amount !== null && $amount > 0 && $amount <= $max ? $amount : null;
    }

    private static function legacy(string $text): ?int
    {
        return preg_match('/^\s*([0-9]{1,15})\s*$/D', $text, $match) === 1 ? (int) $match[1] : null;
    }

    private static function extended(string $text): ?int
    {
        $plain = mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $text)));
        $plain = trim((string) preg_replace('/^\$\s*|\s*\$$/D', '', $plain, 1));

        if (str_contains($plain, '$')) {
            return null;
        }

        if (preg_match('/^([0-9]{1,3}(?: [0-9]{3})+|[0-9]{1,15})$/D', $plain) === 1) {
            return (int) str_replace(' ', '', $plain);
        }

        if (preg_match('/^([0-9]{1,9})(?:[.,]([0-9]{1,3}))? ?(k|к|тыс|m|mln|млн)$/uD', $plain, $match) !== 1) {
            return null;
        }

        $factor = in_array($match[3], ['k', 'к', 'тыс'], true) ? 1000 : 1_000_000;
        $fraction = $match[2] === '' ? 0 : (int) round((int) $match[2] * $factor / 10 ** strlen($match[2]));

        return (int) $match[1] * $factor + $fraction;
    }
}

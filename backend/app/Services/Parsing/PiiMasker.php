<?php

namespace App\Services\Parsing;

use App\Services\Listings\PhoneMasker;

/**
 * The masker of a user's text before it reaches a language model (WP-55, BR-BOT-088, SEC-REQ-042): the provider never
 * receives a phone number, a handle, a link or an e-mail. Format characters (zero-width spaces and joiners, bidi marks,
 * the soft hyphen: Unicode `Cf`) are removed first and fullwidth digits read as ASCII, so neither hides a value. Then,
 * in this order:
 *
 * 1. links — every form `PhoneMasker::LINK` reads (`https://…`, `http://…`, `t.me/…`, `telegram.me/…`, `wa.me/…`,
 *    `api.whatsapp.com/…`) and `www.…` → `⟦LINK_n⟧`;
 * 2. `@handles` (3 to 32 letters, digits or underscores after an `@` that does not follow a word character, a dot or
 *    another `@`, so an e-mail is not cut in two) → `⟦HANDLE_n⟧`;
 * 3. e-mails → `⟦EMAIL_n⟧`;
 * 4. phone numbers: the forms of WP-12's `PhoneMasker` (`PhoneMasker::replaceNumbers()`, the one list of the code base):
 *    Uzbek numbers in every local form, then other countries' numbers written with `+` → `⟦PHONE_n⟧`;
 * 5. card-like sequences of 13 to 19 digits, optionally grouped by spaces or hyphens → `⟦CARD_n⟧`.
 *
 * Prices, areas and floors stay (`650$`, `85 м²`, `1 200 000 сум`): `PhoneMasker` reads a bare number only with a known
 * operator code and never one ending in `000`. Numbering is per kind and in order of appearance; the same value gets
 * the same placeholder (a phone by its digits — its last nine for an Uzbek number, whatever the prefix —, a handle and
 * an e-mail case-insensitively). The value-to-placeholder map lives only in the call; `MaskedText` keeps the
 * placeholders alone. A text a pattern cannot read (a backtracking limit) is dropped whole: the result is empty.
 */
final class PiiMasker
{
    /** Bare links that start with `www.`; the other link forms are `PhoneMasker::LINK`. */
    private const string WWW = '~(?<![\w./@])www\.[^\s/]+\S*~iu';

    private const string HANDLE = '/(?<![\w.@])@[\p{L}\p{N}_]{3,32}(?![\p{L}\p{N}_])/u';

    private const string EMAIL = '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+/u';

    private const string CARD = '/(?<!\d)\d(?:[ \-]?\d){12,18}(?!\d)/u';

    /** @var array<string, array<string, string>> per kind: normalised value => placeholder */
    private array $seen = [];

    /** @var list<string> */
    private array $placeholders = [];

    /**
     * @param  list<string>  $codes  the codes a phone number without a prefix may start with (`PhoneMasker::CODES`);
     *                               tests add the synthetic `00`
     */
    private function __construct(private readonly array $codes) {}

    /** @param  list<string>  $codes */
    public static function mask(#[\SensitiveParameter] string $text, array $codes = PhoneMasker::CODES): MaskedText
    {
        return (new self($codes))->run($text);
    }

    /**
     * The text with every link, handle, e-mail, phone, card-like number and placeholder removed: for the free-text
     * fields of a model's answer (`LlmGateway`), which may echo a value or invent one. Runs of spaces left behind are
     * collapsed.
     *
     * @param  list<string>  $codes
     */
    public static function strip(#[\SensitiveParameter] string $text, array $codes = PhoneMasker::CODES): string
    {
        $masked = self::mask($text, $codes)->text;
        $stripped = (string) preg_replace('/⟦[^⟧]{0,40}⟧|[⟦⟧]/u', '', $masked);

        return trim((string) preg_replace('/\s{2,}/u', ' ', $stripped));
    }

    private function run(#[\SensitiveParameter] string $text): MaskedText
    {
        $text = PhoneMasker::asciiDigits(mb_scrub($text, 'UTF-8'));
        $text = preg_replace('/\p{Cf}/u', '', $text);

        $text = $text === null ? null : $this->replace(PhoneMasker::LINK, 'LINK', $text, fn (string $link): string => mb_strtolower($link));
        $text = $text === null ? null : $this->replace(self::WWW, 'LINK', $text, fn (string $link): string => mb_strtolower($link));
        $text = $text === null ? null : $this->replace(self::HANDLE, 'HANDLE', $text, fn (string $handle): string => mb_strtolower($handle));
        $text = $text === null ? null : $this->replace(self::EMAIL, 'EMAIL', $text, fn (string $email): string => mb_strtolower($email));
        $text = $text === null ? null : PhoneMasker::replaceNumbers(
            $text,
            fn (string $number, bool $uzbek): string => $this->placeholder('PHONE', self::phoneKey($number, $uzbek)),
            $this->codes,
        );
        $text = $text === null ? null : $this->replace(self::CARD, 'CARD', $text, fn (string $card): string => self::digits($card));

        return $text === null ? self::unreadable() : new MaskedText($text, $this->placeholders);
    }

    /** @param  callable(string): string  $key */
    private function replace(string $pattern, string $kind, #[\SensitiveParameter] string $text, callable $key): ?string
    {
        return preg_replace_callback($pattern, fn (array $match): string => $this->placeholder($kind, $key($match[0])), $text);
    }

    private function placeholder(string $kind, #[\SensitiveParameter] string $key): string
    {
        if (! isset($this->seen[$kind][$key])) {
            $placeholder = '⟦'.$kind.'_'.(count($this->seen[$kind] ?? []) + 1).'⟧';
            $this->seen[$kind][$key] = $placeholder;
            $this->placeholders[] = $placeholder;
        }

        return $this->seen[$kind][$key];
    }

    /** An Uzbek number by its last nine digits (`+998 00 …`, `8 00 …` and `(00) …` are one number), another by all. */
    private static function phoneKey(#[\SensitiveParameter] string $number, bool $uzbek): string
    {
        $digits = self::digits($number);

        return $uzbek ? substr($digits, -9) : $digits;
    }

    private static function digits(#[\SensitiveParameter] string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    /** A text a pattern failed on: nothing that may be a value is kept. */
    private static function unreadable(): MaskedText
    {
        return new MaskedText('', []);
    }
}

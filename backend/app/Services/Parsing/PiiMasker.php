<?php

namespace App\Services\Parsing;

use App\Services\Listings\PhoneMasker;
use IntlChar;
use Normalizer;

/**
 * The masker of a user's text before it reaches a language model (WP-55, BR-BOT-088, SEC-REQ-042): the provider never
 * receives a phone number, a handle, a link or an e-mail. The text is normalised first, so no lookalike hides a value:
 * NFKC (fullwidth, mathematical, circled and superscript digits, `＠` and `﹫`, odd spaces), then format characters
 * (zero-width spaces and joiners, bidi marks, the soft hyphen: Unicode `Cf`), combining and enclosing marks (`Mn`, `Me`:
 * a keycap's U+20E3, the variation selector U+FE0F) are removed, every other decimal digit (`Nd`: Arabic-Indic, …) is
 * written in ASCII, and a Latin or Cyrillic `O`/`o` between digits reads as `0` (`9O 123 45 67`). The provider gets the
 * normalised text. Then, in this order:
 *
 * 1. links — every form `PhoneMasker::LINK` reads (`https://…`, `http://…`, `t.me/…`, `telegram.me/…`, `wa.me/…`,
 *    `api.whatsapp.com/…`), any scheme (`tg://…`, `[a-z][a-z0-9+.-]{1,15}://`), `www.…` → `⟦LINK_n⟧`;
 * 2. e-mails → `⟦EMAIL_n⟧`, before the bare domains and the handles, so neither cuts one in two;
 * 3. bare domains of the TLD list `TLDS` with an optional path (`instagram.com/…`, `olx.uz/d/…`), and with a path
 *    when a dot is spaced (`t . me/…`) → `⟦LINK_n⟧`;
 * 4. `@handles` (3 or more letters, digits or underscores after an `@`, also right after letters or a dot:
 *    `тг@ivan`) → `⟦HANDLE_n⟧`;
 * 5. phone numbers: the forms of WP-12's `PhoneMasker` (`PhoneMasker::replaceNumbers()`, the one list of the code base)
 *    → `⟦PHONE_n⟧`;
 * 6. card-like sequences of 13 to 19 digits, optionally grouped by spaces or hyphens → `⟦CARD_n⟧`;
 * 7. any other run of 7 or more digits with only separators between them (spaces, `-`, `.`, `/`, `,`, brackets, line
 *    breaks) → `⟦PHONE_n⟧`, unless a currency follows it (`сум`, `so'm`, `uzs`, `usd`, `$`, `€`, …) or `$` stands before it.
 *    This rule over-masks (a date, a long number) on purpose: a hidden number costs the parser nothing.
 *
 * Prices, areas and floors stay (`650$`, `85 м²` as `85 м2`, `1 200 000 сум`): `PhoneMasker` reads a bare number only
 * with a known operator code and never one ending in `000`, and a long amount has its currency. Numbering is per kind
 * and in order of appearance; the same value gets the same placeholder (a phone by its digits — its last nine for an
 * Uzbek number, whatever the prefix —, a handle and an e-mail case-insensitively). The value-to-placeholder map lives
 * only in the call; `MaskedText` keeps the placeholders alone. A text that cannot be normalised or that a pattern
 * cannot read (a backtracking limit) is dropped whole: the result is empty.
 */
final class PiiMasker
{
    /** The top-level domains a bare domain is read with. */
    private const string TLDS = 'info|app|com|dog|org|net|uz|ru|me|io|kz|su|рф|уз|tj|kg|by|ua|de|tr|ae';

    /** Any scheme: `tg://resolve?…`, `intent://…`, `HTTPS://…`. */
    private const string SCHEME = '~(?<![\p{L}\p{N}])[a-z][a-z0-9+.\-]{1,15}://\S+~iu';

    /** Bare links that start with `www.`; the other link forms are `PhoneMasker::LINK`. */
    private const string WWW = '~(?<![\w./@])www\.[^\s/]+\S*~iu';

    /** A label of a domain name. */
    private const string LABEL = '[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?';

    /** A bare domain, its dots written as dots, with an optional path. */
    private const string DOMAIN = '~(?<![\p{L}\p{N}_@.\-])(?:'.self::LABEL.'\.)+(?:'.self::TLDS.')(?![\p{L}\p{N}_\-])(?:/\S*)?~iu';

    /** A bare domain with a spaced dot (`t . me/…`), read only with a path, so a sentence's end is no link. */
    private const string SPACED_DOMAIN = '~(?<![\p{L}\p{N}_@.\-])(?:'.self::LABEL.'\s?\.\s?)+(?:'.self::TLDS.')/\S+~iu';

    private const string HANDLE = '/(?<!@)@[\p{L}\p{N}_]{3,}(?![\p{L}\p{N}_])/u';

    private const string EMAIL = '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+/u';

    private const string CARD = '/(?<!\d)\d(?:[ \-]?\d){12,18}(?!\d)/u';

    /** A run of digits with only separators between them: spaces of every width, line breaks, `-`, `.`, `/`, `,`, brackets. */
    private const string DIGIT_RUN = '~\d(?:[\s\x{00A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}\-./,()]*\d)*~u';

    /** The fewest digits of a run read as a phone. */
    private const int RUN_DIGITS = 7;

    /** A currency right after a run (one optional space): the run is an amount. */
    private const string CURRENCY_AFTER = '~^\s?(?:(?:сум|сўм|so[\'ʻʼ’`]?m|som|sum|uzs|usd|у\.е\.|уе)(?![\p{L}])|долл|\$|€)~iu';

    /**
     * The patterns of `forReader()` that differ from the ones above, which a mark glued to a domain defeats
     * (`_instagram.com/…`, `site.uz_`): only a letter or a digit beside it refuses a match. The e-mail takes the path
     * behind it and goes first, so that a domain after an `@` never leaves the name in front of it; one with a space
     * before the `@` takes an ASCII name only, so no Russian word goes with it.
     */
    private const string READER_EMAIL = '~[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+(?:/\S*)?~u';

    private const string READER_SPLIT_EMAIL = '~(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]+\s{1,3}@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+(?:/\S*)?~u';

    private const string READER_WWW = '~(?<![\p{L}\p{N}])www\.[^\s/]+\S*~iu';

    /** `TLDS`, those of the common short links and profile pages, and `me` with a Cyrillic `м` or `е` (`т.ме`). */
    private const string READER_TLDS = self::TLDS.'|ly|cc|ee|gl|gg|link|pro|site|online|bio|tg|xyz|club|shop|[mм][eе]|xn--[a-z0-9\-]*[a-z0-9]';

    /**
     * A capitalised ending that is a word too, behind two small letters, counts only with a path: `…a student.By the way`
     * is two sentences. Any other ending counts in every case.
     */
    private const string READER_ENDING = '(?!(?-i:(?<=\p{Ll}{2}\.)(?:By|Me|Pro|Link|Site|Club|Shop|Online))(?![\p{L}\p{N}/]))(?:'.self::READER_TLDS.')(?![\p{L}\p{N}])';

    private const string READER_DOMAIN = '~(?<![\p{L}\p{N}])(?:'.self::LABEL.'\.)+'.self::READER_ENDING.'(?:/\S*)?~iu';

    private const string READER_SPACED_DOMAIN = '~(?<![\p{L}\p{N}])(?:'.self::LABEL.'\s?\.\s?)+(?:'.self::READER_TLDS.')/\S+~iu';

    /** A handle has a letter: `цена @ 500 usd` is a price. */
    private const string READER_HANDLE = '/(?<!@)@(?=[\p{N}_]*\p{L})[\p{L}\p{N}_]{3,}(?![\p{L}\p{N}_])/u';

    /** The passes a text may take to settle; real texts take one or two (the second only confirms). */
    private const int READER_ROUNDS = 8;

    /** What `forReader()` writes for a hidden link, e-mail or handle. */
    public const string HIDDEN = '***';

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
     * The text for a person who must not get a way round HOMI's contact rules (an owner reading a seeker's request):
     * phone numbers as `PhoneMasker` writes them, those only `ReaderNumbers` reads included, and every link, e-mail,
     * bare domain and handle of rules 1 to 4 as `HIDDEN`; an `@` repeated or set apart from its name counts too, and so
     * does a domain beside a `_`, `-`, `.` or `@`. Numbers first, so no link can cut one in two, and once more on the
     * normalised text, where a number in other digits or with an `O` for a zero reads as one. A text in which the
     * normalised form hides nothing more stays as `PhoneMasker` left it, so only a text with something hidden there is
     * shown normalised. The passes repeat until nothing changes, so masking a masked text changes nothing. A text a
     * pattern cannot read, or that does not settle, is hidden whole.
     */
    public static function forReader(#[\SensitiveParameter] string $text): string
    {
        for ($round = 0; $round < self::READER_ROUNDS; $round++) {
            $shown = self::readerPass($text);

            if ($shown === $text) {
                return $text;
            }

            $text = $shown;
        }

        return self::HIDDEN;
    }

    /** Whether the masker finds contact data or cannot safely read nonempty text. */
    public static function containsContact(#[\SensitiveParameter] string $text): bool
    {
        $masked = self::mask($text);

        return $masked->masked() || ($text !== '' && $masked->text === '');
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

    /** One pass of `forReader()`. */
    private static function readerPass(#[\SensitiveParameter] string $text): string
    {
        $shown = self::readerPhones($text);
        $plain = self::normalised($shown);
        $plain = $plain === null ? null : preg_replace('/@[\s@]*(?=[\p{L}\p{N}_]{3})(?=[\p{N}_]*\p{L})/u', '@', str_replace('。', '.', $plain));
        $hidden = $plain === null ? null : ReaderNumbers::hide($plain, glued: false);

        foreach ([PhoneMasker::LINK, self::SCHEME, self::READER_EMAIL, self::READER_SPLIT_EMAIL, self::READER_WWW, self::READER_DOMAIN, self::READER_SPACED_DOMAIN, self::READER_HANDLE] as $pattern) {
            $hidden = $hidden === null ? null : preg_replace($pattern, self::HIDDEN, $hidden);
        }

        $hidden = $hidden === null ? null : ReaderNumbers::hide(PhoneMasker::mask($hidden));

        return match ($hidden) {
            null => self::HIDDEN,
            $plain => $shown,
            default => $hidden,
        };
    }

    /** `PhoneMasker` over the text in ASCII digits, so it can write a number's last two; the text itself without one. */
    private static function readerPhones(#[\SensitiveParameter] string $text): string
    {
        $ascii = preg_replace_callback('/(?![0-9])\p{Nd}/u', static fn (array $digit): string => (string) max(0, (int) IntlChar::charDigitValue($digit[0])), $text);

        if ($ascii === null) {
            return PhoneMasker::mask($text);
        }

        $masked = PhoneMasker::mask($ascii);

        return $masked === $ascii ? $text : $masked;
    }

    private function run(#[\SensitiveParameter] string $text): MaskedText
    {
        $text = self::normalised($text);
        $lower = static fn (string $value): string => mb_strtolower($value);

        $text = $text === null ? null : $this->replace(PhoneMasker::LINK, 'LINK', $text, $lower);
        $text = $text === null ? null : $this->replace(self::SCHEME, 'LINK', $text, $lower);
        $text = $text === null ? null : $this->replace(self::WWW, 'LINK', $text, $lower);
        $text = $text === null ? null : $this->replace(self::EMAIL, 'EMAIL', $text, $lower);
        $text = $text === null ? null : $this->replace(self::DOMAIN, 'LINK', $text, $lower);
        $text = $text === null ? null : $this->replace(self::SPACED_DOMAIN, 'LINK', $text, static fn (string $link): string => (string) preg_replace('/\s/u', '', mb_strtolower($link)));
        $text = $text === null ? null : $this->replace(self::HANDLE, 'HANDLE', $text, $lower);
        $text = $text === null ? null : $this->phoneNumbers($text);
        $text = $text === null ? null : $this->replace(self::CARD, 'CARD', $text, fn (string $card): string => self::digits($card));
        $text = $text === null ? null : $this->digitRuns($text);

        return $text === null ? self::unreadable() : new MaskedText($text, $this->placeholders);
    }

    /**
     * The text as the rules read it (see the class), or `null` when it cannot be normalised.
     */
    private static function normalised(#[\SensitiveParameter] string $text): ?string
    {
        $text = Normalizer::normalize(mb_scrub($text, 'UTF-8'), Normalizer::FORM_KC);

        if (! is_string($text)) {
            return null;
        }

        $text = preg_replace('/[\p{Cf}\p{Mn}\p{Me}\x{FE0F}]/u', '', strtr($text, ['＠' => '@', '﹫' => '@']));
        $text = $text === null ? null : preg_replace_callback('/(?![0-9])\p{Nd}/u', static fn (array $digit): string => (string) max(0, (int) IntlChar::charDigitValue($digit[0])), $text);

        return $text === null ? null : preg_replace_callback('/\d[ .\-]{0,2}\K[OoОо]+(?=[ .\-]{0,2}\d)/u', static fn (array $letters): string => str_repeat('0', mb_strlen($letters[0])), $text);
    }

    private function phoneNumbers(#[\SensitiveParameter] string $text): ?string
    {
        return PhoneMasker::replaceNumbers(
            $text,
            fn (string $number, bool $uzbek): string => $this->placeholder('PHONE', self::phoneKey($number, $uzbek)),
            $this->codes,
        );
    }

    /** Rule 7: the runs of 7 or more digits that are no amount, `null` when the pattern fails. */
    private function digitRuns(#[\SensitiveParameter] string $text): ?string
    {
        return preg_replace_callback(self::DIGIT_RUN, function (array $match) use ($text): string {
            [$run, $at] = $match[0];
            $digits = self::digits($run);

            if (strlen($digits) < self::RUN_DIGITS
                || preg_match('/\$ ?$/', mb_strcut($text, max(0, $at - 2), min($at, 2))) === 1
                || preg_match(self::CURRENCY_AFTER, mb_strcut($text, $at + strlen($run), 24)) === 1) {
                return $run;
            }

            return $this->placeholder('PHONE', $digits);
        }, $text, flags: PREG_OFFSET_CAPTURE);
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

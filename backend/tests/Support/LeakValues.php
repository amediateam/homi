<?php

namespace Tests\Support;

/**
 * The values the leak tests of WP-70 plant and look for: one phone, one phrase and whatever tokens and launch values a
 * test adds. A phone counts as found in any grouping of its digits; every value also in its URL-encoded form.
 */
final class LeakValues
{
    /** A synthetic number no other fixture uses, as a contact carries it. */
    public const string PHONE = '+998937416385';

    /** A text of a user; the Latin word is found whatever escapes the letters around it. */
    public const string PHRASE = 'двушка zebraphrase7f3a у парка';

    /** @var array<string, list<string>> kind => forms */
    private array $values;

    public function __construct()
    {
        $this->values = [
            'phrase' => [self::PHRASE, 'zebraphrase7f3a'],
            'bot token' => [config()->string('telegram.bot.token'), explode(':', config()->string('telegram.bot.token'), 2)[1]],
        ];
    }

    /** Looks for a launch value too: the whole of it, its hash and the user's name in it. */
    public function launch(#[\SensitiveParameter] string $initData): self
    {
        return $this->add('initData', $initData, (string) InitDataSigner::field($initData, 'hash'), 'dilnoza_k');
    }

    /** Looks for an API token too: the whole of it, its plain part and the hash the database keeps. */
    public function token(#[\SensitiveParameter] string $token): self
    {
        $plain = explode('|', $token, 2)[1] ?? $token;

        return $this->add('API token', $token, $plain, hash('sha256', $plain));
    }

    public function add(string $kind, #[\SensitiveParameter] string ...$forms): self
    {
        $this->values[$kind] = [...($this->values[$kind] ?? []), ...array_values(array_filter($forms, fn (string $form): bool => $form !== ''))];

        return $this;
    }

    /** One text with every kind of value, for an answer or an exception that repeats what it was given. */
    public function echoed(): string
    {
        return implode(' ', [self::PHONE, '+998 93 741-63-85', ...array_map(fn (array $forms): string => $forms[0], array_values($this->values))]);
    }

    /**
     * The kinds a text holds; never the value, so a failing test does not print it.
     *
     * @return list<string>
     */
    public function foundIn(string $text): array
    {
        $found = array_keys(array_filter($this->values, fn (array $forms): bool => array_any(
            $forms,
            fn (string $form): bool => str_contains($text, $form) || str_contains($text, rawurlencode($form)),
        )));
        $digits = (string) preg_replace('/(?<=\d)[\s\-().]+(?=\d)/u', '', $text);

        return str_contains($digits, substr(self::PHONE, 4)) ? [...$found, 'phone'] : $found;
    }
}

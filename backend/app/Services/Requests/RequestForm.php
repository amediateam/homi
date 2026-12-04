<?php

namespace App\Services\Requests;

use App\Enums\RequestWho;
use App\Http\Requests\Api\V1\Listings\StoreContactRequestRequest;

/**
 * The seeker's answers of the request sheet (WP-80, BR-API-183): who and how many, when and a message. The raw
 * `init_data` is not part of it: it goes to `SeekerFirstName` and nowhere else.
 */
final readonly class RequestForm
{
    public function __construct(
        public RequestWho $who,
        public int $people,
        public ?string $moveIn,
        public ?string $message,
    ) {}

    public static function fromRequest(StoreContactRequestRequest $request): self
    {
        $text = static fn (string $key): ?string => is_string($value = $request->validated($key)) && ($clean = self::clean($value)) !== '' ? $clean : null;

        return new self(
            who: $request->enum('who', RequestWho::class) ?? RequestWho::One,
            people: $request->integer('people'),
            moveIn: $text('move_in'),
            message: $text('message'),
        );
    }

    /**
     * The text without the characters that hide what it says — control characters but line breaks and tabs, format
     * characters (zero-width spaces, bidirectional overrides; a zero-width joiner only where no symbol follows it, so
     * emoji sequences stay whole), private-use and surrogate code points — as `SeekerFirstName` cleans the name, so a
     * phone number written between zero-width characters is still masked by `PhoneMasker` and no bidirectional
     * override reaches the owner's cabinet or WP-89's messages; then trimmed. Invalid UTF-8 is replaced by `?` first,
     * so a broken byte does not empty the text.
     */
    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/[^\P{Cc}\n\t\r]|\x{200D}(?!\p{So})|[^\P{Cf}\x{200D}]|[\p{Co}\p{Cs}]/u', '', mb_scrub($value, 'UTF-8')));
    }
}

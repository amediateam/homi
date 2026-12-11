<?php

namespace App\Services\Parsing;

use LogicException;

/**
 * A text after `PiiMasker` (WP-55): every link, handle, e-mail, phone number and card-like number replaced by a
 * placeholder such as `⟦PHONE_1⟧`. Only the placeholders are kept, never the values they replaced: nothing turns a
 * placeholder back into its value, and the value-to-placeholder map of the masking lived only in its call. The object
 * is not serialisable, so it never reaches a job payload or a cache entry by accident.
 */
final readonly class MaskedText
{
    /** @param  list<string>  $placeholders  the placeholders the text holds, in the order they were given */
    public function __construct(public string $text, public array $placeholders) {}

    public function masked(): bool
    {
        return $this->placeholders !== [];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('A masked text is never serialised.');
    }
}

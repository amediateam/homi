<?php

namespace App\Services\Owner;

use JsonSerializable;
use LogicException;
use Stringable;

/**
 * The owner's number (WP-84 part B, DEC-72, SEC-REQ-051): an E.164 number that prints as `[hidden]` in every form a log
 * line, an exception context, a dump, a JSON body or a serialised payload could take. `reveal()` gives the digits; it is
 * called only by `OwnerListing::phoneForOwnerView()` and `OwnerListing::phoneForDisclosure()`, which `PhoneLeakTest`
 * holds to. An owner phone is never serialised: a queued job carries the listing's id.
 */
final class OwnerPhone implements JsonSerializable, Stringable
{
    private const string HIDDEN = '[hidden]';

    private function __construct(#[\SensitiveParameter] private readonly string $e164) {}

    /** A stored E.164 value as it comes from the column. */
    public static function stored(#[\SensitiveParameter] string $e164): self
    {
        return new self($e164);
    }

    /**
     * A shared contact's number in E.164 (`+` and 8 … 15 digits; nine digits are an Uzbek number without `998`), or
     * `null` when it is not one.
     */
    public static function fromContact(#[\SensitiveParameter] string $raw): ?self
    {
        $digits = (string) preg_replace('/\D/', '', $raw);

        if (preg_match('/^\d{8,15}$/', $digits) !== 1) {
            return null;
        }

        return new self('+'.(strlen($digits) === 9 ? '998'.$digits : $digits));
    }

    /** Whether it is an Uzbek number: `+998` and nine digits. */
    public function uzbek(): bool
    {
        return preg_match('/^\+998\d{9}$/', $this->e164) === 1;
    }

    /** The digits; read only by the two paths of `OwnerListing`. */
    public function reveal(): string
    {
        return $this->e164;
    }

    /** Whether two numbers are the same, without revealing either. */
    public function equals(self $other): bool
    {
        return hash_equals($this->e164, $other->e164);
    }

    public function __toString(): string
    {
        return self::HIDDEN;
    }

    public function jsonSerialize(): string
    {
        return self::HIDDEN;
    }

    /** @return array{phone: string} */
    public function __debugInfo(): array
    {
        return ['phone' => self::HIDDEN];
    }

    /** @return array{0: string} */
    public function __serialize(): array
    {
        return [self::HIDDEN];
    }

    /** @param  array<int, mixed>  $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('An owner phone is never serialised.');
    }
}

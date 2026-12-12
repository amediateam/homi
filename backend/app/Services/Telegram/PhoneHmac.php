<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * The keyed hash of a phone number (WP-50, SEC-REQ-036, BR-BOT-081): the update ledger never stores a shared
 * contact's number, only `HMAC-SHA-256(normalised number, PHONE_HMAC_PEPPER)` in hex. The number is normalised to its
 * digits with a leading `+`, so `+998 00 000 0001` and `998000000001` hash alike. The pepper is at least 32 bytes and
 * never logged; a blank or shorter one throws instead of hashing with a weak key.
 */
final readonly class PhoneHmac
{
    public const int MIN_PEPPER_BYTES = 32;

    /** @throws RuntimeException when the pepper is shorter than 32 bytes */
    public function __construct(#[\SensitiveParameter] private string $pepper)
    {
        if (strlen($pepper) < self::MIN_PEPPER_BYTES) {
            throw new RuntimeException('The phone pepper (PHONE_HMAC_PEPPER) is not configured: it must be at least 32 bytes.');
        }
    }

    /**
     * The pepper of the configuration of the moment.
     *
     * @throws RuntimeException when it is missing or shorter than 32 bytes
     */
    public static function fromConfig(): self
    {
        $pepper = Config::get('telegram.phone_hmac_pepper');

        return new self(is_string($pepper) ? $pepper : '');
    }

    /**
     * The hash of a number with the configured pepper (the name other packages rely on, WP-56).
     *
     * @throws RuntimeException when the pepper is not configured
     */
    public static function of(#[\SensitiveParameter] string $phone): string
    {
        return self::fromConfig()->hash($phone);
    }

    /** The number as it is hashed: its digits with a leading `+`, or `''` when it has no digit. */
    public static function normalise(#[\SensitiveParameter] string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return $digits === '' ? '' : '+'.$digits;
    }

    /** HMAC-SHA-256 of the normalised number, in lower-case hex. */
    public function hash(#[\SensitiveParameter] string $phone): string
    {
        return $this->hashNormalised(self::normalise($phone));
    }

    public function hashNormalised(#[\SensitiveParameter] string $e164): string
    {
        return hash_hmac('sha256', $e164, $this->pepper);
    }
}

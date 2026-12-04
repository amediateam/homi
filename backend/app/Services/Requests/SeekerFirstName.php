<?php

namespace App\Services\Requests;

use App\Exceptions\Identity\InitDataExpired;
use App\Exceptions\Identity\InvalidInitData;
use App\Models\User;
use App\Services\Identity\TelegramInitDataVerifier;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * The seeker's Telegram first name for the owner (WP-85, DEC-76, SEC-039): read from the `initData` of the current
 * launch, which the request method sends in its JSON body (SEC-REQ-003: the second body that accepts it; it issues no
 * token and does not count against the exchanges of sign-in).
 *
 * 1. `TelegramInitDataVerifier::verify()` with the lifetime of a session token (`access.token_ttl_minutes`) as its
 *    window — for this method only; the window of `POST /auth/telegram` stays its own;
 * 2. the value must be the caller's: its Telegram user id equals the seeker's;
 * 3. only then the `user` pair is decoded once more and `first_name` read (Bot API `WebAppUser`) — never `last_name`,
 *    `username` or `photo_url` — and normalised: NFC; control, format (bidi marks and overrides, zero-width
 *    characters) and private-use characters removed; whitespace runs collapsed to one space; trimmed; cut at 64
 *    characters. Empty after that is `null`.
 *
 * Any refusal is a `422` naming `init_data`, whose message holds nothing of the value. The name is returned to be stored
 * in `contact_requests.seeker_first_name` only; neither it nor the raw value is logged.
 */
final readonly class SeekerFirstName
{
    public const int MAX_LENGTH = 64;

    public function __construct(private TelegramInitDataVerifier $verifier) {}

    /** The normalised first name, `null` without one; a refusal is a `ValidationException` naming `init_data`. */
    public function from(#[\SensitiveParameter] string $raw, User $seeker): ?string
    {
        try {
            $launch = $this->verifier->verify($raw, max(60, Config::integer('access.token_ttl_minutes', 1440) * 60));
        } catch (InvalidInitData|InitDataExpired) {
            throw self::refused();
        }

        if ($seeker->telegram_user_id === null || $launch->telegramUserId !== $seeker->telegram_user_id) {
            throw self::refused();
        }

        return self::normalise(self::firstName($raw));
    }

    /** The normalised form of a first name, `null` when nothing is left. */
    public static function normalise(?string $name): ?string
    {
        if ($name === null || ! mb_check_encoding($name, 'UTF-8')) {
            return null;
        }

        $name = Normalizer::normalize($name, Normalizer::FORM_C);

        if (! is_string($name)) {
            return null;
        }

        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cs}]+/u', '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $name = rtrim(mb_substr($name, 0, self::MAX_LENGTH));

        return $name === '' ? null : $name;
    }

    /** `first_name` of the `user` pair of a value already verified. */
    private static function firstName(#[\SensitiveParameter] string $raw): ?string
    {
        foreach (explode('&', $raw) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');

            if (urldecode($key) !== 'user') {
                continue;
            }

            $user = json_decode(urldecode($value), true);
            $name = is_array($user) ? ($user['first_name'] ?? null) : null;

            return is_string($name) ? $name : null;
        }

        return null;
    }

    private static function refused(): ValidationException
    {
        return ValidationException::withMessages(['init_data' => 'The launch data cannot be verified.']);
    }
}

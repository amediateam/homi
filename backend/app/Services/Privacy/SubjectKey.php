<?php

namespace App\Services\Privacy;

use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Models\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;

/**
 * The subject hash of the erasure ledger (WP-47): HMAC-SHA-256 with `erasure.subject_key` (`ERASURE_SUBJECT_KEY`) over
 * the user's Telegram id in decimal, or over `user:<internal id>` for a user without one (a staff account); 64 hex
 * digits. The key must hold at least 32 bytes. Outside `local` and `testing` a shorter one refuses (`ErasureKeyMissing`
 * from `hash()`, `null` from `tryHash()`); there a fixed key that is no secret stands in, so a developer's machine and
 * the tests that set no key of their own still erase. Neither the key nor the hashed value is ever logged.
 */
final class SubjectKey
{
    public const int MIN_BYTES = 32;

    /** The stand-in of `local` and `testing`; never used anywhere else. */
    private const string LOCAL_KEY = 'homi-local-erasure-subject-key-not-a-secret';

    /** @throws ErasureKeyMissing */
    public static function hash(User $user): string
    {
        return self::hashValue(self::subjectOf($user));
    }

    /** The hash of the Telegram id as a first contact sees it, or `null` while the key is unusable. */
    public static function tryHashTelegramId(int $telegramUserId): ?string
    {
        $key = self::key();

        return $key === null ? null : hash_hmac('sha256', (string) $telegramUserId, $key);
    }

    /**
     * The hash of a subject value as `subjectOf()` builds it.
     *
     * @throws ErasureKeyMissing
     */
    public static function hashValue(#[\SensitiveParameter] string $subject): string
    {
        $key = self::key() ?? throw ErasureKeyMissing::make();

        return hash_hmac('sha256', $subject, $key);
    }

    /** What the hash is taken over: the Telegram id in decimal, else `user:<internal id>`. */
    public static function subjectOf(User $user): string
    {
        return $user->telegram_user_id !== null ? (string) $user->telegram_user_id : 'user:'.$user->getKey();
    }

    /** @throws ErasureKeyMissing outside `local` and `testing` while the key is unusable */
    public static function ensureUsable(): void
    {
        if (self::key() === null) {
            throw ErasureKeyMissing::make();
        }
    }

    private static function key(): ?string
    {
        $key = Config::get('erasure.subject_key');

        if (is_string($key) && strlen($key) >= self::MIN_BYTES) {
            return $key;
        }

        return App::environment(['local', 'testing']) ? self::LOCAL_KEY : null;
    }
}

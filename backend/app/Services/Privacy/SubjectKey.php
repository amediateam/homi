<?php

namespace App\Services\Privacy;

use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The subject hash of the erasure ledger (WP-47): HMAC-SHA-256 with `erasure.subject_key` (`ERASURE_SUBJECT_KEY`) over
 * the user's Telegram id in decimal, or over `user:<internal id>` for a user without one (a staff account); 64 hex
 * digits. The key must hold at least 32 bytes. Outside `local` and `testing` an unusable key fails closed where the risk
 * is: an erasure and the replay refuse (`ErasureKeyMissing` from `hash()`), and no new Telegram user is created
 * (`null` from `tryHashTelegramId()`, refused by `UserResolver::createForTelegramId()` with one critical line at most
 * once an hour per process, `reportUnusableForNewUsers()`), because a returning blocked subject could not be found
 * (DEC-116). The application still boots, so `composer install` and the deploy's commands run. In `local` and
 * `testing` a fixed key that is no secret stands in, with one warning per process, so a developer's machine and the
 * tests that set no key of their own still erase.
 *
 * `keyId()` names the key without revealing it (the first 16 hex digits of an HMAC of a constant under it): every
 * ledger row and ledger object carries it, so a changed key is detected instead of silently matching nobody. `sign()`
 * is the HMAC of the ledger's objects under the same key. Neither the key nor the hashed value is ever logged.
 */
final class SubjectKey
{
    public const int MIN_BYTES = 32;

    /** The stand-in of `local` and `testing`; never used anywhere else. */
    private const string LOCAL_KEY = 'homi-local-erasure-subject-key-not-a-secret';

    /** What the key id is the HMAC of. */
    private const string KEY_ID_INPUT = 'homi-erasure-key-id';

    /** The domain of the ledger objects' signature. */
    private const string SIGNATURE_DOMAIN = 'homi-erasure-ledger-v1';

    /** Whether the stand-in's warning was logged in this process. */
    private static bool $warned = false;

    /** When this process last logged that new users are refused, as a Unix time. */
    private static ?int $refusalLoggedAt = null;

    /** @throws ErasureKeyMissing */
    public static function hash(User $user): string
    {
        return self::hashValue(self::subjectOf($user));
    }

    /** The hash of the Telegram id as a first contact sees it, or `null` while the key is unusable. */
    public static function tryHashTelegramId(#[\SensitiveParameter] int $telegramUserId): ?string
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

    /** Whether `erasure.subject_key` itself is usable (at least `MIN_BYTES`), without the stand-in. */
    public static function configured(): bool
    {
        $key = Config::get('erasure.subject_key');

        return is_string($key) && strlen($key) >= self::MIN_BYTES;
    }

    /** The id of the key in use (16 hex digits), or `null` while it is unusable. */
    public static function keyId(): ?string
    {
        $key = self::key();

        return $key === null ? null : substr(hash_hmac('sha256', self::KEY_ID_INPUT, $key), 0, 16);
    }

    /**
     * The signature of a ledger object's fields, in order, under the key in use.
     *
     * @param  list<string>  $fields
     *
     * @throws ErasureKeyMissing
     */
    public static function sign(array $fields): string
    {
        $key = self::key() ?? throw ErasureKeyMissing::make();

        return hash_hmac('sha256', self::SIGNATURE_DOMAIN."\n".implode("\n", $fields), $key);
    }

    /** One critical line, at most once an hour per process: no new Telegram user while the key is unusable. */
    public static function reportUnusableForNewUsers(): void
    {
        $now = CarbonImmutable::now()->getTimestamp();

        if (self::$refusalLoggedAt === null || $now - self::$refusalLoggedAt >= 3600) {
            self::$refusalLoggedAt = $now;
            Log::critical('ERASURE_SUBJECT_KEY is blank or shorter than 32 bytes: no new Telegram user is created until it is set.');
        }
    }

    /** Lets the next refusal log again (tests). */
    public static function forgetRefusalLog(): void
    {
        self::$refusalLoggedAt = null;
    }

    /** Lets the next use of the stand-in warn again (tests). */
    public static function forgetStandInWarning(): void
    {
        self::$warned = false;
    }

    private static function key(): ?string
    {
        if (self::configured()) {
            return Config::string('erasure.subject_key');
        }

        if (! App::environment(['local', 'testing'])) {
            return null;
        }

        if (! self::$warned) {
            self::$warned = true;
            Log::warning('ERASURE_SUBJECT_KEY is blank or short: the fixed stand-in key of local and testing hashes the erasure subjects.');
        }

        return self::LOCAL_KEY;
    }
}

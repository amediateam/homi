<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Config;
use JsonException;
use RuntimeException;

/**
 * The payload of the update ledger (WP-50, SEC-REQ-036): the JSON of the redacted update, encrypted with the ledger's
 * own key `telegram.updates.encryption_key` (`base64:` + 32 bytes, cipher `aes-256-cbc`), never `APP_KEY`. The key is
 * read at each call, so the encrypter is never cached. A blank or malformed key, and a key equal to `APP_KEY`, make
 * every call throw: no payload is ever stored in clear text or under the application key.
 *
 * `insertOrIgnore` bypasses Eloquent casts, so `UpdateLedger` and the job call `seal()` themselves.
 *
 * @implements CastsAttributes<array<array-key, mixed>, array<array-key, mixed>>
 */
final class EncryptedJsonPayload implements CastsAttributes
{
    private const string CIPHER = 'aes-256-cbc';

    private const string SUPPORT_ENVELOPE = 'support_update_v1';

    /**
     * The ciphertext of an update.
     *
     * @param  array<array-key, mixed>  $payload
     *
     * @throws RuntimeException when the ledger key is not configured
     * @throws JsonException
     */
    public static function seal(#[\SensitiveParameter] array $payload): string
    {
        return self::encrypter()->encryptString(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Keeps provenance outside the support payload, so a duplicate can queue the original bot even after an id changes hands.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function sealSupport(#[\SensitiveParameter] array $payload): string
    {
        return self::seal([self::SUPPORT_ENVELOPE => $payload]);
    }

    public static function wasAcceptedAsSupport(string $sealed): bool
    {
        return self::supportPayload(self::decrypt($sealed)) !== null;
    }

    /** @param  array<array-key, mixed>  $record
     * @return array<array-key, mixed>|null
     */
    private static function supportPayload(#[\SensitiveParameter] array $record): ?array
    {
        $payload = $record[self::SUPPORT_ENVELOPE] ?? null;

        return count($record) === 1 && is_array($payload) ? $payload : null;
    }

    /**
     * The update of a ciphertext.
     *
     * @return array<array-key, mixed>
     *
     * @throws RuntimeException when the ledger key is not configured, or the value is not a payload sealed with it
     */
    public static function open(string $sealed): array
    {
        $record = self::decrypt($sealed);

        return self::supportPayload($record) ?? $record;
    }

    /** @return array<array-key, mixed> */
    private static function decrypt(string $sealed): array
    {
        $payload = json_decode(self::encrypter()->decryptString($sealed), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($payload)) {
            throw new RuntimeException('A ledger payload is not a JSON object.');
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<array-key, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return is_string($value) ? self::open($value) : null;
    }

    /**
     * @param  array<array-key, mixed>|null  $value
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::seal($value);
    }

    /** @throws RuntimeException */
    private static function encrypter(): Encrypter
    {
        $raw = Config::get('telegram.updates.encryption_key');
        $key = is_string($raw) && str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : false;

        if (! is_string($key) || ! Encrypter::supported($key, self::CIPHER)) {
            throw new RuntimeException('The update ledger key (TELEGRAM_UPDATES_ENCRYPTION_KEY) is not configured: it must be "base64:" and 32 random bytes.');
        }

        $appKey = Config::get('app.key');

        if (is_string($appKey) && ($appKey === $raw || (str_starts_with($appKey, 'base64:') && base64_decode(substr($appKey, 7), true) === $key))) {
            throw new RuntimeException('The update ledger key (TELEGRAM_UPDATES_ENCRYPTION_KEY) must differ from APP_KEY.');
        }

        return new Encrypter($key, self::CIPHER);
    }
}

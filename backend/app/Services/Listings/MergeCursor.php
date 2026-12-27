<?php

namespace App\Services\Listings;

use App\Enums\ListingSort;
use App\Services\Sources\Legacy\LegacyFeedCursor;
use JsonException;

/**
 * The mixed and native feeds share a cursor (WP-86, WP-100). It is `m1.` + base64url (no padding) of
 * `{"s": <sort>, "l": <legacy state or null>, "n": <native position>}`.
 *
 * - `s` — the sort it was made for. Both feeds end the list quietly on a cursor of another sort.
 * - `l` — `LegacyFeedCursor::state()`, which resumes the legacy stream (its `c` goes on to legacy, so it is checked by
 *   the rules of `LegacyFeedCursor`), or `null` when the legacy stream has ended. The native feed ignores it and writes `null`.
 * - `n` — `[key, number]` of the last native item delivered (`FeedSortKey`; the key may be `null`), `[]` before the
 *   first one, or `null` when the native stream has ended.
 *
 * It comes back from the client, so `decode()` refuses anything it did not write: more than `MAX_BYTES`, another
 * prefix, a character outside base64url, a body that is not a JSON object of exactly `s`, `l` and `n` in those forms,
 * or a non-positive number. A channel listing can resume the native feed below the owner floor.
 */
final readonly class MergeCursor
{
    public const string PREFIX = 'm1.';

    /** The longest cursor taken back, as `ListingFeedRequest` allows. */
    public const int MAX_BYTES = 512;

    /** @param  array{0: float|null, 1: int}|array{}|null  $native */
    public function __construct(public ListingSort $sort, public ?LegacyFeedCursor $legacy, public ?array $native) {}

    /** The encoded cursor, or `null` when it would be longer than `MAX_BYTES`. */
    public function encode(): ?string
    {
        $json = json_encode(
            ['s' => $this->sort->value, 'l' => $this->legacy?->state(), 'n' => $this->native],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $encoded = self::PREFIX.rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return strlen($encoded) <= self::MAX_BYTES ? $encoded : null;
    }

    /** The cursor, or `null` for an invalid encoding or state. */
    public static function decode(string $cursor): ?self
    {
        if (strlen($cursor) > self::MAX_BYTES || ! str_starts_with($cursor, self::PREFIX)) {
            return null;
        }

        $body = substr($cursor, strlen(self::PREFIX));
        $json = preg_match('/^[A-Za-z0-9_-]+$/D', $body) === 1 ? base64_decode(strtr($body, '-_', '+/'), true) : false;

        if ($json === false) {
            return null;
        }

        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data) || count($data) !== 3 || ! array_key_exists('s', $data) || ! array_key_exists('l', $data) || ! array_key_exists('n', $data)) {
            return null;
        }

        $sort = is_string($data['s']) ? ListingSort::tryFrom($data['s']) : null;
        $legacy = $data['l'] === null ? null : LegacyFeedCursor::fromState($data['l']);
        $native = self::native($data['n']);

        if ($sort === null || ($data['l'] !== null && $legacy === null) || $native === false) {
            return null;
        }

        return new self($sort, $legacy, $native);
    }

    /** @return array{0: float|null, 1: int}|array{}|null|false `false` when the value is not a native position */
    private static function native(mixed $value): array|null|false
    {
        if ($value === null || $value === []) {
            return $value;
        }

        if (! is_array($value) || ! array_is_list($value) || count($value) !== 2) {
            return false;
        }

        [$key, $number] = $value;

        if (($key !== null && ! is_int($key) && ! (is_float($key) && is_finite($key))) || ! is_int($number) || $number < 1) {
            return false;
        }

        return [$key === null ? null : (float) $key, $number];
    }
}

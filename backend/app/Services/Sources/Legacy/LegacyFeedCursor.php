<?php

namespace App\Services\Sources\Legacy;

use App\Services\Listings\ListingNumber;
use JsonException;

/**
 * The cursor of the legacy feed (WP-42, "Feed paging and top-up"): `l1.` + base64url (no padding) of
 * `{"c": <legacy cursor of the page to resume, null for the first>, "o": <position in that page to resume from>}`, and
 * since WP-86 `"a": <the number of the item just before that position>` when the position is inside a page. The page
 * is read again on resume, and the first page changes as listings arrive or leave: `LegacyListingSource::feedSlice()`
 * resumes right after `a` in that page or, when arrivals pushed it there, in the next one, else at `o`; so an arrival
 * above the cut repeats nothing and a departure above it skips nothing. A cursor without `a` (made before WP-86)
 * resumes at `o`.
 *
 * It comes back from the client and its `c` goes on to legacy, so `decode()` refuses anything it did not write: more
 * than `MAX_BYTES`, another prefix (a stub cursor after a flag switch), a character outside base64url, a body that is
 * not a JSON object of exactly `c` (a non-empty string of at most `MAX_LEGACY_BYTES` bytes, or `null`), `o` (a whole
 * number ≥ 0 below `MAX_OFFSET`) and, optionally, `a` (a legacy listing number: ≥ 1, below the native floor; only
 * with `o` ≥ 1, as the anchor is the item before the position). The feed answers such a cursor with an empty page and a `null` cursor.
 *
 * The caps agree: legacy's cursor is at most `MAX_LEGACY_BYTES` (a longer one is a contract error of the feed page,
 * `ListingSummaryTranslator::page()`), and such a cursor without JSON escapes encodes in at most 365 bytes, inside
 * `MAX_BYTES`. One whose escapes (`"`, `\`, control characters) push it past `MAX_BYTES` ends the list with a logged
 * contract error (`LegacyListingSource`), never a cursor the client could not send back.
 */
final readonly class LegacyFeedCursor
{
    public const string PREFIX = 'l1.';

    /** The longest cursor taken back, as `ListingFeedRequest` allows. */
    public const int MAX_BYTES = 512;

    /** The longest legacy cursor passed on (`next_cursor` of a legacy feed page). */
    public const int MAX_LEGACY_BYTES = 256;

    /** A position in a legacy page is below this; legacy pages hold 20. */
    public const int MAX_OFFSET = 100;

    public function __construct(public ?string $legacy, public int $offset, public ?int $anchor = null) {}

    public function encode(): string
    {
        $json = json_encode($this->state(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::PREFIX.rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** The cursor, or `null` for one this feed did not give. */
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
            $data = json_decode($json, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return self::fromState($data);
    }

    /**
     * The decoded body `{"c": …, "o": …}`, also as the `l` part of the mixed feed's `m1.` cursor (WP-86,
     * `MergeCursor`), which carries this state unencoded.
     *
     * @return array{c: string|null, o: int, a?: int}
     */
    public function state(): array
    {
        return $this->anchor === null ? ['c' => $this->legacy, 'o' => $this->offset] : ['c' => $this->legacy, 'o' => $this->offset, 'a' => $this->anchor];
    }

    /** The state `state()` wrote, by the rules of `decode()`; `null` for anything else. */
    public static function fromState(mixed $data): ?self
    {
        if (! is_array($data) || ! array_key_exists('c', $data) || ! array_key_exists('o', $data)
            || count($data) !== (array_key_exists('a', $data) ? 3 : 2)) {
            return null;
        }

        ['c' => $legacy, 'o' => $offset] = $data;
        $anchor = $data['a'] ?? null;

        if (($legacy !== null && (! is_string($legacy) || $legacy === '' || strlen($legacy) > self::MAX_LEGACY_BYTES))
            || ! is_int($offset) || $offset < 0 || $offset >= self::MAX_OFFSET
            || (array_key_exists('a', $data) && (! is_int($anchor) || $anchor < 1 || ListingNumber::isNative($anchor) || $offset < 1))) {
            return null;
        }

        return new self($legacy, $offset, $anchor);
    }
}

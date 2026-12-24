<?php

namespace App\Telegram\DeepLinks;

use App\Enums\Telegram\StartPayloadKind;

/**
 * The strict parser of a `/start` payload (WP-52, section 2; `04` §6.1). Order: (1) longer than 64 bytes or a
 * character outside `[A-Za-z0-9_-]` → `Unknown`, not storable; (2) one trailing `--v[a-z0-9]{10}` → the visit;
 * (3) one trailing `--l<positive number>` → the listing; (3b) of a `go_…` payload with neither suffix, one trailing
 * `--c[a-z0-9]{16}` → the click of a Meta ad (WP-63); (4) the rest lower-cased and matched: `s_web`,
 * `s_web_<tag>` (tag `[a-z0-9_-]{1,40}`), `s_seo[_uz|_en][_<slice>]`, `s_friend`, `s_<source>` (source
 * `[a-z0-9]{1,40}`), `l_<positive number>`, `go_<code>` (code `[a-z0-9_]{1,32}`); a listing suffix goes with an `s_…`
 * kind only. An `s_…` payload whose own
 * part (without the visit and listing suffixes, `-` and `_`) holds nine digits in a row is `Unknown` and not storable
 * (a phone number in a tag, a source or a slice). Anything else is `Unknown` with its raw value only — no visit, no
 * listing — and not storable when the value without `-` and `_` holds nine digits in a row (a phone number typed after
 * `/start`; security review F4).
 *
 * The click part never reaches `raw`: an `Ad` answers `go_<code>` as its raw value, and a `go_…` payload that does not
 * fit but holds a click part is `Unknown` and not storable. An `Ad` whose code holds nine digits in a row keeps its kind
 * and click and is not storable. Pure.
 */
final class StartPayloadParser
{
    private const string NUMBER = '[1-9][0-9]{0,18}';

    public static function parse(string $raw): StartPayload
    {
        if (strlen($raw) > 64 || preg_match('/^[A-Za-z0-9_-]*$/D', $raw) !== 1) {
            return new StartPayload(StartPayloadKind::Unknown, $raw, false);
        }

        $owner = match (strtolower($raw)) {
            'owner_new', 'owner-new' => StartPayloadKind::OwnerNew,
            'owner_phone' => StartPayloadKind::OwnerPhone,
            default => null,
        };

        if ($owner !== null) {
            return new StartPayload($owner, $raw, true);
        }

        $rest = $raw;
        $visit = null;
        $listing = null;

        if (preg_match('/^(.*)--v([a-z0-9]{10})$/Ds', $rest, $m) === 1) {
            [$rest, $visit] = [$m[1], $m[2]];
        }

        if (preg_match('/^(.*)--l('.self::NUMBER.')$/Ds', $rest, $m) === 1 && self::number($m[2]) !== null) {
            [$rest, $listing] = [$m[1], self::number($m[2])];
        }

        if ($visit === null && $listing === null && preg_match('/^(go_[a-z0-9_]{1,32})(?-i:--c([a-z0-9]{16}))?$/Di', $rest, $m) === 1) {
            $code = strtolower($m[1]);

            return new StartPayload(StartPayloadKind::Ad, $code, preg_match('/[0-9]{9}/', str_replace('_', '', $code)) !== 1, clickToken: $m[2] ?? null);
        }

        if (preg_match('/^go_.*--c[a-z0-9]{16}/i', $raw) === 1) {
            return new StartPayload(StartPayloadKind::Unknown, $raw, false);
        }

        $rest = strtolower($rest);
        $unknown = new StartPayload(StartPayloadKind::Unknown, $raw, preg_match('/[0-9]{9}/', str_replace(['-', '_'], '', $raw)) !== 1);

        if (preg_match('/^l_('.self::NUMBER.')$/D', $rest, $m) === 1) {
            $number = self::number($m[1]);

            return $listing !== null || $number === null ? $unknown : new StartPayload(StartPayloadKind::AppListing, $raw, true, visitId: $visit, listingNumber: $number);
        }

        if (preg_match('/[0-9]{9}/', str_replace(['-', '_'], '', $rest)) === 1) {
            return new StartPayload(StartPayloadKind::Unknown, $raw, false);
        }

        $parsed = match (true) {
            $rest === 's_web' => [StartPayloadKind::Web, 'web', null, null, null],
            preg_match('/^s_web_([a-z0-9_-]{1,40})$/D', $rest, $m) === 1 => [StartPayloadKind::Web, 'web', $m[1], null, null],
            preg_match('/^s_seo(?:_(uz|en)(?=_|$))?(?:_([a-z0-9_-]+))?$/D', $rest, $m) === 1 => [StartPayloadKind::Seo, 'seo', null, ($m[1] ?? '') !== '' ? $m[1] : 'ru', ($m[2] ?? '') !== '' ? $m[2] : null],
            $rest === 's_friend' => [StartPayloadKind::Friend, 'friend', null, null, null],
            // The no-access screen of an `l_<n>-bot…` link (WP-93); the only source with an underscore.
            $rest === 's_share_bot' => [StartPayloadKind::Source, 'share_bot', null, null, null],
            preg_match('/^s_([a-z0-9]{1,40})$/D', $rest, $m) === 1 => [StartPayloadKind::Source, $m[1], null, null, null],
            default => null,
        };

        if ($parsed === null) {
            return $unknown;
        }

        [$kind, $source, $tag, $seoLang, $seoSlice] = $parsed;

        return new StartPayload($kind, $raw, true, $source, $tag, $seoLang, $seoSlice, $visit, $listing);
    }

    /** A positive number that fits an integer, else null. */
    private static function number(string $digits): ?int
    {
        $number = filter_var($digits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($number) ? $number : null;
    }
}

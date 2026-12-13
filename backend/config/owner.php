<?php

use Illuminate\Support\Env;

/*
|--------------------------------------------------------------------------
| The owner cabinet (WP-80; WP-84 … WP-86 read the rest)
|--------------------------------------------------------------------------
| `enabled`: the switch of DEC-81. While it is off the cabinet's content is frozen (`403 owner_disabled`) and every
| way down stays open; `GET /api/v1/reference` reports it as `owner_enabled`. The servers leave
| OWNER_CABINET_ENABLED unset until DEC-81's gates; the local stack and the tests set it to true.
| `allowed_ids`: Telegram ids allowed to create, request a phone and publish while it is set (WP-84), split by commas
| or spaces; a value that is set but holds no valid id refuses everybody (`[0]`) rather than opening the cabinet. It is
| read raw, so `null`, `false` or `empty` (which `env()` turns into nothing) refuse everybody as well.
| `public`: native listings in the feed (WP-86), the lever that takes them all out at once. Blank or unset is on (a
| blank value reads as `''`, which a boolean cast would turn off); `true`, `1`, `yes` and `on` are on; any other value —
| `false`, `0`, `off`, `no` or a typo — is off, so the lever fails closed. It is read raw, so `null`, `(null)` and
| `empty` (which `env()` turns into nothing) are off as well; `(true)` is on and `(false)` off, as `env()` reads them.
| `renovations`: the cabinet's renovation codes with a name per locale, until legacy's `owner` list is known.
| `native_number_floor`: the first number of HOMI's own listings (`App\Services\Listings\ListingNumber`); the sequence
| `owner_listing_numbers` starts there (WP-84).
| `renovation_map` (WP-86): a cabinet renovation code → the long-rent codes of the filter it matches (the identity
| today); `merge.native_cap`: the most native rows the mixed feed reads for one search (the newest kept, RK-36).
| `shown_point` (WP-84, SEC-REQ-052): the shown point is derived from the owner and the `grid_m` Web-Mercator cell of
| the true point with `secret` (SHOWN_POINT_SECRET; blank works in `local` and `testing` only, with a fixed stand-in),
| `min_offset_m` … `max_offset_m` ground metres from the cell's centre; seekers see a circle of `geo_radius_m`.
| `drafts.max_open`: a new draft past this many open drafts of the account answers the newest of them instead (the
| storage bound of untouched-but-edited drafts until the purge of stale drafts, WP-84).
| `price_plausible` (DEC-119): the plausible monthly rent per currency, `[min, max]` inclusive — WP-90's client table;
| a save of a listing that is not a draft, and publish, refuse a price outside it.
| `phone_window_minutes` (WP-84 part B): how long `POST /owner/listings/{id}/phone-request` waits for the owner's
| contact in the bot. `consent_version`: the version of the privacy text the phone step shows (WP-81, DEC-87); raise it
| in the same PR as any change of that text. `moderator_ids` (OWNER_MODERATOR_IDS): the operators WP-89 tells; empty =
| no notice. `checks.agent`: the realtor signal of DEC-77 (three legacy numbers of the key, or an `author_marks` row),
| the kill switch of SEC-REQ-045; `checks.rule_version` names the rules in `owner_check_results`. `holds`: an automatic
| hold is reminded once after `remind_after_hours` (DEC-83); nothing releases it by time. `retention_days`: the purge of
| a listing after it left the feed; `drafts.max_age_days`: an unchanged draft is deleted; `denials.max_age_days`: a
| deny-list entry after its last hit. `medians.max_age_days`: a harvested median older than this is ignored.
| `demand`: `GET /owner/demand` caches an answer `cache_minutes` and gives the count from `exact_from` (DEC-84).
| `limits.requests` (WP-85): a seeker's contact requests — `day` a Tashkent day (REQUEST_LIMIT_DAY), `week` the last
| 7 × 24 hours (REQUEST_LIMIT_WEEK), the pause of `pause_minutes` (REQUEST_PAUSE_MINUTES) after `burst` requests within
| that many minutes, and `per_listing_day` new requests one listing takes a Tashkent day; a blank or invalid key keeps
| the default. `requests`: an unanswered request expires after `expire_hours` (REQUEST_EXPIRE_HOURS); the owner may
| undo an answer for `undo_minutes` and mark a given request late for `late_days`; `response_minutes` is the median of
| the owner's last `response_sample` answers, `null` below `response_minimum`, cached `response_cache_minutes`; the
| texts of a closed request are erased after `texts_retention_days`; one warning is logged when `agent_alert.owners`
| owners mark one seeker within `agent_alert.days`.
*/

$positive = static function (string $key, int $default): int {
    $raw = Env::getRepository()->get($key);

    return is_string($raw) && ctype_digit(trim($raw)) && (int) trim($raw) > 0 ? (int) trim($raw) : $default;
};

return [
    'enabled' => filter_var(Env::getRepository()->get('OWNER_CABINET_ENABLED'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true,
    'allowed_ids' => (static function (string $raw): array {
        $ids = array_values(array_map('intval', array_filter(preg_split('/[\s,;]+/', $raw) ?: [], static fn (string $id): bool => ctype_digit($id) && $id !== str_repeat('0', strlen($id)))));

        return trim($raw) !== '' && $ids === [] ? [0] : $ids;
    })((string) Env::getRepository()->get('OWNER_CABINET_ALLOWED_IDS')),
    'public' => (static function (?string $raw): bool {
        if ($raw === null || trim($raw) === '') {
            return true;
        }

        return filter_var(trim(trim($raw), '()'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true;
    })(Env::getRepository()->get('OWNER_LISTINGS_PUBLIC')),
    'limits' => [
        'listings' => 2,
        'photos' => 10,
        'requests' => [
            'day' => $positive('REQUEST_LIMIT_DAY', 10),
            'week' => $positive('REQUEST_LIMIT_WEEK', 30),
            'pause_minutes' => $positive('REQUEST_PAUSE_MINUTES', 10),
            'burst' => 3,
            'per_listing_day' => 30,
        ],
    ],
    'requests' => [
        'expire_hours' => $positive('REQUEST_EXPIRE_HOURS', 48),
        'undo_minutes' => 10,
        'late_days' => 7,
        'response_sample' => 20,
        'response_minimum' => 3,
        'response_cache_minutes' => 10,
        'texts_retention_days' => 90,
        'agent_alert' => ['owners' => 3, 'days' => 30],
    ],
    'renovations' => [
        ['code' => 'euro', 'name' => ['ru' => 'Евроремонт', 'uz' => 'Yevroremont', 'en' => 'Euro-style renovation']],
        ['code' => 'cosmetic', 'name' => ['ru' => 'Косметический ремонт', 'uz' => 'Kosmetik taʼmir', 'en' => 'Cosmetic repair']],
        ['code' => 'none', 'name' => ['ru' => 'Без ремонта', 'uz' => 'Taʼmirsiz', 'en' => 'No renovation']],
    ],
    'native_number_floor' => 10000000,
    'renovation_map' => ['euro' => ['euro'], 'cosmetic' => ['cosmetic'], 'none' => ['none']],
    'merge' => ['native_cap' => 1000],
    'shown_point' => [
        'secret' => (string) env('SHOWN_POINT_SECRET', ''),
        'grid_m' => 100,
        'min_offset_m' => 50,
        'max_offset_m' => 420,
    ],
    'geo_radius_m' => 500,
    'price_plausible' => [
        'USD' => [10, 9999],
        'UZS' => [100000, 119999999],
    ],
    'phone_window_minutes' => 10,
    'consent_version' => '2026-12-04',
    'moderator_ids' => array_values(array_map('intval', array_filter(preg_split('/[\s,;]+/', (string) env('OWNER_MODERATOR_IDS', '')) ?: [], static fn (string $id): bool => ctype_digit($id)))),
    'checks' => [
        'agent' => true,
        'agent_min_numbers' => 3,
        'rule_version' => '2026-12-04',
    ],
    'holds' => ['remind_after_hours' => 24],
    'notices' => [
        'similar_count' => 3,
        'similar_price_band' => 0.2,
        'retention_days' => 90,
        'request_burst' => 5,
        'edit_interval_minutes' => 60,
    ],

    'retention_days' => 90,
    'drafts' => ['max_open' => 10, 'max_age_days' => 180],
    'denials' => ['max_age_days' => 1095],
    'medians' => ['max_age_days' => 60],
    'demand' => ['cache_minutes' => 5, 'exact_from' => 5],
];

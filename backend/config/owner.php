<?php

/*
|--------------------------------------------------------------------------
| The owner cabinet (WP-80; WP-84 … WP-86 read the rest)
|--------------------------------------------------------------------------
| `enabled`: the switch of DEC-81. While it is off the cabinet's content is frozen (`403 owner_disabled`) and every
| way down stays open; `GET /api/v1/reference` reports it as `owner_enabled`. The servers leave
| OWNER_CABINET_ENABLED unset until DEC-81's gates; the local stack and the tests set it to true.
| `allowed_ids`: Telegram ids allowed to create, request a phone and publish while it is set (WP-84).
| `public`: native listings in the feed (WP-86); only `false` turns it off — a blank value reads as `''`, which a
| boolean cast would turn off too.
| `renovations`: the cabinet's renovation codes with a name per locale, until legacy's `owner` list is known.
| `native_number_floor`: the first number of HOMI's own listings (`App\Services\Listings\ListingNumber`); the sequence
| `owner_listing_numbers` starts there (WP-84).
| `shown_point` (WP-84, SEC-REQ-052): the shown point is derived from the owner and the `grid_m` Web-Mercator cell of
| the true point with `secret` (SHOWN_POINT_SECRET; blank works in `local` and `testing` only, with a fixed stand-in),
| `min_offset_m` … `max_offset_m` ground metres from the cell's centre; seekers see a circle of `geo_radius_m`.
| `drafts.max_open`: a new draft past this many open drafts of the account answers the newest of them instead (the
| storage bound of untouched-but-edited drafts until the purge of stale drafts, WP-84).
| `price_plausible` (DEC-119): the plausible monthly rent per currency, `[min, max]` inclusive — WP-90's client table;
| a save of a listing that is not a draft, and publish, refuse a price outside it.
*/

return [
    'enabled' => (bool) env('OWNER_CABINET_ENABLED', false),
    'allowed_ids' => array_values(array_map('intval', array_filter(array_map('trim', explode(',', (string) env('OWNER_CABINET_ALLOWED_IDS', ''))), static fn (string $id): bool => ctype_digit($id)))),
    'public' => env('OWNER_LISTINGS_PUBLIC') !== false,
    'limits' => [
        'listings' => 2,
        'photos' => 10,
        'requests' => ['day' => 10, 'week' => 30, 'pause_minutes' => 10],
    ],
    'renovations' => [
        ['code' => 'euro', 'name' => ['ru' => 'Евроремонт', 'uz' => 'Yevroremont', 'en' => 'Euro-style renovation']],
        ['code' => 'cosmetic', 'name' => ['ru' => 'Косметический ремонт', 'uz' => 'Kosmetik taʼmir', 'en' => 'Cosmetic repair']],
        ['code' => 'none', 'name' => ['ru' => 'Без ремонта', 'uz' => 'Taʼmirsiz', 'en' => 'No renovation']],
    ],
    'native_number_floor' => 10000000,
    'shown_point' => [
        'secret' => (string) env('SHOWN_POINT_SECRET', ''),
        'grid_m' => 100,
        'min_offset_m' => 50,
        'max_offset_m' => 420,
    ],
    'geo_radius_m' => 500,
    'drafts' => ['max_open' => 10],
    'price_plausible' => [
        'USD' => [10, 9999],
        'UZS' => [100000, 119999999],
    ],
];

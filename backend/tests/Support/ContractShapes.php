<?php

namespace Tests\Support;

/**
 * The expected `JsonShape` of each `/api/v1` answer (WP-11 …): the stub contract tests assert them, and the
 * contract tests of the legacy and native drivers (WP-42, WP-48) assert the same constants.
 */
final class ContractShapes
{
    /** The object of `GET /api/v1/me`, also `data.user` of a sign-in (WP-11). */
    public const array ME = [
        'locale' => 'string', 'locale_chosen' => 'bool', 'currency' => 'string', 'theme' => 'string',
        'city' => 'string', 'city_chosen' => 'bool', 'team' => 'bool',
        'analytics' => ['distinct_id' => 'string', 'autocapture' => 'bool', 'replay' => 'bool', 'replay_rate' => 'float|int'],
        'owner' => ['pending' => 'int', 'has_listings' => 'bool', 'waitlisted' => 'bool'],
    ];

    /** The object of `GET /api/v1/settings` and of `PATCH /api/v1/settings` (WP-11). */
    public const array SETTINGS = [
        'locale' => 'string', 'currency' => 'string', 'theme' => 'string', 'city' => 'string',
        'quiet_hours' => ['from' => 'int', 'to' => 'int'],
        'digest_hours' => ['*' => 'int'],
        'card_style' => 'string',
        'options' => [
            'locales' => ['*' => ['code' => 'string', 'name' => 'string']],
            'currencies' => ['*' => ['code' => 'string', 'name' => 'string']],
            'quiet_hours' => ['*' => ['from' => 'int', 'to' => 'int']],
            'digest_hours' => ['*' => ['*' => 'int']],
        ],
    ];

    /**
     * The contract of `GET /api/v1/reference` (WP-11): public, per locale, HOMI's configuration added for every driver.
     * A JSON number without a fraction decodes as an int, so rates and coordinates are `float|int`.
     */
    public const array REFERENCE = [
        'success' => 'bool',
        'data' => [
            'bot' => ['username' => 'string', 'support_username' => 'string'],
            'limits' => ['radars' => 'int', 'owner_listings' => 'int', 'owner_photos' => 'int', 'requests' => ['day' => 'int', 'week' => 'int', 'pause_minutes' => 'int']],
            'radars_enabled' => 'bool',
            'owner_enabled' => 'bool',
            'rich_cards_enabled' => 'bool',
            'translation_enabled' => 'bool',
            'meta_ads' => 'bool',
            'rates' => ['usd_uzs' => 'float|int'],
            'map' => ['tiles_url' => 'null'],
            'features' => ['*' => 'string'],
            'locales' => ['*' => ['code' => 'string', 'name' => 'string']],
            'cities' => ['*' => [
                'code' => 'string', 'name' => 'string', 'center' => ['lat' => 'float|int', 'lon' => 'float|int'], 'zoom' => 'int',
                'is_region' => 'bool', 'has_metro' => 'bool', 'has_median' => 'bool',
                'districts' => ['*' => ['code' => 'string', 'name' => 'string']],
                'zones' => ['*' => ['code' => 'string', 'name' => 'string']],
            ]],
            'renovations' => [
                'rent_long' => ['*' => ['code' => 'string', 'name' => 'string']],
                'rent_daily' => ['*' => ['code' => 'string', 'name' => 'string']],
                'sale' => ['*' => ['code' => 'string', 'name' => 'string']],
                'owner' => ['*' => ['code' => 'string', 'name' => 'string']],
            ],
            'appliances' => ['*' => ['code' => 'string', 'name' => 'string']],
            'price_presets' => ['rent_long' => ['*' => 'int'], 'rent_daily' => ['*' => 'int'], 'sale' => ['*' => 'int']],
        ],
        'meta' => ['source' => 'string'],
    ];

    /** The contract of `GET /api/v1/cities` (WP-11): one entry per city of the reference data, whole USD. */
    public const array CITIES = [
        'success' => 'bool',
        'data' => ['*' => [
            'code' => 'string',
            'counts' => ['rent_long' => 'int', 'rent_daily' => 'int', 'sale' => 'int'],
            'price_presets' => ['rent_long' => ['*' => 'int'], 'rent_daily' => ['*' => 'int'], 'sale' => ['*' => 'int']],
            'typical_price' => ['rent_long' => 'int', 'sale' => 'int'],
        ]],
        'meta' => ['source' => 'string'],
    ];

    /** A listing preview (WP-12): an item of every listing list and `data` of `GET /listings/{number}?preview=1`. */
    public const array LISTING_PREVIEW = [
        'number' => 'int', 'origin' => 'string', 'deal' => 'string', 'type' => 'string', 'title' => 'string',
        'price' => ['display' => 'string', 'period' => 'string', 'alt' => 'string', 'notes' => ['*' => 'string'], 'usd' => 'int', 'kind' => 'string'],
        'rooms' => 'int', 'area_total' => 'float|int', 'floor' => 'int', 'floors_total' => 'int',
        'district' => ['code' => 'string', 'name' => 'string'], 'place' => 'string', 'landmark' => 'string',
        'metro' => ['name' => 'string', 'km' => 'float|int'], 'center_km' => 'float|int',
        'location' => ['lat' => 'float|int', 'lon' => 'float|int'],
        'photos' => ['preview' => ['*' => 'string'], 'count' => 'int', 'cover' => 'string'],
        'has_video' => 'bool', 'pets_ok' => 'bool', 'is_owner' => 'bool', 'owner_verified' => 'bool', 'owner_self' => 'bool',
        'posted' => ['label' => 'string', 'when' => 'string', 'at' => 'string'],
        'status_text' => 'string', 'market' => ['label' => 'string', 'median_delta' => 'float|int', 'tone' => 'string'],
        'favorite' => 'bool', 'viewed' => 'bool', 'source_ref' => ['channel' => 'string', 'post_id' => 'int'],
    ];

    /** The full card of `GET /listings/{number}` (WP-12): the preview plus the card's parts, no phone (DEC-52). */
    public const array LISTING_DETAILS = [
        ...self::LISTING_PREVIEW,
        'photos' => ['preview' => ['*' => 'string'], 'count' => 'int', 'cover' => 'string', 'items' => ['*' => 'string']],
        'market' => ['label' => 'string', 'code' => 'string', 'median_delta' => 'float|int', 'tone' => 'string'],
        'facts' => ['*' => ['key' => 'string', 'label' => 'string', 'value' => 'string']],
        'nearby' => ['*' => ['kind' => 'string', 'name' => 'string', 'km' => 'float|int', 'note' => 'string']],
        'stats' => ['days_listed' => 'int', 'publications' => 'int', 'channels' => 'int', 'views' => 'int'],
        'price_history' => ['*' => ['at' => 'string', 'channel' => 'string', 'url' => 'string', 'text' => 'string', 'kind' => 'string', 'price_usd' => 'int', 'change_pct' => 'float|int']],
        'geo_radius_m' => 'int',
        'author' => ['kind' => 'string', 'label' => 'string', 'count' => 'int'],
        'owner_label' => 'string',
        'owner' => ['tier' => 'string', 'mine' => 'bool', 'listing_id' => 'string', 'entry' => 'bool', 'response_minutes' => 'int', 'description' => 'string'],
        'contact' => [
            'has_phone' => 'bool', 'contact_url' => 'string', 'contact_paid' => 'bool', 'mode' => 'string',
            'request' => ['status' => 'string', 'sent_at' => 'string'],
        ],
        'summary' => 'string',
        'offers' => ['*' => ['text' => 'string', 'url' => 'string']],
        'original' => ['text' => 'string', 'url' => 'string', 'deleted' => 'bool'],
        'sources' => ['*' => ['handle' => 'string', 'url' => 'string']],
        'comparison' => [
            'value' => 'float|int', 'own' => 'float|int', 'n' => 'int', 'metric' => 'string', 'scope' => 'string', 'rooms' => 'int',
            'near_class' => 'string', 'radius_km' => 'float|int', 'district' => 'string', 'place_value' => 'float|int', 'note' => 'string',
            'updated' => 'string', 'has_reason' => 'bool', 'price_usd' => 'int', 'price_per_m2' => 'float|int',
        ],
    ];

    /** The filters object (WP-12): the 25 keys in the documented order, in flow options and radars. */
    public const array FILTERS = [
        'city' => 'string', 'deal' => 'string', 'types' => ['*' => 'string'], 'districts' => ['*' => 'string'],
        'rooms_min' => 'int', 'rooms_max' => 'int', 'price_min' => 'int', 'price_max' => 'int', 'zones' => ['*' => 'string'],
        'near_metro' => 'bool', 'below_median' => 'bool', 'owner' => 'string', 'tenant' => 'string', 'pets' => 'bool',
        'pets_only' => 'bool', 'furnished' => 'bool', 'renovation' => ['*' => 'string'], 'floor_not_first' => 'bool',
        'floor_not_last' => 'bool', 'area_min' => 'int', 'area_max' => 'int', 'market' => 'string',
        'appliances' => ['*' => 'string'], 'posted_days' => 'int', 'polygon' => ['*' => ['*' => 'float|int']],
    ];

    /** `data` of `GET /listings/flow` (WP-12). */
    public const array FLOW = [
        'week' => 'int', 'days' => 'int',
        'options' => ['*' => ['code' => 'string', 'label' => 'string', 'rate' => 'string', 'count' => 'int', 'filters' => self::FILTERS]],
    ];

    /** `data` of `GET /listings/map` (WP-12); `with_point` since legacy release `index-CIa0Ldj2.js`. */
    public const array MAP = [
        'points' => ['*' => ['number' => 'int', 'origin' => 'string', 'lat' => 'float|int', 'lon' => 'float|int', 'label' => 'string', 'tone' => 'string', 'priced' => 'bool', 'usd' => 'int']],
        'total' => 'int',
        'with_point' => 'int',
    ];

    /** `data` of `POST /listings/{number}/contact` (WP-12), the only answer with the author's number. */
    public const array CONTACT = ['call_url' => 'string', 'expires_at' => 'string', 'phone' => 'string', 'phone_display' => 'string'];

    /** The answer of `GET /listings/count` and `GET /listings/new`; `count` is an integer in every case (fix of LB-API-055). */
    public const array LISTING_COUNT = ['success' => 'bool', 'data' => ['count' => 'int'], 'meta' => ['source' => 'string']];

    /** A blocked author of `GET /hidden` (WP-13); `label` is a masked phone or `@channel`. */
    public const array BLOCKED_AUTHOR = ['id' => 'string', 'kind' => 'string', 'label' => 'string', 'count' => 'int'];

    /** The answer of `PUT /listings/{number}/blocked-author` (WP-13). */
    public const array BLOCKED_AUTHOR_RESULT = [...self::BLOCKED_AUTHOR, 'listing_numbers' => ['*' => 'int']];

    /** `data` of `GET /hidden` (WP-13): both lists are always present. */
    public const array HIDDEN = ['listings' => ['*' => self::LISTING_PREVIEW], 'authors' => ['*' => self::BLOCKED_AUTHOR]];

    /** A radar (WP-13) without its preview; `GET /radars?include=previews` adds `preview`. */
    public const array RADAR = [
        'id' => 'string', 'active' => 'bool', 'mode' => 'string', 'hidden' => 'int', 'created_at' => 'string',
        'filters' => self::FILTERS,
    ];

    /** The preview of a radar (WP-13): at most five items, the count and the flow; null when not computed. */
    public const array RADAR_PREVIEW = [
        'items' => ['*' => self::LISTING_PREVIEW], 'count' => 'int', 'flow' => ['week' => 'int', 'days' => 'int'],
    ];

    /** The mutation result of `POST /radars` and `PUT /radars/{id}` (WP-13). */
    public const array RADAR_MUTATION = [
        'radar' => self::RADAR, 'kind' => 'string', 'starter' => 'int',
        'options' => ['*' => ['code' => 'string', 'label' => 'string', 'rate' => 'string', 'count' => 'int']],
        'relaxed' => ['*' => ['text' => 'string']],
    ];

    /** `data` of `GET /landing/live` (WP-13): public; no phone, no listing text, no author. */
    public const array LANDING_LIVE = [
        'now' => 'string', 'generated_at' => 'string', 'day' => 'int', 'week' => 'int',
        'latest' => ['*' => [
            'number' => 'int', 'rooms' => 'int', 'price_usd' => 'int', 'delta_pct' => 'int', 'tone' => 'string',
            'district' => ['code' => 'string', 'name' => 'string'], 'area' => 'float|int', 'seen_at' => 'string', 'link' => 'string',
        ]],
        'sheet' => ['all' => ['count' => 'int', 'per_day' => 'float|int'], 'demo' => ['count' => 'int', 'per_day' => 'float|int']],
        'showcase' => ['rent' => ['*' => ['district_code' => 'string', 'count' => 'int']], 'sale' => ['*' => ['district_code' => 'string', 'count' => 'int']]],
    ];

    /** The form of an owner listing (WP-80): every key present; the list's items leave `lat` and `lon` out. */
    public const array OWNER_FORM = [
        'city' => 'string', 'district_code' => 'string', 'landmark' => 'string', 'lat' => 'float|int', 'lon' => 'float|int',
        'room' => 'bool', 'rooms' => 'int', 'area_m2' => 'float|int', 'floor' => 'int', 'floors_total' => 'int', 'price' => 'int',
        'currency' => 'string', 'renovation' => 'string', 'furniture' => 'bool', 'tenants' => ['*' => 'string'], 'pets' => 'bool',
        'description' => 'string',
    ];

    /** The owner listing object (WP-80): the show answer and the owner's writes. */
    public const array OWNER_LISTING = [
        'id' => 'string', 'number' => 'int', 'status' => 'string', 'withdrawn' => 'bool', 'held' => 'bool', 'hold_reason' => 'string',
        'review' => 'bool', 'review_code' => 'string', 'refused' => 'bool', 'review_photos' => 'bool', 'published_at' => 'string',
        'photos' => ['*' => ['id' => 'string', 'url' => 'string']], 'form' => self::OWNER_FORM,
        'stats' => [
            'pending' => 'int', 'requests' => 'int', 'given' => 'int', 'sent' => 'int', 'opened' => 'int', 'favorites' => 'int',
            'days_listed' => 'int', 'daily' => ['*' => 'int'], 'price_delta' => 'float|int', 'price_tone' => 'string',
        ],
        'contact_mode' => 'string', 'phone_set' => 'bool', 'phone_display' => 'string', 'phone_error' => 'string',
        'reject_reason' => 'string', 'shown_point' => ['lat' => 'float|int', 'lon' => 'float|int', 'radius_m' => 'int'],
    ];

    /** An owner request (WP-80): the answer flags always present. */
    public const array OWNER_REQUEST = [
        'id' => 'string', 'name' => 'string', 'who' => 'string', 'people' => 'int', 'move_in' => 'string', 'message' => 'string',
        'status' => 'string', 'agent_marked' => 'bool', 'can_reason' => 'bool', 'can_undo' => 'bool', 'can_late' => 'bool',
    ];

    /** `data` of `GET /landing/pins` (WP-13): `bargains_week` is null and `medians` empty for sale. */
    public const array LANDING_PINS = [
        'generated_at' => 'string', 'bargains_week' => 'int',
        'pins' => ['*' => [
            'number' => 'int', 'x' => 'float|int', 'y' => 'float|int', 'rooms' => 'int', 'price_usd' => 'int', 'delta_pct' => 'int',
            'tone' => 'string', 'area' => 'float|int', 'floor' => 'int', 'floors_total' => 'int',
            'district' => ['code' => 'string', 'name' => 'string'], 'point' => 'string', 'photo_url' => 'string', 'link' => 'string',
            'age_min' => 'int', 'is_owner' => 'bool', 'in_all' => 'bool', 'in_rooms' => 'bool',
        ]],
        'medians' => ['*' => ['district_code' => 'string', 'rooms' => 'int', 'median_usd' => 'int', 'n' => 'int']],
    ];
}

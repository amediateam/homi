<?php

/*
|--------------------------------------------------------------------------
| Meta ads (WP-63, DEC-122, DEC-123)
|--------------------------------------------------------------------------
| The ad link `GET /go/{code}`, its click records and Meta's Conversions API; read through `App\Services\Ads\MetaAds`.
| Everything is off by default: while it is off no click is recorded and nothing is sent to Meta.
|
| - `enabled` (META_ADS_ENABLED): the switch. It counts only with both keys set; on with a key missing is off, with one
|   warning per hour.
| - `pixel_id` (META_PIXEL_ID) and `access_token` (META_CAPI_ACCESS_TOKEN, a secret, never logged): Meta's data source
|   and the token of its Conversions API.
| - `graph_version` (META_GRAPH_VERSION): the Graph API version of the address; v27.0 is the current one in Meta's
|   documentation as read on 2026-12-24.
| - `test_event_code` (META_TEST_EVENT_CODE): staging only. Meta counts test events for targeting and measurement too,
|   so it stays blank in production.
| - `campaigns` (META_ADS_CAMPAIGNS): the campaign codes of the links, comma-separated `[a-z0-9_]{1,32}`; blank is none,
|   and then every link opens the bot without a payload and without a record.
| - `retention_days`: how long a click is kept. The privacy texts promise seven days, so it is no env value, and
|   `MetaAds::retentionDays()` never answers more.
| - `link_days`: how long after the click its link can still tie it to the account that starts the bot; the row itself
|   stays for `retention_days`. One day, so that a link passed on seldom ties one person's click to another's account.
|   Never more than the retention (`MetaAds::linkDays()`); no env value.
|
| A blank env value is the default, as if the key were absent.
*/

$value = static function (string $key): ?string {
    $raw = env($key);

    return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
};

return [
    'enabled' => filter_var(env('META_ADS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'pixel_id' => $value('META_PIXEL_ID'),
    'access_token' => $value('META_CAPI_ACCESS_TOKEN'),
    'graph_version' => $value('META_GRAPH_VERSION') ?? 'v27.0',
    'test_event_code' => $value('META_TEST_EVENT_CODE'),

    'campaigns' => array_values(array_filter(array_map(trim(...), explode(',', $value('META_ADS_CAMPAIGNS') ?? '')))),

    'retention_days' => 7,
    'link_days' => 1,
];

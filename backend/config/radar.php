<?php

/*
|--------------------------------------------------------------------------
| Radars (WP-11, WP-45, WP-46)
|--------------------------------------------------------------------------
| - `max` (RADAR_MAX): how many radars a user may have switched on (`limit_scope`); `GET /reference` reports it as
|   `limits.radars`. A positive whole number; blank or anything else means 10. Lowering it keeps the radars a user
|   has and refuses only new activations.
| - `max_total`: how many radars a user may have at all, switched on and paused together (DEC-113, no env key). A new
|   radar beyond it answers `409 radar_limit`; a twin that is answered or switched back on writes no row and is not
|   refused, and lowering it keeps the radars a user has.
| - `creation_enabled` (RADAR_CREATION_ENABLED): radars cannot be created or changed until the bot can deliver them
|   (DEC-51). `GET /reference` reports it as `radars_enabled`. Staging and production keep it false until the steps of
|   WP-57, "Switching radars on", which need the legacy feed; the local stack and the tests set it to true.
| - `limit_scope`: `active` counts the radars that are switched on (Q-DATA-015), `total` every radar of the user.
| - `require_chat` (RADAR_REQUIRE_CHAT): a radar write that would send (create, replace, switch on, relax) answers
|   `409 no_chat` while the bot cannot write to the user (`users.bot_chat_state`). Off until the bot keeps that state
|   (WP-52) and sends the starter list (WP-54).
| - `starter_enabled` (RADAR_STARTER_ENABLED): a radar write picks the listings to send at once (`starter`). Off, the
|   starter is empty and no source is asked, so the API never says that cards are in the chat before the bot sends
|   them (WP-54).
| - `starter_window_days`, `starter_max`: the starter's listings are those of the last 3 days (the bot's «за последние
|   3 дня»; Q-API-033), at most 20.
| - `options_max`: the relax options offered when the starter is empty. `preview_ttl` (s) and `preview_budget_ms`: the
|   previews of `GET /radars?include=previews`, shared per filter set, and the time all of them may take.
|   `preview_max_rounds`: the source rounds (feed, count and flow of one filter set not in the cache) one list may
|   make, the radars switched on first; the radars past it that are not cached get no preview (no env key).
| - `source_calls_per_minute`: the source calls one user's previews and relax options may cause in a minute together
|   (`RadarSourceBudget`; no env key, calls the stub answers are free, 0 allows none). A preview not in the cache
|   costs 3 (feed, count, flow), relax options 1 flow and up to `options_max` counts. 72 = the radar tab with 10
|   radars opened twice, nothing cached (2 x 10 x 3 = 60), and two offers of options (2 x (1 + 5) = 12): about a
|   quarter of HOMI's whole share of legacy (5 a second, `legacy.rate.per_second`: 300 a minute). Spent, a preview
|   comes from the cache or is null, a write is kept without options, and a relax that needs a new offer is `503`. The
|   starter's one feed call per write is not counted here; `rate_limits.radars.per_minute` limits it.
| - `author_hide_rules`: whether «Скрыть похожие» may hide the realtor (the author's phone) for one radar, as the
|   bot's tip promises. Off, the button is not shown and no such rule is stored; the rules stored before still hold.
| - `found_cooldown_days`: «Нашли жильё?» is not asked again for this long after an answer (Q-API-030).
|
| Matching (WP-46; `25` §5): HOMI polls the listing source once per distinct filter set and fans each new listing out
| to the users whose active radar has that set.
| - `matching_enabled` (RADAR_MATCHING_ENABLED): the one switch of the radars: while it is off `radar:poll` polls
|   nothing, `radar:release` releases nothing and `DeliverRadarItems` sends nothing (the outbox waits untouched), so
|   switching it off stops every radar message at once. Staging and production keep it false until the same steps of
|   WP-57 switch it on together with `creation_enabled` (DEC-51).
| - `poll_interval` (RADAR_POLL_INTERVAL): seconds between two polls of one filter set, before up to 30 s of jitter. A
|   positive whole number; blank or anything else means 300.
| - `poll_budget_per_minute` (RADAR_POLL_BUDGET_PER_MINUTE): how many filter sets one run of `radar:poll` (every
|   minute) may send to the source. A positive whole number; blank or anything else means 60.
| - `poll_max_pages`: when every number of a page is new, the poll reads the next page, up to this many pages (no env
|   key).
| - `seen_ring`: how many of the newest listing numbers a filter set remembers as seen (no env key).
| - `fanout_chunk`: the active radars of one filter set are read in chunks of this many, with their users (no env key).
| - `fanout_warn`: a warning is logged when one listing reaches more users than this (no env key).
| - `watermark_tolerance` (s): a listing of a filter set's poll counts as new while it was posted after the set's
|   watermark (the newest posting time seen) less this (no env key). It trades a late collector's listings against
|   old ones moving up into page one: a listing filed up to this much behind a newer one is still matched, and an old
|   listing posted within this much of the watermark that moves up into page one (newer ones withdrawn) is taken for
|   new. 30 minutes until legacy confirms what `posted_at` and the order of `new` mean.
|
| A blank env value is the default, as if the key were absent: `.env.example` lists the names with blank values.
*/

$value = static function (string $key, mixed $default): mixed {
    $raw = env($key);

    return $raw === null || (is_string($raw) && trim($raw) === '') ? $default : $raw;
};

$flag = static function (string $key) use ($value): bool {
    return filter_var($value($key, false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
};

/** A positive whole number of at most `$digits` digits, else the default. */
$positive = static function (string $key, int $default, int $digits) use ($value): int {
    $raw = $value($key, $default);

    if (is_int($raw)) {
        return $raw >= 1 ? $raw : $default;
    }

    return is_string($raw) && preg_match('/^\s*[1-9]\d{0,'.($digits - 1).'}\s*$/', $raw) === 1 ? (int) $raw : $default;
};

$max = $value('RADAR_MAX', 10);

return [
    'max' => is_int($max) && $max >= 1 ? $max : (is_string($max) && preg_match('/^\s*[1-9]\d{0,3}\s*$/', $max) === 1 ? (int) $max : 10),
    'max_total' => 50,
    'creation_enabled' => $flag('RADAR_CREATION_ENABLED'),
    'limit_scope' => 'active',
    'require_chat' => $flag('RADAR_REQUIRE_CHAT'),
    'starter_enabled' => $flag('RADAR_STARTER_ENABLED'),
    'starter_window_days' => 3,
    'starter_max' => 20,
    'options_max' => 5,
    'preview_ttl' => 120,
    'preview_budget_ms' => 4000,
    'preview_max_rounds' => 10,
    'source_calls_per_minute' => 72,
    'author_hide_rules' => true,
    'found_cooldown_days' => 30,
    'matching_enabled' => $flag('RADAR_MATCHING_ENABLED'),
    'poll_interval' => $positive('RADAR_POLL_INTERVAL', 300, 5),
    'poll_budget_per_minute' => $positive('RADAR_POLL_BUDGET_PER_MINUTE', 60, 4),
    'poll_max_pages' => 3,
    'seen_ring' => 200,
    'fanout_chunk' => 500,
    'fanout_warn' => 5000,
    'watermark_tolerance' => 1800,
];

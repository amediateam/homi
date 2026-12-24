<?php

/*
|--------------------------------------------------------------------------
| Bot behaviour (WP-51 …)
|--------------------------------------------------------------------------
|
| `limits` — the per-user limits of the update router (SEC-REQ-010, WP-51), fixed windows keyed by the internal user
| id, never a Telegram id:
| - `interactive_per_minute`: commands, callbacks, contacts and other messages;
| - `free_text_per_hour`: plain text; `voice_per_hour`: voice messages;
| - `silent_after_per_minute`: every update of the user; from this one on nothing at all is sent until the minute ends.
| Over a limit the update is dropped; the first drop of a window gets `bot.common.slow_down` (a toast for a callback),
| later drops of a callback a silent answer only.
|
| The `devNNN` convention (DEC-36): a behaviour change of the migration audit (`DEV-NNN`) that is built but stays off
| until the product owner switches it on is one boolean here, named after its item in lower case — `dev010` for
| DEV-010 — default `false`, documented by the package that builds it (for example WP-53). A decision that turned an
| item into a fix (DEC-52 … DEC-54) gets no flag. WP-51 adds none.
|
| WP-52:
| - `dev027` (a hint for an unknown command), `dev036` (`/ping` out of the command menu), `dev037` (`l_<number>` opens
|   the listing hand-off): behaviour changes that are built and off.
| - `welcome` — the two live numbers of the welcome: fresh for `counters_ttl` seconds, the last good value shown for
|   `counters_keep` seconds while the source is down, refreshed at most `counters_calls_per_second` source calls a
|   second (`RefreshWelcomeCounters`).
| - `attribution.max_rows` — the stored `/start` payloads per user (SEC-REQ-022); beyond it the newest row is
|   overwritten, so the first touch stays.
| - `limits.out_of_scope_per_minute` — replies to a message the bot cannot read (a photo, a sticker) per user and minute.
| - `limits.handoff_per_minute`, `limits.handoff_per_day` — listing hand-offs of `/start` per user (each reads one
|   listing from the source); past either, `/start` sends the welcome only.
|
| WP-53:
| - `dev010` — DEV-010 (the realtor vote's undo, wording and visibility): built and off.
| - `hide_rules.scope` — `radar` (legacy, BR-BOT-063) is the only accepted value until DEV-034 is approved.
| - `fav.page_size` — rows of a `/fav` page, the default of `GET /favorites` (DEC-53).
| - `card.album_lock_seconds` — presses of `📷 Ещё N фото` for one chat and listing inside this window send one album.
| - `card.actions` — rows 3 and 4 of the card (favourite, realtor, rented, hide) and their presses; on. A production
|   kill switch: off, the rows are left out and a press of one of them is an outdated button.
| - `card.rich` (`BOT_RICH_CARDS`, WP-66) — whether a user who chose «Новый» (`card_style` `rich`) gets the rich card;
|   off, every new card is `classic`. It stays off until the device pass of WP-66 is done. A copy already sent as a rich
|   message is edited as one either way. `GET /reference` reports it as `rich_cards_enabled`: while it is off, the
|   Mini App does not offer the choice, and a saved `rich` waits for the switch.
| - `card.rich_photos` — the photos of a rich card, at most (the Bot API takes 50 media in one message).
|
| WP-54 (the radar wizard), behaviour changes built and off: `dev006` (the budget in the user's currency; needs the
| filter contract to carry a currency, so only the flag exists), `dev017` (reserved: tenant and pets follow the
| normaliser), `dev021` (the shared flow wording), `dev026` (the area step's city, zone and metro buttons toggle in
| place), `dev029` (more amount formats and one error message), `dev046` (the new-build choice for sale), `dev052` (one
| availability rule for «Не дороже рынка»).
| - `review.too_broad_per_day`, `review.base_scarce_per_week` — the review's two warnings (TXT-BOT-029, TXT-BOT-030).
| - `amount.max_usd` — the largest typed amount, in whole USD (Q-BOT-024).
|
| WP-55 part A (the radar screens), design decisions built behind a flag and off, the legacy behaviour the default:
| `dev030` (cancelling an edit shows the unchanged radar card, LB-BOT-020), `dev031` (an edit's saved message says
| «Радар изменён» with the real status line, LB-BOT-021), `dev033` (the hide rules as a list, one rule removed at a
| time, «Показать всё скрытое» behind a confirmation, LB-BOT-024).
|
| WP-55 part B (free text and voice):
| - `freetext.fallback_city` — the city of a typed or spoken query that names no supported city (BR-BOT-054): the
|   query parser puts it in, whole city, and lists the named place as not understood.
| - `dev028` — DEV-028 (LB-BOT-017), built and off: a query whose only place is outside the supported cities opens the
|   wizard at the area step with `freetext.unsupported_city` instead of the review on the fallback city.
| - `voice.max_seconds`, `voice.max_bytes` — the longest and the largest voice query (60 s, 384 KiB; Q-BOT-005, closed
|   by specification); above either the bot answers `voice.too_long` and downloads nothing more. A voice without a
|   duration or a size counts as too long, and so does one whose Ogg container is longer or unreadable.
| - `limits.queries_per_day` — the queries per user that go to a language model (text and voice together) in a window
|   of a day; past it the query is dropped with one `bot.common.slow_down` per window. Erasure clears the counter.
|
| WP-56 (settings, owner verification, privacy), design decisions built behind a flag and off, the legacy behaviour
| the default: `dev032` (DEV-032, LB-BOT-023: `🗑 Убрать номер` asks `owner.remove_confirm` first), `dev035` (DEV-035,
| LB-BOT-026: the `/settings` keyboard without the header buttons that do nothing).
| `owner_consent_version` names the version of the
| `/owner` intro (the consent notice) a verification is given under, stored with it (security review S7): a new
| wording of `bot.owner.intro` gets a new date here.
|
*/

return [
    'limits' => [
        'interactive_per_minute' => 30,
        'free_text_per_hour' => 30,
        'voice_per_hour' => 10,
        'silent_after_per_minute' => 100,
        'out_of_scope_per_minute' => 1,
        'handoff_per_minute' => 5,
        'handoff_per_day' => 50,
        'queries_per_day' => 40,
    ],

    'dev027' => false,
    'dev036' => false,
    'dev037' => false,

    'welcome' => [
        'counters_ttl' => 600,
        'counters_keep' => 86400,
        'counters_calls_per_second' => 2,
    ],

    'attribution' => [
        'max_rows' => 100,
    ],

    'dev010' => false,

    'hide_rules' => [
        'scope' => 'radar',
    ],

    'fav' => [
        'page_size' => 20,
    ],

    'card' => [
        'album_lock_seconds' => 30,
        'actions' => true,
        'rich' => filter_var(env('BOT_RICH_CARDS', false), FILTER_VALIDATE_BOOL),
        'rich_photos' => 10,
    ],

    'dev006' => false,
    'dev017' => false,
    'dev021' => false,
    'dev026' => false,
    'dev029' => false,
    'dev046' => false,
    'dev052' => false,

    'review' => [
        'too_broad_per_day' => 20,
        'base_scarce_per_week' => 2,
    ],

    'amount' => [
        'max_usd' => 10_000_000,
    ],

    'dev030' => false,
    'dev031' => false,
    'dev033' => false,

    'freetext' => [
        'fallback_city' => 'tashkent',
    ],

    'dev028' => false,

    'voice' => [
        'max_seconds' => 60,
        'max_bytes' => 393_216,
    ],

    'dev032' => false,
    'dev035' => false,
    'owner_consent_version' => '2026-12-12',
];

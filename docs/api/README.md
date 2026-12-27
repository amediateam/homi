# HOMI API v1 — conventions

Every client — the Mini App, the landing, the ARM, the bot's web views — talks to `https://api.homi.<tld>/api/v1`.
This page explains what every answer looks like. The rules come from ADR-0007, as amended by ADR-0017. The contract
itself is the generated document [`openapi.json`](openapi.json); the TypeScript types in `@homi/types` are generated
from it. The collector intake is described separately (ADR-0009).

## Envelope

A successful answer:

```json
{ "success": true, "data": { "number": 71234, "title": "2-room flat" }, "meta": { "source": "stub" } }
```

`message` is optional and only for people. Successful answers from the app and media methods carry `meta.source` when
they have a body. A cursor list adds `meta.next_cursor`. Collector answers have `success` and `data`. `204 No Content`
has no body and therefore no `meta`.

An error:

```json
{ "success": false, "message": "The given data was invalid.", "code": "validation_failed", "errors": { "deal": ["The selected deal is invalid."] } }
```

`code` is always present, is stable and is snake_case. Program logic reads `code`, never `message`. `errors` appears
only on `422` and maps each field to its messages. A few codes add a key: `reason` (`access_denied`, `rate_limited`,
`owner_rejected`, the media codes) and `limit` and `max` (`owner_limit`).

## Error codes

| Status | `code` | When |
| ------ | ------ | ---- |
| 422 | `validation_failed` | A request field is invalid (`errors` lists them) |
| 401 | `unauthenticated` | No valid bearer token (ADR-0003) |
| 401 | `invalid_init_data` | Sign-in: the Telegram launch data is malformed or its signature is wrong |
| 401 | `auth_expired` | Sign-in: the launch data is too old; the client asks to reopen the app |
| 403 | `access_denied` | The access gate refuses the user; `reason` is `private`, `invite`, `full`, `blocked`, `join` or `paused` (show an unknown or missing reason as `private`) |
| 403 | `forbidden` | Not allowed, or the token lacks the ability |
| 403 | `radars_disabled` | Radars are switched off (`radars_enabled: false` of `GET /reference`): every radar create or change; `GET /radars` answers `[]` and `DELETE` works |
| 403 | `owner_disabled` | The owner cabinet is switched off (`owner_enabled: false`, DEC-81) and the method changes content or creates or resumes a listing; or the caller is not on the allow-list when it is set (create, phone request, publish) |
| 403 | `requests_blocked` | `POST /listings/{number}/contact-request`: requests of this user are closed |
| 404 | `not_found` | Unknown route, or a resource or listing that does not exist; also an owner listing (`10000000` and up) that is held, withdrawn, purged or never published, and every one while `OWNER_LISTINGS_PUBLIC` is off: the same body as for an unknown number on every method of `/listings/{number}`, except to its owner (`own_listing`) and to a seeker who asked for its contact before (his status) |
| 404 | `contact_unavailable` | `POST /listings/{number}/contact`: the listing has no phone, the disclosure limit is reached, or it is a `request`-mode listing without a `given` request of the caller |
| 422 | `translation_not_needed` | `POST /listings/{number}/translation` with locale `ru`, the language of the originals |
| 409 | `no_chat` | Radar writes and `POST /listings/{number}/contact-request`: the bot cannot write to the user yet; nothing was changed |
| 409 | `owner_limit` | The account or the phone already has `max` listings that count; `limit` is `account` or `phone`, `max` the number |
| 409 | `owner_listing_locked` | A held, in-review, refused, withdrawn, let or removed listing is locked. During review the owner can still add, delete and reorder photos, even without a request for more. A held listing, including one in review or refused, can still be marked let or removed. |
| 409 | `owner_answer_in_bot` | `PUT /owner/listings/{id}/status`: the status is not changed yet, the bot asked the owner a question in the chat (WP-95; a stub scenario only, HOMI's bot asks none) |
| 409 | `owner_phone_required` | Publish without a confirmed number |
| 409 | `owner_rejected` | The listing is rejected; `reason` is `denied` or `limit` |
| 409 | `owner_photo_limit` | One photo more than `limits.owner_photos` |
| 409 | `request_closed` | The listing takes no requests from the caller, or none more today |
| 409 | `own_listing` | A request on the caller's own listing |
| 409 | `contact_open` | The listing shows its number now; read the card again |
| 409 | `request_answer_closed` | The owner's answer is no longer possible (the undo window passed, or the request changed) |
| 409 | `radar_limit` | Creating or switching on a radar would exceed `limits.radars` (radars switched on), or creating one the user's 50 radars in all (DEC-113); `message` names the limit |
| 409 | `radar_duplicate` | `PUT` or relax would make the radar equal to another radar of the user |
| 413 | `payload_too_large` | The request body is over the size cap |
| 429 | `rate_limited` | Too many requests; wait for the `Retry-After` seconds. With `reason: "daily"` the caller reached the daily limit of opened listings (the full card of `GET /listings/{number}`); without `reason` it is a request limiter (see "Request limits"). The seeker's request limits answer `reason` `requests_fast`, `requests_day` or `requests_week`. `POST /events` never answers `429` from its limiter: the excess is dropped with `204` |
| 502 | `share_failed` | `POST /listings/{number}/share`: Telegram did not prepare the message; fall back to the `t.me` link |
| 503 | `source_unavailable` | The data source of the method cannot answer; show the "could not load" state |
| 503 | `translation_unavailable` | `POST /listings/{number}/translation`: the translation service cannot answer |
| other 4xx/5xx | `http_error` | Any other HTTP error |
| 500 | `server_error` | An unexpected failure; the message is hidden outside debug |

A method may define its own codes, which its OpenAPI entry documents. The media methods use `code` = `reason`
(`unsupported_mime`, `too_large`, `too_big`, `undecodable`, `presign_unavailable`, `upload_not_found`,
`forbidden_upload`), and the older `reason` key stays for them.

## `meta.source`

Every answer of a source method says which driver produced `data`:

| Value | Meaning |
| ----- | ------- |
| `stub` | Fixtures. The client shows a small "demo data" marker (`25` §4.4) |
| `legacy` | The legacy service, called by HOMI's servers only |
| `native` | HOMI's own code |

The reference capability has a `native` driver (WP-96): HOMI's own cities, districts and dollar rate, loaded by
`php artisan reference:load` and `reference:refresh-rate`. `GET /cities` counts the public owner listings
of each city. The listing capability has one too (WP-100), over the owner listings alone: the flow has no widen options,
and a number below `10000000` is `404 not_found`. The landing capability's `native` driver (WP-101) uses owner-listed
flats for long-term rent in Tashkent. Sale results are empty. Answers are built at most once a minute per method,
language and deal. Each of the three `native` drivers requires explicit selection.

It always names the driver that actually answered. When a method falls back, `meta.source` names the driver it fell
back to. In listing lists it names the driver of the shared part; items placed by HOMI's own owners carry
`origin: native`. The value is the operator's choice per method and environment. `php artisan sources:list` shows it,
`sources:set` changes it on the next request, and every change is logged (`config/sources.php`).

Where stubs are forbidden (`SOURCES_ALLOW_STUB=false`, on the servers after WP-48), no answer comes from a stub:
`sources:set … stub` is refused, and a stored rule or a configured default that names `stub` answers
`503 source_unavailable`. `POST /settings/card-sample`, the one native method without native code before WP-57,
answers `503 source_unavailable` there too (the Mini App says the sample was not sent and keeps the style). The
contract tests of WP-48 (`backend/tests/Feature/Contract`) hold this: a flagged method answers the same status and
the same shape on every bound driver, but for what `native` does not have (named in `DriverParityTest`), every answer fits `openapi.json` (`OpenApiConformanceTest`),
`meta.source` tells the truth (`SourceHonestyTest`) and the stub classes are named in real code only by the boot, the
native-stub switch, the stub-photo command and the card sample (`StubIsolationTest`).

## Cursor lists

Feed-like lists return a page and a cursor:

```json
{ "success": true, "data": [{ "number": 71234 }, { "number": 71230 }], "meta": { "source": "legacy", "next_cursor": "eyJiIjo3MTIzMH0" } }
```

Pass `next_cursor` back as `?cursor=` to get the next page. `meta.next_cursor` is always present, and `null` means
the list has ended. The cursor is opaque: do not parse it or build it. A cursor the list did not give (for example
one from before a driver switch) ends the list quietly: an empty page and `null`. Favourites and history are paged
the same way, 20 per page, with `limit` 1 … 50.

Older page-number lists (`?page[number]=&page[size]=`) put `page`, `size`, `total` and `last_page` in `meta` and
`next`/`prev` in `links`.

## Stub scenarios

While a method answers from stubs, the request header `X-Stub-Scenario: <name>` picks another fixture of that
method, for example `first_launch`. The header has an effect only when the driver is `stub`, and in the `production`
environment it is not read at all (WP-70, review S-F12). A scenario that a method does not know is ignored, so one
value can stay set across many requests.
Each method lists its scenarios in its specification. Every stub method knows these four:

| Scenario | Answer |
| -------- | ------ |
| `source_unavailable` | `503 source_unavailable` |
| `rate_limited` | `429 rate_limited` with `Retry-After` |
| `unauthenticated` | `401 unauthenticated` |
| `forbidden` | `403 forbidden` |

Every method that needs a session also knows `access_private`, `access_invite`, `access_full`, `access_blocked`,
`access_join` and `access_paused`, which answer `403 access_denied` with that `reason`. `paused` says that the whole
service is on pause (legacy release `index-CIa0Ldj2.js`); since WP-40 the server switch `ACCESS_PAUSED` answers it
for real (off by default, DEC-60; team accounts pass it, DEC-106), and the real access gate runs before every stub
method that needs a session (the stub sign-in is not gated), so a refused user hears the gate's reason first. Sign-in
knows `auth_expired` and `invalid_init_data` as well.

Since WP-40 four methods answer natively, with `meta.source = native`: `POST /auth/telegram`, `GET /me`,
`GET /settings` and `PATCH /settings`. Their stub answers — and so their scenarios: the profiles of `GET /me`
(`first_launch`, `uz`, `en`, `owner_*`, …), `card_rich` of the settings and the sign-in's own — answer only while
`SOURCES_NATIVE_STUBS` is on, which the API allows only in `local` and `testing` (it refuses to boot with it
anywhere else); the end-to-end suite runs so, with `ACCESS_MODE=open`. Every other method still answers from its
stub (`meta.source = stub`) until its package lands.

Outside production the Mini App forwards the cookie `homi_stub_scenario` as this header (WP-22). The fixtures live in
`backend/resources/fixtures/v1/<area>/<name>.json`, in the shape of the data objects and sanitised: no real phones,
names, addresses or channel names. Frontend tests read the same files through `fixture("<area>/<name>")` of
`@homi/testing`.

## Locale and currency

The locale comes from `Accept-Language`: the first supported tag (`ru`, `uz`, `en`; `uz-Latn` and `uz_Latn` are read
as `uz`), else `ru`. Every answer says it in `Content-Language`. `uz` is the only Uzbek code of this API. The currency
is the user's stored setting (`PATCH /settings`, default `USD`; `USD` for a request without a user, or with a
collector's token); since WP-40 the request context of every source carries it. The stub sources do not price by it
(the stub listings stay in `$`); the sources that replace them read it.

## Session

`POST /auth/telegram` exchanges the raw `initData` of the Mini App launch for a bearer token (abilities `app:read`
and `app:write`, 24 hours) and the object of `GET /me`. Send the token as `Authorization: Bearer <token>`.
`GET /reference` and `GET /cities` need no token, so the no-access screen works without a session.

Since WP-40 the sign-in is real. `init_data` is read from the JSON body only (at most 4 096 bytes; a value in the
query string is ignored) and verified with the bot token of the environment: a malformed or forged value is
`401 invalid_init_data`, one older than an hour `401 auth_expired`. The same value may be exchanged again inside its
hour, at most 20 times, then `429 rate_limited`. A user has at most 5 unexpired tokens of the Mini App; a sixth
sign-in revokes the oldest. The access gate decides before a token is issued: a refusal is `403 access_denied` with
its `reason` and no token. Every other bearer method passes the same gate first (`POST /events` only refuses
`blocked` and `paused`); a decision is cached for at most 2 s, and `access:block` drops it at once.

`POST /no-access` (WP-90, DEC-118) is the no-access screen's report: a refused sign-in issues no token, so the body
carries the same `init_data` (JSON body only, at most 4 096 bytes) beside `action` (`shown`, `to_bot`, `back`, `post`,
`support`), `reason` (one of the gate's six) and `source` (the launch source, `[a-z0-9_-]`, at most 64, or `null`). The
value is verified as the sign-in's (`401 invalid_init_data`, `401 auth_expired`) without moving its exchange count, and
no user is created. The answer is `204` with no body; an event `no_access` of the action log is written only for a
known user whom the gate refuses (a granted user, an unknown one or a user over 30 reports a minute gets the same `204`
and nothing is written). A token sent with it is ignored. `no_access` is server-only: `POST /events` drops it.

## Request limits

Since WP-40 every `/api/v1` route has a named limiter of its own (counts in `backend/config/rate_limits.php`,
starting values of SEC-REQ-027, tuned on staging). A bearer route counts per user (`user:<internal id>`, never a
Telegram id), a public route per client address. The Mini App's server forwards the client's `X-Forwarded-For`, and
the API believes it only from `TRUSTED_PROXIES`.

| Limiter | Count | Routes |
| ------- | ----- | ------ |
| `v1-auth` | 10 a minute per address; inside the sign-in also 5 a minute per verified user | `POST /auth/telegram` |
| `v1-no-access` | 20 a minute per address; inside the method also 10 a minute per verified user, whose excess is answered `204` and dropped | `POST /no-access` |
| `v1-public` | 60 a minute per address | `GET /reference`, `GET /cities`, `GET /landing/*` |
| `v1-me` | 30 a minute | `GET /me` |
| `v1-reads` | 300 a minute | the feed, count, new, flow and map; `GET /settings`, `GET /radars`, `GET /favorites`, `GET /history`, `GET /hidden`; the owner's reads of `/owner/listings` |
| `v1-listing` | 120 a minute | `GET /listings/{number}`, full card and preview |
| `listing-opens` | the daily cap (see "Listings"): 100 different full cards in 24 hours | `GET /listings/{number}` without `preview=1` |
| `v1-contact`, `v1-translation`, `v1-share` | 30, 30 and 20 an hour | `POST /listings/{number}/contact`, `/translation`, `/share` |
| `v1-lists` | 60 a minute | the writes of favourites, hidden listings and authors, blocked authors, `DELETE /history`, the surveys, `DELETE /listings/{number}/reports`, `POST /listings/{number}/contact-request` |
| `v1-reports` | 30 a day | `POST /listings/{number}/reports` |
| `v1-radars` | 30 a minute | the radar writes, `DELETE /radars/{id}`, `PATCH /settings`, `POST /settings/card-sample`; the bot's radar writes share the bucket (`RadarWriteLimit`, WP-55) |
| `v1-events` | 60 a minute; the excess is answered `204` and dropped: never `429` from its limiter | `POST /events` |
| `v1-media` | 120 a minute | `GET /media/{media}` |
| `uploads`, `owner-writes`, `owner-publish`, `owner-place`, `owner-demand` | as before WP-40 | the media writes; the owner cabinet's writes, `GET /owner/place`, `GET /owner/demand` |

Over a limit the answer is `429 rate_limited` with `Retry-After` and no `reason`; only the daily cap adds
`reason: "daily"`. The two limits inside the sign-in — the exchange count of one value and the per-user count —
answer the same way.

## Listings

The feed, count, new-since, flow and map take the same filter parameters (WP-12). Arrays are repeated bracket keys
(`types[]=apartment&types[]=house`); booleans are `true` or `false`; unknown parameters are ignored.

| Parameter | Rule |
| --------- | ---- |
| `city` | required; a city code of `GET /reference`. `andijan_region` without `districts` also finds the listings of `andijan` (DEC-156) |
| `deal` | required; `rent_long`, `rent_daily`, `sale` |
| `owner` | `any` (default), `no_agents`, `owners` |
| `types[]` | `apartment`, `house`, `room`, `commercial`, `land`; types the deal does not offer are dropped; none left → `apartment` |
| `districts[]` | district codes of the city |
| `zones[]` | `center`, `near_center`; dropped for a city without zones |
| `rooms_min`, `rooms_max` | 0 … 10; `4` or more as the maximum means "4 or more" |
| `price_min`, `price_max` | whole USD, ≥ 1 |
| `area_min`, `area_max` | 1 … 10 000; every deal (sale only before legacy release `index-CIa0Ldj2.js`) |
| `posted_days` | `1`, `3`, `7` |
| `furnished` | absent, `true` or `false` |
| `renovation[]` | renovation codes of `GET /reference`; codes of another deal are dropped |
| `appliances[]` | appliance codes; rent only |
| `floor_not_first`, `floor_not_last`, `near_metro`, `below_median`, `pets`, `pets_only` | applied only when `true`; `pets` and `pets_only` long rent only, `pets_only` wins over `pets` |
| `market` | `new`, `secondary`; sale only |
| `tenant` | `family`, `men`, `women`; long and daily rent (DEC-128) |
| `polygon` | `lat,lon;lat,lon;…`, 3 … 40 vertices, rounded to 5 decimals, a closed polygon is opened |

Keys that do not apply to the deal are stripped; of several geography modes the server keeps `polygon`, else `zones`,
else `districts`; `min > max` is swapped. An unknown value or code, a malformed number or polygon is `422
validation_failed` naming the parameter. The feed adds `sort` (`new` default, `cheap`, `expensive`, `deal`, `center`,
`ppm`; an order the filters do not offer falls back to `new`), `cursor` and `limit` (1 … 50, default 20);
`GET /listings/new` adds `since` (Unix seconds, required). Flow options and radars carry the same 25 keys as the
filters object, every key present.

No card answer, full or `preview=1`, carries the author's number: numbers in listing texts are masked to
`+998 ** *** ** NN` (or `+** *** ** NN`), and `POST /listings/{number}/contact` is the one method that returns
`phone`, `phone_display` and `call_url` (DEC-52). A merged duplicate answers with another `number`; the client
follows the answer.

The three card actions (WP-43). `POST …/contact` answers in one of two forms, chosen per card while the operator's
answer is open (`LEGACY_CONTACT_MODE=auto`): with the author's number, `phone` in E.164, `phone_display` and
`call_url` pointing at HOMI's call page `<API origin>/call/<token>` (a signed token of ten minutes; a forwarded link
reveals the internal user id and the listing number, never the phone); with only the operator's call link, `phone`
and `phone_display` are `null` and `call_url` is the operator's page on its allowed host (the user sees the
operator's page, and «Показать номер» opens it). The card's `contact.has_phone` is `true` in both forms; it can be
`true` while the contact answers `404 contact_unavailable` for a refused link host. Every answered number counts in a
per-user daily quota (Asia/Tashkent day; off while `CONTACT_SOFT_LIMIT` / `CONTACT_HARD_LIMIT` are blank, DEC-19):
past the soft limit a listing not yet answered that day gets `404 contact_unavailable`; a listing already answered
that day always answers again. HOMI's call page sends `Content-Security-Policy: default-src 'none'; style-src
'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'`, `Cache-Control: no-store, private`,
`Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex`, `X-Content-Type-Options: nosniff`, no cookie, and answers
`200` / `410` (expired) / `404` / `503` / `429` (30 a minute per address). `POST …/translation` answers `422
translation_not_needed` in `ru`; a translation is cached per listing and locale for 24 hours, and the misses of a user
are limited to 30 an hour (`429 rate_limited` without a `reason`; hits are free; the route also sits under the read
limiter); a failure is `503 translation_unavailable`, a pause of legacy `403` with `reason: paused`. `POST …/share`
answers `meta.source = native` with a prepared inline message of HOMI's bot, reused for the same user, listing,
locale and currency until a minute before it expires; any failure, a bot that is not configured or a user without a
Telegram id is `502 share_failed`, and the Mini App then falls back to the plain `t.me` link. While
`SOURCES_NATIVE_STUBS` is on, the three methods answer their fixtures as before (no quota, no token, no Bot API).

`floor` of a listing is a whole number or `null`: `0` is the ground-level (semi-basement) floor, a negative number
is a basement, and only `null` means that the floor is unknown. A client must not read `0` as "no floor".

`GET /listings/map` answers `points`, `total` and `with_point`. `total` counts the listings of the filters, with or
without coordinates, and `with_point` those with coordinates; both are always present, and
`count(points) ≤ with_point ≤ total`. When the answer holds fewer points than `with_point`, the source cut it by a
limit.

The full card of `GET /listings/{number}` may answer `429 rate_limited` with `reason: "daily"` and `Retry-After`
when the caller reached the daily limit of opened listings. Since WP-40 the limit is real (DEC-104 … DEC-107): 100
different full cards per user in 24 hours (`RATE_LIMIT_LISTING_OPENS_PER_DAY`); the 24 hours start at the first
counted card, and `Retry-After` is the seconds until the count starts again. A card the user already opened in that
window opens again for free, also after the limit; only a card answered `200` counts, so a `404` or an error costs
nothing; the `preview=1` form is never counted or refused. The stub scenario `daily_limit` still answers it too, and
the `preview=1` form answers as usual in that scenario.

HOMI's own part of a listing answer (WP-42) is the same on every driver (the stub included, except while
`SOURCES_NATIVE_STUBS` is on): `favorite` and `viewed` come from HOMI's data; hidden listings, listings of blocked
authors and listings HOMI's votes mark as rented are removed from the feed and the map (a card opened directly is
still answered); an author HOMI's votes mark as a realtor's gives `is_owner: false`, `owner_verified: false` and, on
the card, `owner.tier: null` and `owner_label: null`, and is removed under `owner=owners` or `no_agents`. Count, the new-since count and flow are **not** overlaid, so a count
may exceed what the user can scroll; the map's `total` and `with_point` are reduced by the removed points. A full
card read records a view (history); `preview=1` never does. Besides the texts, `place`, `landmark`, `facts[].value`
and `nearby[].note` are masked; a number inside a link in a text is masked like any other
(`wa.me/+998 ** *** ** 21`), and a link that could carry a number otherwise keeps only its last two digits
(`instagram.com/p/C********90/`). Numbers written with `/` or `,` between the digit groups are not recognised (KI-72).

Through the `legacy` driver (WP-42), gaps HOMI cannot close until the operator sends more (Q-API-062): on previews
`deal`, `type` and `source_ref` are `null`; on cards `type` is `null`; on both `price.usd` and `posted.at` are `null`
when legacy omits them (optional in its contract), and `posted.at` also when legacy's time has no zone (Q-API-083);
`district.code` is a match of the district name in the request
locale, `null` without one. Blocked and realtor authors are recognised only for listings whose full card someone has
opened in HOMI (the author key is filed then). A feed page may be shorter than `limit` — even empty with a cursor —
when HOMI's exclusions shrink it: follow `next_cursor` until it is `null`. Photo addresses point at HOMI's media host
(empty lists while it is not configured). A list of previews (favourites, history, radars) omits a listing legacy
answers `404` for and answers `503 source_unavailable` when any other preview cannot be read within the wait of
DEC-110; a retry then mostly answers from the card cache.

On the `legacy` driver the listings HOMI's owners placed are merged in (WP-86, DEC-70): feed items, map points and
previews with `origin: native` and numbers from `10000000`, at the shown point everywhere (the polygon filter reads
it too; the card's circle of `geo_radius_m: 500` holds the true point). Lists keep `meta.source: legacy`; the card,
the preview and the contact of a native number answer `meta.source: native`. Count, the new-since
count and the flow's `week` add the matching native listings, and the map adds them to `total` and `with_point`.
The feed's `next_cursor` of a mixed page starts with `m1.` (legacy's own `l1.` once no native item is left); a page
may be shorter than `limit` while the legacy part is short. A native listing that left the feed by its owner's hand
(paused, let or removed) still answers its card in a short form — title, price, deal and district, without a
description, landmark, point, facts, photos, floor, pets, price history, views, the owner's listing count, response
time, contact mode or publication time — and one held, withdrawn, purged or never published is `404`, exactly as an
unknown number. While
`OWNER_LISTINGS_PUBLIC` is anything but blank, `true`, `1`, `yes` or `on`, no answer holds a native listing and a favourite, hide or block of a native
number is `404`; a radar send of a native listing that left the feed is dropped. Gaps: the order across the two kinds
is approximate where legacy omits `posted.at` (in the order by `new` such an item keeps its legacy place; Q-API-083,
RK-36) or, in a price order, shows no dollar amount at all (the amount of the price text stands in for a missing
`price.usd`); in the other orders a legacy item without the sort's value comes after the native items; `flow.days` and `flow.options` count legacy only; a native listing has no metro and
matches no `zones[]` or `near_metro` search; its market verdict is sparse until HOMI's own medians fill (DEC-78);
the translation of a native number is `404 not_found` (the owner's text has no original in another language). The
`stub` driver is never merged: its catalogue has its own native entries.

Stub scenarios of the listing methods: `empty`, `few`, `page2_error` (feed); `new_none`, `new_one` (new-since);
`flow_noisy` (flow: `week` 140 over `days` 7, 20 a day — a noisy radar for the step «Уточним радар» of WP-65 — with
the options of the usual rule); `map_cut` (map: the first half of the points, with `with_point` and `total`
unchanged); `daily_limit` (the full card: `429 rate_limited`, `reason: "daily"`, `Retry-After: 3600`);
`contact_unavailable`; `translation_unavailable`; `share_failed`. The stub applies the area filter to every deal. Reserved numbers: `999404` answers `404`, `999503`
answers `503`, `100016` answers with `100001`, and `100015` is withdrawn. `100018` … `100021` carry the
listing-screen variants of WP-26, in the Tashkent region outside the default feed: `100018` a chat link without a
number (one price event, listed today in one channel, no views, an offer link), `100019` a paid number (three price events, the `near`
comparison), `100020` no contact with the post kept (the `city` comparison), `100021` a video of a deleted post whose
text holds the author's number and a second one (an author of 24 listings). `100022` and `100023`, in the same
set, carry the floor variants: `100022` is on the ground-level floor (`floor: 0`) and `100023` in a basement
(`floor: -1`). Photo addresses resolve after `php artisan sources:publish-stub-media`.

## Methods (Wave 1)

The Mini App and landing methods under `/api/v1` (the first table of `25` §4.2, the owner cabinet of WP-80 and WP-90's no-access
report): 60 pairs of a method and a path. "Public" methods need no token; the others need a bearer token with
`app:read` for reads and `app:write` for writes. The driver is the Wave 1 target. Sign-in, `GET /me`, `GET /settings` and
`PATCH /settings` answer natively since WP-40 (`meta.source = native`; their stubs only behind `SOURCES_NATIVE_STUBS`
in `local` and `testing`); every other method answers from stubs (`meta.source = stub`) until its legacy or native
package lands, and `php artisan sources:list` shows the current driver of each source method.

| Method | Route name | Access | Wave 1 driver |
| ------ | ---------- | ------ | ------------- |
| `POST /auth/telegram` | `api.v1.auth.telegram` | public | native |
| `POST /no-access` | `api.v1.no-access.store` | public (`init_data` in the body) | native |
| `GET /me` | `api.v1.me.show` | `app:read` | native |
| `GET /settings`, `PATCH /settings` | `api.v1.settings.show`, `.update` | `app:read`, `app:write` | native |
| `POST /settings/card-sample` | `api.v1.settings.card-sample` | `app:write` | native |
| `GET /reference` | `api.v1.reference.show` | public | `native` or legacy, cached (`source.reference`) |
| `GET /cities` | `api.v1.cities.index` | public | `native` or cached `legacy` (`source.cities`) |
| `GET /listings` | `api.v1.listings.index` | `app:read` | `native` or legacy + overlay (`source.listings.feed`) |
| `GET /listings/count`, `GET /listings/flow` | `api.v1.listings.count`, `.flow` | `app:read` | `native` or legacy (`source.listings.count`, `.flow`) |
| `GET /listings/new` | `api.v1.listings.new` | `app:read` | `native` or legacy (`source.listings.new`) |
| `GET /listings/map` | `api.v1.listings.map` | `app:read` | `native` or legacy + overlay (`source.listings.map`) |
| `GET /listings/{number}` | `api.v1.listings.show` | `app:read` | `native` or legacy + overlay (`source.listings.card`) |
| `POST /listings/{number}/contact` | `api.v1.listings.contact` | `app:read` | `native` or legacy (`source.listings.contact`) |
| `POST /listings/{number}/translation` | `api.v1.listings.translation` | `app:read` | `native` or legacy (`source.listings.translation`) |
| `POST /listings/{number}/share` | `api.v1.listings.share` | `app:read` | native |
| `GET /favorites`, `PUT /favorites/{number}`, `DELETE /favorites/{number}` | `api.v1.favorites.index`, `.update`, `.destroy` | `app:read`, `app:write` | native |
| `GET /history`, `DELETE /history` | `api.v1.history.index`, `.destroy` | `app:read`, `app:write` | native |
| `PUT /hidden/listings/{number}`, `DELETE /hidden/listings/{number}` | `api.v1.hidden.listings.update`, `.destroy` | `app:write` | native |
| `PUT /listings/{number}/blocked-author`, `DELETE /listings/{number}/blocked-author` | `api.v1.listings.blocked-author.update`, `.destroy` | `app:write` | native |
| `GET /hidden`, `DELETE /hidden/authors/{id}`, `DELETE /hidden` | `api.v1.hidden.index`, `.authors.destroy`, `.destroy` | `app:read`, `app:write` | native |
| `POST /listings/{number}/reports`, `DELETE /listings/{number}/reports` | `api.v1.listings.reports.store`, `.destroy` | `app:write` | native |
| `POST /surveys/found`, `POST /surveys/found/where` | `api.v1.surveys.found.store`, `.where` | `app:write` | native |
| `GET /radars` | `api.v1.radars.index` | `app:read` | native |
| `POST /radars`, `PUT /radars/{id}`, `PATCH /radars/{id}`, `POST /radars/{id}/relax` | `api.v1.radars.store`, `.update`, `.patch`, `.relax` | `app:write`, behind the radar switch | native |
| `DELETE /radars/{id}` | `api.v1.radars.destroy` | `app:write` | native |
| `POST /events` | `api.v1.events.store` | `app:write` | native |
| `GET /landing/live` | `api.v1.landing.live` | public, cacheable | `stub`, cached `legacy` or cached `native` (`source.landing.live`) |
| `GET /landing/pins` | `api.v1.landing.pins` | public, cacheable | `stub`, cached `legacy` or cached `native` (`source.landing.pins`) |
| `GET /owner/listings`, `GET /owner/listings/{id}` | `api.v1.owner.listings.index`, `.show` | `app:read` | native |
| `POST /owner/listings`, `PATCH /owner/listings/{id}` | `api.v1.owner.listings.store`, `.update` | `app:write`, switch, `throttle:owner-writes` | native |
| `DELETE /owner/listings/{id}` | `api.v1.owner.listings.destroy` | `app:write`, `throttle:owner-writes` | native |
| `POST /owner/listings/{id}/photos`, `DELETE /owner/listings/{id}/photos/{photo}`, `PUT /owner/listings/{id}/photos/order` | `api.v1.owner.listings.photos.store`, `.destroy`, `.order` | `app:write`, switch, `throttle:owner-writes` (store also `throttle:uploads`) | native |
| `PUT /owner/listings/{id}/contact-mode` | `api.v1.owner.listings.contact-mode` | `app:write`, switch, `throttle:owner-writes` | native |
| `POST /owner/listings/{id}/phone-request`, `POST /owner/listings/{id}/publish` | `api.v1.owner.listings.phone-request`, `.publish` | `app:write`, switch, `throttle:owner-writes`, `throttle:owner-publish` | native |
| `PUT /owner/listings/{id}/status` | `api.v1.owner.listings.status` | `app:write`, switch for `active`, `throttle:owner-writes` | native |
| `GET /owner/listings/{id}/requests` | `api.v1.owner.listings.requests.index` | `app:read` | native |
| `POST /owner/requests/{id}/answer` | `api.v1.owner.requests.answer` | `app:write`, `throttle:owner-writes` | native |
| `PUT /owner/waitlist` | `api.v1.owner.waitlist.update` | `app:write`, `throttle:owner-writes` | native |
| `GET /owner/place`, `GET /owner/demand` | `api.v1.owner.place`, `.demand` | `app:read`, `throttle:owner-place` / `throttle:owner-demand` | native |
| `POST /listings/{number}/contact-request` | `api.v1.listings.contact-request.store` | `app:write` | native |

`{number}` is a listing number: 1 to 18 digits without a leading zero; anything else, zero included, is the router's
`404 not_found`, before authentication. `{id}` is a ULID. A foreign id answers like an unknown one, `404 not_found`. Stub scenarios of the personal and radar methods: `empty` (favourites, history, hidden, radars);
`no_chat`, `radar_limit`, `radar_duplicate` (radar writes); `existing`, `starter`, `few` (radar create); `ask_found`
(radar pause and delete); `agent_marked` (report). Settings: `card_rich` (`GET` and `PATCH /settings` with
`card_style: "rich"`) and `card_sample_unsent` (`POST /settings/card-sample` answers `sent: false`).

A held owner listing says only `hold_reason: on_hold` to its owner: which check, votes or operator stopped it stays with
the operators. In the owner's lists of requests the seeker's name, move-in text and message come without phone numbers,
links, e-mail addresses and @names (`***`), whoever wrote them.

`rich_cards_enabled` of `GET /reference` (WP-66) is HOMI's configuration, not a scenario: whether the bot can send the card
style `rich`. While it is `false` the Mini App does not offer the choice; `card_style` is read and written as before, and the
sample of a user who saved `rich` is the classic card.

`translation_enabled` of `GET /reference` (WP-111) is `false` while `source.listings.translation` is on `native`, which has no
translation: the Mini App then shows no «Перевести».

The owner cabinet on stubs (WP-80): the stub listing catalogue has HOMI's own listings `10000001` … `10000008`
(`origin: native`; request mode with no request, a request pending, given, declined, expired and cancelled; phone
mode; the stub user's own listing), a legacy self-placed listing in `gate` mode `100024` (`contact.mode: hidden`) and a
«claimed» owner `100025`. Every number at or above `10000000` is native (`ListingNumber`). Owner scenarios:
`owner_empty`, `owner_returning` (list, create, `GET /me`), `owner_limit`, `owner_disabled`, `owner_waitlisted`
(`GET /me`), `owner_pending` (`GET /me` with `owner.pending: 2`, the requests of the list's listing `01JF…03`; every
other profile has `pending: 0`, so the owner signals of WP-82 stay quiet), `demand_few`, `phone_set`, `phone_not_uz`, `phone_not_own`, `rejected_denied`, `rejected_limit`,
`held_check`, `review`, `review_no_code` (the video has come), `review_photos`, `review_photos_no_code` (the same two
states with a request for more photos) and `refused` (the check before the first publication on publish, show and
list, WP-94, WP-95 and WP-113), `publish_missing`, `listing_locked`, `owner_answer_in_bot`
(`PUT …/status`), `request_answer_closed`. The request method answers by number
(`10000001`, `10000005` → `201 pending`; `10000002` … `10000004` → `200` with their status; `10000006` →
`request_closed`; `10000007` → `contact_open`; `10000008` → `own_listing`; any other → `request_closed`) and knows
`no_chat`, `request_limit_fast`, `request_limit_day`, `request_limit_week` (with `Retry-After` 600, 3 600, 86 400),
`requests_blocked`, `request_closed`, `own_listing`, `contact_open` and `relay_on` (the card of `100024` in
`request` mode and its request `201`).

`POST /listings/{number}/reports` answers `hidden` and `agent_marked`, both always present. `hidden` is `true` for
the reasons `rented` and `fraud`. `agent_marked` is `true` only when the reason is `agent` and the author is marked
as a realtor, by this report or already; the stub answers `false`, and `true` for an `agent` report in the scenario
`agent_marked`. `DELETE /listings/{number}/reports` withdraws the caller's `rented` report on the listing and
nothing else. It answers `204`, also when there is nothing to withdraw, and `404 not_found` for an unknown listing.

The personal methods are HOMI's own data on every driver since WP-44 (while `SOURCES_NATIVE_STUBS` is on they answer
their fixtures and store nothing). Writes name the target state and are idempotent; a merged duplicate acts on its
survivor; a write on a listing HOMI has not filed asks the source (`404 not_found` when it does not exist, `503
source_unavailable` while the source is down), a list delete never does (`DELETE …/reports` resolves the listing
first). `GET /favorites` (newest first) and `GET /history` (last viewed first) page like the feed: `limit` 1 … 50,
default 20, `meta.next_cursor` until `null`; a cursor that does not decode ends the list quietly with an empty page,
and a page may be shorter than `limit` while its cursor is still set (a listing the source no longer gives is left
out). `GET /hidden` answers every blocked author and at most the 200 newest hidden listings. Blocking an author needs
the author HOMI files when a full card is read: on the stub driver it answers `404 not_found`; `listing_numbers`
holds at most the author's 500 newest live listings plus the one asked for, and `count` is the author's count.
`DELETE /hidden` clears the caller's hidden listings and blocked authors, not radar rules. A report is one vote per
user, listing and reason; a mark for everybody («сдано» hides the listing from every feed, «риелтор» takes the owner
label off the author) needs at least three distinct voters and a weighted sum (DEC-112, proposals in
`config/votes.php`), and each detector has a kill switch (`php artisan votes:detector`).

The radars are HOMI's own data on every driver since WP-45 (while `SOURCES_NATIVE_STUBS` is on they answer the WP-13
fixtures and store nothing). While radars are switched off (`radars_enabled: false`, DEC-51) `GET /radars` answers
`[]` and the four writes `403 radars_disabled`; `DELETE` works. A write checks, in this order, the switch, `no_chat`
(create, replace, switch on and relax, while the bot's chat is required), then the twin and the limit: `POST` of a
search the caller already has answers `200` with `kind: existing` (active, nothing written) or `kind: reactivated`
(paused, switched on), and `201` with `kind: created` otherwise; «the same search» ignores `posted_days`; the limit
counts the radars switched on, and lowering it keeps the existing ones; a user has at most 50 radars in all, paused
ones counted (DEC-113). A `PUT` of the same search with another `posted_days` or another polygon order is stored; one
that only reorders a list writes nothing. `starter` is how many listings the write sends
at once (0 while the starter is off); `options` (at most 5) are offered only when it is 0, and `relaxed` is then one
hint of the radar's flow or empty — both always arrays. `POST /radars/{id}/relax` takes the `code` of an option the
radar offered (`422` on `code` otherwise) and widens the radar from its current filters. `include=previews` adds each
radar's five newest listings, count and flow, shared by users with the same search for two minutes; `preview` is
`null` where the source failed, the list's 4-second budget ran out or its 10 source rounds were spent (active radars
first), and the list itself never fails because of it. `PATCH` reads its one change from the JSON body only: the same
key in the query string is `422`.

## Collectors

Both methods require a bearer token with `intake:write` from an active source. The source shares one `intake` limiter
across both methods. See the [collector contract](intake.md).

| Method | Route name | Purpose |
| ------ | ---------- | ------- |
| `POST /intake/listings` | `api.v1.intake.listings.store` | Push a batch of listing events with an `Idempotency-Key` |
| `GET /intake/listings/{externalId}` | `api.v1.intake.listings.show` | Read the source's stored version and status by its own listing ID |

## Keeping the contract current

| Change | Then run | CI fails when skipped |
| ------ | -------- | --------------------- |
| A route, form request or resource of `/api/v1` | `cd backend && composer openapi:export` | `composer openapi:check` (in `composer ci:check`) |
| `docs/api/openapi.json` | `cd frontend && pnpm types:generate` | `pnpm types:check` (in `make ci-frontend`) |
| A new method of `/api/v1` | a sample in `backend/tests/Support/ContractSamples.php` | `OpenApiConformanceTest` (a method without a sample, or an answer that does not fit `openapi.json`) |

The export reads the columns of the models from the database on the default connection, so it needs a migrated
PostgreSQL database (locally `backend/.env`; in CI the service of `backend.yml`). Never edit `openapi.json` or
`frontend/packages/types/src/generated/api.ts` by hand. Locally the documentation UI is at
`https://api.homi.loc/docs/api`. On staging and production it sits behind the same nginx basic auth as Horizon and
Telescope.

# WP-60 — Landing data

| Field | Value |
| ----- | ----- |
| Stage | E |
| Status | WAITING: built and gated (L1–L20, F1–F15, G1–G9; "As built after the re-review round"); the production track sets the env keys, the `/ls/` proxy and switches staging; the product owner answers the photo question of L18; then the defaults PR of step 12 |
| Depends on | WP-41 |
| Size | about 1 300 changed lines, S–M; a third of it is fixtures |
| Behaviour reference | `08` (RES-010, RES-011, RES-012, RES-013); `03b` §1.5, LND-032, §3.1 (BR-LND-007 … BR-LND-012, BR-LND-014 … BR-LND-016), §4.1 (LB-LND-004, LB-LND-005, LB-LND-012); `25` §4.2 … §4.5, §7; the contract fixed by WP-13; data shapes and rules of KV-BE-154, KV-BE-155, KV-BE-156 (not their "builder from own database" design, which is Wave 2); the public-read rules of KV-BE-159 |
| Needs from the production track | (1) Server env on staging and production: `LEGACY_LANDING_URL` (the origin of the legacy landing, public files, no key) and `LEGACY_LANDING_MEDIA_PUBLIC_URL`. (2) An nginx location on the media host of each environment that proxies and caches the legacy landing photos (block under "Photos"); it must be reachable by browsers. (3) Outbound `https` from the application servers to the legacy landing host. (4) The scheduler runs every minute (asked earlier); one entry arrives. (5) After the deploy and the env values: `php artisan sources:set source.landing.live legacy --by=<who> --reason="WP-60"` and the same for `source.landing.pins`, staging first, then production; after the defaults PR of step 12 is deployed, `php artisan sources:reset <feature> --all --by=<who> --reason="WP-60 default"` for both and `php artisan sources:check`. No migration |

## Goal

`GET /api/v1/landing/live` and `GET /api/v1/landing/pins` stop answering from fixtures: a legacy driver reads the
three public data files of the legacy landing, caches them, translates them into the v1 shape that WP-13 fixed, and
points every photo and every link at HOMI. The landing of WP-61 then shows live numbers, pins and prices.

## Scope

In:

- `LegacyLandingSource`, the `legacy` driver of `LandingSource`, with its file client, cache, last-good copy,
  translators and the scheduled refresh.
- The photo address rewrite for landing snapshots and the request for the proxy location.
- Golden fixtures of the three files and the contract tests; the fixture server entries for local and CI. The fixtures
  are recorded from a release with `showcase` (legacy landing `67b3942a8340` or later) and include a pin with
  `floor: null` (*added by the landing intake*).
- Switching the two features from `stub` to `legacy` on staging and production.

Out:

- The contract itself, the stub driver, the routes, requests, resources and OpenAPI entries — WP-13. This package
  changes the contract only by response headers. The landing intake (2026-11-20, the developer's answer 3 of
  `decisions/2026-11-20-landing-answers.md`) added `live.showcase` and a nullable pin `floor` on stubs; this package
  translates them (*added by the landing intake*).
- A `native` driver that builds the data from HOMI's own listings (the design of KV-BE-154 … KV-BE-156) — Wave 2.
- The statistics surface for SEO pages (KV-BE-159) — Wave 3.
- Rendering — WP-61.

## Decisions that bind this package

| # | Decision | Consequence here |
| - | -------- | ---------------- |
| 1 | `25` §7 and §4.2 — landing data comes from the public files of the legacy landing | The driver calls no legacy API method and sends no service key. `25` §4.2 names RES-010 … RES-012 and §7 names RES-010 … RES-013: the three data files are read by the driver, the snapshot photos (RES-013) are proxied |
| 2 | DEC-33 — only HOMI's servers call legacy | Locally and in CI the driver runs on recorded fixtures (`legacy.fake`); the real origin is set in the server env only |
| 3 | DEC-35, `25` §4.3 — a source per method | Two features, `source.landing.live` and `source.landing.pins`, each `stub` or `legacy`; switching needs no deploy and is reversible with `sources:reset` |
| 4 | DEC-40 — brand | Every `link` is rebuilt for HOMI's bot; the legacy bot name never leaves the backend |
| 5 | DEC-36 | Defects of the data are fixed in the translator: LB-LND-004 (point medians), LB-LND-005 (unused `dots`, no build time), LB-LND-012 (photo copies kept without end) |
| 6 | RK-25, `25` §4.5 | A failed fetch serves the last good copy; `503 source_unavailable` only when there is none |
| 7 | `25` §2 rule 7 | The answers hold no phone, no listing text, no author; the translator drops an item that contains a phone-like string |
| 8 | `25` §4.6 | OpenAPI and the generated types are regenerated if a header or a nullable changes; CI fails on drift |

## Decided by the lead (2026-12-14)

On 2026-12-14 a Codex read-only check compared this specification with the code it builds on: WP-10, WP-13,
WP-41, WP-42, WP-48, WP-55 and WP-57. The decisions below come from that check. They bind the build and override
the sections after them where the two differ.

**Contract and paths**

- **L1. WP-13's entry points stay.**
  - Kept as they are:
    - the contract `App\Services\Sources\Contracts\LandingSource`;
    - the data objects `App\Services\Sources\Data\{LandingLive,LandingPins,LandingPin,…}`;
    - the stub `App\Services\Sources\Stub\StubLandingSource`;
    - the controllers `App\Http\Controllers\Api\V1\Landing\{LandingLiveController,LandingPinsController}`;
    - the resources in `App\Http\Resources\Api\V1`;
    - the request `LandingPinsRequest`.
  - "Files" is wrong about where some files live. `docs/…` and `frontend/…` are at the repository root, not under
    `backend/`. The env template is `backend/.env.example`.
- **L2. `floors_total` becomes nullable.**
  - Since 2026-11-24 legacy sends `floors_total: null` on some pins (`baseline.md`, `1f7feec3b575`). A valid pin is
    kept rather than given an invented floor count.
  - This is a contract change, made in this PR:
    - `LandingPin::floorsTotal` becomes `?int`, and the resource follows;
    - one stub pin gets `floors_total: null`;
    - `docs/api/openapi.json` and the generated types are regenerated.
- **L3. Every other field keeps WP-13's shape.**
  - Nullable fields get an explicit `null`.
  - A missing `showcase` block or a missing deal gives `{"rent": [], "sale": []}`.
  - `photo_url` is already nullable.

**Legacy layer**

- **L4. The landing has its own breaker key space.**
  - `LegacyBreaker` gains an optional key prefix. The default is today's `legacy:breaker`, so the API breaker's keys
    and behaviour do not change.
  - The landing instance uses `legacy:landing:breaker`.
  - Test: landing failures do not open the API breaker, and API failures do not open the landing one.
- **L5. `LegacyLandingFiles` is its own unauthenticated client.**
  - It never goes through `LegacyClient` and never sends the `legacy.auth.header` header. A test asserts that the
    header is absent.
  - Requests: timeout `legacy.landing.timeout` (10 s) and `Accept: application/json`.
  - One retry, after any of:
    - a connection failure;
    - a 5xx answer;
    - a 200 whose body is not valid JSON (the file is rewritten while being read).

    A 4xx answer is not retried.
  - Conditional headers are sent only when a stored body exists. A `304` with a stored body keeps that body. A `304`
    without one is a `LegacyContractError`.
- **L6. `LegacyFakeServer` serves the landing origin.**
  - When `legacy.fake` is true, a request to the host of `legacy.landing.base_url` is answered before the
    authenticated API branch, without the auth header.
  - Only `/data/live.json`, `/data/pins-rent.json` and `/data/pins-sale.json` are served, from
    `resources/fixtures/legacy/landing/`. Any other path on that host answers `404`.
  - The fake answers whatever origin is configured, the default `https://legacy-landing.invalid` included. This is
    the rule `legacy.base_url` follows with `https://legacy.invalid` (WP-41).
- **L7. The landing origin is filtered in Telescope the way `legacy.base_url` is**
  (`TelescopeServiceProvider`), so recorded landing bodies are never kept.

**Cache and refresh**

- **L8. One entry per file, validated before it is stored.**
  - Keys: `legacy:landing:live`, `legacy:landing:pins:rent` and `legacy:landing:pins:sale`.
  - Each entry holds:
    - `body` (the raw text);
    - `etag` and `last_modified`;
    - `fetched_at`, the last `200`;
    - `checked_at`, the last `200` or `304`.
  - A body replaces the stored one only after it decodes and passes the translator's shape check. A bad body keeps the
    previous copy and is logged as `LegacyContractError`.
  - The pattern follows `LegacyReferenceSource::cached()` / `afterFailure()`:
    - a refresh lock;
    - the last good copy when the lock is busy;
    - a failure cooldown of `legacy.cache.after_failure`;
    - `503` on a cold start with no copy.
- **L9. Freshness and staleness are measured from `checked_at`.**
  - Younger than `landing.fresh_seconds` (900): answered with no network call.
  - Older: one caller refreshes under `legacy:landing:<file>:refresh`. Its lock lasts the whole fetch budget:
    2 × (timeout + connect timeout) + 5 s.
  - Other callers get the stored copy at once while it is younger than `landing.stale_seconds` (86 400). With no
    usable copy they get `SourceUnavailable`.
  - One `warning` per file and hour while a stale copy is served.
- **L10. `generated_at` is the file's `Last-Modified`.** Without one it is `fetched_at`. A `304` does not change it.
- **L11. `landing:refresh` (`App\Console\Commands\Sources\RefreshLanding`) runs every ten minutes,
  `withoutOverlapping(10)`, `onOneServer()`.**
  - It revalidates all three files with conditional requests, whatever their age.
  - "Unconfigured" means the default host `legacy-landing.invalid` **and** `legacy.fake` off. In that case the
    command prints one line and exits `0` with no network call. With the fake on, it refreshes from the fixtures.
  - It exits non-zero only when a file has no usable copy after the run.

**Translation**

- **L12. Tones.** `good`, `high`, `same`, `mixed` and `no_repair` are passed through; anything else becomes `null`.
  The stub keeps its own fixtures.
- **L13. District codes are canonicalised to underscores.**
  - The name comes from `ReferenceSource` in the request's language for every language, `ru` included.
  - The legacy name is kept when the code is unknown, or when the reference data is unavailable. In that case the
    answer does not fail.
- **L14. Typed fields are checked by format; the phone guard runs on free text only.**
  - Format checks:
    - `now` and `seen_at` must be ISO 8601;
    - a district code must match `^[a-z0-9_]{1,64}$` after canonicalising;
    - `tone` follows L12.

    A value that fails its format check is a `LegacyContractError` for `now`. For an item field, it drops that item.
  - Only the free text that is kept, `point` and a kept legacy district name, is checked against the phone detection
    of WP-55 (`PiiMasker` / `PhoneMasker`). If no public predicate exists, a narrow `containsPhone()` is added over the
    same pattern, with no change to `mask()`.
  - Test: realistic timestamps and prices drop nothing.
  - An item that matches is dropped, with one `warning` per answer that names the file and the item number, never the
    text.
  - `link` and `photo_url` are rebuilt, never passed through, so they are not checked.
- **L15. Links come from `MiniAppUrl::startApp('l_<number>-web')`.** When it returns `null` (no bot username), the
  driver throws `SourceUnavailable` and logs `landing.bot_username_missing`, because `link` is required.
- **L16. Photos.**
  - `photo_url` is `<landing.media_public_url>/<id>.webp`, with `<id>` taken from `img/snap/<id>.webp` by the strict
    pattern `^img/snap/([A-Za-z0-9_-]{1,64})\.webp$`.
  - Any other value, or an empty prefix, gives `null`.
- **L17. Withdrawn listings are filtered by one batched query per answer.**
  - The numbers of `latest` and `pins` are checked against `listing_refs.gone_at IS NOT NULL` and
    `listing_marks.taken_down_at IS NOT NULL`. Both tables are keyed by `listing_number`.
  - The filter runs on every answer, so a takedown applies at once. Only the raw file is cached.

**HTTP surface**

- **L18. The routes keep `throttle:v1-public`; there is no `throttle:landing`.**
  - Both drivers get these headers:
    - `Cache-Control: public, max-age=300, stale-while-revalidate=1800`;
    - `ETag`, a quoted SHA-256 of the JSON of `data` and `meta.source`, after localisation and the takedown filter
      (`sourced()` writes nothing per request today);
    - `Last-Modified` from `generated_at`;
    - `Vary: Accept-Language`, which the controllers already append.
  - **`304` only on an `If-None-Match` match.**
    - The comparison is weak: `W/` is ignored, because nginx gzip makes a strong ETag weak.
    - `If-Modified-Since` never gives `304`. `Last-Modified` does not move when a takedown changes the body, so a date
      match could keep a withdrawn listing. Do not use `isNotModified()`.
    - Test: a takedown between two requests, then the old ETag and the old `If-Modified-Since`, gives `200` without
      the item.
  - A `304` has no body.
  - A `503` carries `Cache-Control: no-store`.
  - OpenAPI documents the `304`, the `503` and the headers, through Scramble attributes on the controllers:
    - `#[Header('ETag', type: 'string')]`, the same for `Cache-Control` and `Last-Modified`;
    - `#[Response(status: 304, description: …)]`;
    - `@throws SourceUnavailable` for the `503`.
  - **Accepted:** a withdrawn listing can stay up to 35 minutes in a caller's HTTP cache. HOMI's own answers drop it
    at once (L17).
  - **Photos (corrected after F12):** HOMI stops linking a withdrawn listing's photo at once. But legacy never deletes
    its snapshots (LB-LND-012), so `/ls/<id>.webp` keeps answering on HOMI's media host for as long as legacy keeps
    the file. That is not limited to 24 hours.
  - **Open for the product owner and legal before the switch-on, like WP-59's R7:** is that acceptable? The
    alternative is a HOMI-side deny list of the withdrawn snapshot ids in the proxy, or signed photo addresses.

**Rollout and tests**

- **L19. One implementation PR.**
  - A separate shared-file PR adds the two env keys to `backend/.env.example` and `docs/infrastructure/environments.md`.
  - Step 12's defaults PR follows staging and production verification. It adds the landing case to
    `tests/Feature/Contract/ServerDefaultsTest.php`, creating the file if WP-48 part B has not.
  - On a server, `sources:check` exits `0` only when the defaults of every feature are usable. That depends on WP-48
    part B too, not only on this package.
- **L20. Authorised changes to existing tests:**
  - `tests/Feature/Api/V1/Landing/*`, for the contract change and so that `LandingContractTest` tests an explicitly
    unbound driver;
  - `tests/Feature/Sources/SourceCommandsTest.php`, which now expects both landing drivers;
  - `tests/Feature/Contract/OpenApiConformanceTest.php` and `tests/Support/ContractSamples.php`, which gain sale and
    the landing origin;
  - `tests/Feature/Contract/SourceHonestyTest.php`: the `503` before switch-on stays, and legacy success after the
    rules is added;
  - **new** test files only under `tests/Feature/Sources/Legacy/` and `tests/Unit/Sources/Legacy/`. The existing
    tests there are the regression net for `LegacyBreaker` and `LegacyFakeServer`, and must pass unchanged;
  - the Telescope filter test, if one exists, extended for the landing origin.


## Design

### Driver

`App\Services\Sources\Legacy\LegacyLandingSource implements LandingSource` (contract of WP-10 and WP-13):

```php
public function live(SourceContext $context): LandingLive;
public function pins(string $deal, SourceContext $context): LandingPins;   // 'rent' or 'sale'
```

Bound in `config/sources.php` under `capabilities.landing.drivers.legacy`. The two features are moved the way
WP-48 moved the others: first a stored rule (`sources:set`), then a small PR that makes `legacy` their default for
`staging` and `production` (`local` and `testing` stay `stub`), then `sources:reset --all`. Since WP-48 the servers
run with `SOURCES_ALLOW_STUB=false`: until this package switches them, the two methods answer `503
source_unavailable` there, never a stub.

`App\Services\Sources\Legacy\LegacyLandingFiles` fetches a file:

- `GET <legacy.landing.base_url>/data/live.json`, `/data/pins-rent.json`, `/data/pins-sale.json`, with
  `Accept: application/json`, timeout `legacy.landing.timeout` (10 s), one retry. It does **not** go through
  `LegacyClient`: these files live on another host and must never receive the service key header.
- It sends `If-None-Match` and `If-Modified-Since` from the previous answer; `304` keeps the stored body.
- It uses `LegacyBreaker` of WP-41 with its own name (`landing`), so a dead landing host does not open the breaker
  of the listing methods, and the other way round.
- `LegacyFakeServer` of WP-41 gains the landing origin: when `legacy.fake` is true the three paths are served from
  `backend/resources/fixtures/legacy/landing/`.

Configuration, added to `backend/config/legacy.php`:

| Key | Env | Default | Meaning |
| --- | --- | ------- | ------- |
| `landing.base_url` | `LEGACY_LANDING_URL` | `https://legacy-landing.invalid` | origin of the legacy landing; unset ⇒ the driver is unavailable |
| `landing.media_public_url` | `LEGACY_LANDING_MEDIA_PUBLIC_URL` | empty | public prefix of the snapshot proxy; empty ⇒ pins are published without photos |
| `landing.fresh_seconds` | — | 900 | how long a fetched file is used without asking again |
| `landing.stale_seconds` | — | 86 400 | how long the last good copy may be served after fetches fail |
| `landing.timeout` | — | 10 | seconds |

### Cache and refresh

| Item | Rule |
| ---- | ---- |
| Keys | `legacy:landing:live`, `legacy:landing:pins:rent`, `legacy:landing:pins:sale` — each holds the raw body, `etag`, `last_modified`, `fetched_at` |
| Fresh | younger than `fresh_seconds`: answered from the cache, no network |
| Refresh on request | older: one caller refreshes under `Cache::lock("legacy:landing:<file>", 15)`; the others get the stored copy at once |
| Scheduled refresh | `php artisan landing:refresh`, every ten minutes, `onOneServer`: fetches the three files, so a page request almost never waits for legacy. Legacy rewrites the files about once a day and serves them with `max-age=1800` (LND-032, RES-010) |
| Failure | the stored copy is served while it is younger than `stale_seconds`; one `warning` log line per file and hour; `SourceUnavailable` (→ `503 source_unavailable`) only without a usable copy |
| Bad content | a body that is not JSON or fails the shape check is treated as a failure and logged as `LegacyContractError` (the release-drift signal of RK-26); the previous copy stays |

The translated answer is not cached separately: translation is cheap and depends on the language.

### Translation

`App\Services\Sources\Legacy\Translators\LandingLiveTranslator` and `LandingPinsTranslator`. Unknown keys are
ignored; a missing required key is a `LegacyContractError`.

`live.json` → `LandingLive`:

| Legacy | v1 | Rule |
| ------ | -- | ---- |
| `now` | `now` | ISO 8601 with offset |
| — | `generated_at` | the `Last-Modified` of the file, else the fetch time (fix of LB-LND-005: the page can tell how old the numbers are) |
| `day`, `week` | `day`, `week` | integers ≥ 0; `day` is clamped to `week` |
| `since` | — | dropped (always `null`, unused) |
| `latest[].id` | `latest[].number` | integer; at most 6 items, order kept (newest first) |
| `latest[].rooms`, `price_usd`, `area`, `seen_at` | same names | `price_usd` integer; `area` number or `null` |
| `latest[].delta` | `delta_pct` | integer per cent against the market |
| `latest[].tone` | `tone` | one of `good`, `high`, `same`, `mixed`, `no_repair`; anything else → `null` (BR-LND-012) |
| `latest[].district`, `district_code` | `district: {code, name}` | name in the request language, see below |
| `latest[].link` | `link` | rebuilt: `https://t.me/<bot username>?startapp=l_<number>-web` from `telegram.bot.username` (the legacy value names the legacy bot) |
| `sheet.all`, `sheet.demo` | same | `{count: int, per_day: float}`; `demo.count` clamped to `all.count` |
| `showcase.rent.districts`, `showcase.sale.districts` (a map `<district code>` → count; since legacy landing release `67b3942a8340`) | `showcase.rent`, `showcase.sale`: lists of `{district_code, count}` | one entry per code with a count above 0, codes normalised as the district names below; a missing `showcase` or deal → `[]` (legacy then shows the districts without numbers). `showcase.<deal>.total` and `.owners` are dropped: legacy's code does not read them (*added by the landing intake*) |

`pins-<deal>.json` → `LandingPins`:

| Legacy | v1 | Rule |
| ------ | -- | ---- |
| — | `generated_at` | as above |
| `bargains_week` | `bargains_week` | integer, or `null` (always `null` for `sale`) (BR-LND-009) |
| `pins[].id` | `number` | |
| `pins[].x`, `y` | `x`, `y` | per cent on the landing's static map image; a pin outside 0 … 100 is dropped |
| `rooms`, `price_usd`, `area`, `floor`, `floors_total`, `age_min`, `in_all`, `in_rooms` | same names | types as the contract (BR-LND-010, BR-LND-011); `floor` may be `null` (legacy data since 2026-11-19; the contract allows it since the landing intake) |
| `delta`, `tone` | `delta_pct`, `tone` | as for `latest` |
| `district`, `district_code` | `district: {code, name}` | either may be `null` (legacy data since 2026-11-19) → `district: null`; the pin is kept (it keeps its `point`) |
| `point` | `point` | landmark name as legacy gives it (Russian); passed through for every language |
| `photo` (`img/snap/<id>.webp`) | `photo_url` | `<media_public_url>/<id>.webp`; see "Photos" |
| `link` | `link` | rebuilt as above |
| `is_owner` | `is_owner` | `true`, `false` or `null` |
| `medians[]` | `medians[]` | only rows whose `district_code` is a district: rows with the prefix `pt:` are dropped (fix of LB-LND-004 — the legacy page showed about two thousand point medians as district buttons). `[]` for `sale` (BR-LND-008) |
| `dots` | — | dropped (unused, LB-LND-005) |

Rules for both:

- **District names.** The files are the same for every language and carry Russian names. For `uz` and `en` the name
  is taken from the reference data (`ReferenceSource`, cached, WP-41) by `district_code`; a code the reference data
  does not know keeps the legacy name. Codes in the files use underscores (`mirzo_ulugbek`); the lookup compares
  after normalising `-` and `_`.
- **Withdrawn listings.** A listing number that HOMI already knows as gone (`listing_refs.gone_at`, WP-42) or that
  carries a takedown mark (`listing_marks.taken_down_at`, the column and the command `delivery:withdraw` of WP-57)
  is left out of `latest` and `pins`
  (SEC-REQ-040). This is one indexed query per answer.
- **Privacy guard.** Any string value that matches the phone pattern of `App\Services\Parsing\PiiMasker` (WP-55,
  earlier in the queue, so the class exists) removes its item and writes one `warning`.
- **No suspicion labels**: the answer has the tri-state `is_owner` only (SEC-REQ-045).
- The driver never formats text: the counter rules (BR-LND-007), the push list (BR-LND-014) and the «≈N в день»
  wording (BR-LND-015, BR-LND-016) are rules of the page (WP-61).

### Photos

Legacy keeps unsigned copies of channel photos at `img/snap/<id>.webp` without removing them (LB-LND-012, RES-013).
HOMI stores no copy. `photo_url` points at a proxy on HOMI's media host, as listing photos do (`25` §4.5, WP-42).
Request to the production track, on the media host of each environment:

```nginx
# LEGACY_LANDING_MEDIA_PUBLIC_URL = https://<media host>/ls; only /ls/<id>.webp is served (F12).
location ~ "^/ls/(?<landing_photo_id>[A-Za-z0-9_-]{1,64})\.webp$" {
    resolver <environment DNS resolver>;
    proxy_pass https://<legacy landing host>/img/snap/$landing_photo_id.webp;
    proxy_set_header Host <legacy landing host>;
    proxy_ssl_server_name on;
    proxy_set_header Cookie ""; proxy_set_header Referer "";
    proxy_hide_header Set-Cookie; proxy_ignore_headers Set-Cookie X-Accel-Redirect;
    proxy_hide_header Content-Type;
    add_header Content-Type image/webp;
    proxy_hide_header Location; proxy_hide_header Refresh;   # an unlisted 3xx cannot redirect off the media host
    proxy_intercept_errors on;
    error_page 301 302 303 307 308 400 401 403 404 405 410 429 500 501 502 503 504 =404 /ls-not-found;
    proxy_cache <a cache zone>; proxy_cache_key $uri;
    proxy_cache_valid 200 24h; proxy_cache_valid 404 5m;
    add_header X-Robots-Tag "noindex" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'none'; sandbox" always;
    # Repeat the server's Strict-Transport-Security here: a location-level add_header drops the server-level ones.
    limit_except GET HEAD { deny all; }
}
location = /ls-not-found { internal; return 404; }
location /ls/ { return 404; }
```

A photo that legacy removes disappears from HOMI within a day; a pin that is filtered out as withdrawn is no longer
linked at all. While `landing.media_public_url` is empty the driver sets `photo_url` to `null`; if the resource of
WP-13 does not allow `null` there, make the field nullable in this PR and regenerate OpenAPI and the types.

### HTTP surface

The routes, the request class and the resources are those of WP-13. Added here:

| Aspect | Rule |
| ------ | ---- |
| Access | public, no token; the limiter the stub routes already use — if they have none, `throttle:landing` (120 per minute per IP) defined in `AppServiceProvider` |
| `meta.source` | `legacy` or `stub`, from the resolved driver |
| Caching headers | `Cache-Control: public, max-age=300, stale-while-revalidate=1800`; `ETag` (hash of the body); `Last-Modified` = `generated_at`; `Vary: Accept-Language`; `If-None-Match` → `304` |
| Language | `Accept-Language` picks `ru`, `uz` or `en` for district names; default `ru` |
| Errors | `422 validation_failed` for an unknown `deal`; `503 source_unavailable` without a usable copy; `429 rate_limited` |
| CORS | none: the landing app fetches on its server (WP-61); the methods are not called from browsers |

## Files

All paths under `backend/`.

- `app/Services/Sources/Legacy/{LegacyLandingSource,LegacyLandingFiles}.php`
- `app/Services/Sources/Legacy/Translators/{LandingLiveTranslator,LandingPinsTranslator}.php`
- `app/Services/Sources/Legacy/LegacyFakeServer.php` (the landing origin)
- `app/Console/Commands/Sources/RefreshLanding.php` (`landing:refresh`), `routes/console.php`
- `app/Http/Controllers/Api/V1/Landing/{LandingLiveController,LandingPinsController}.php` (headers, `304`)
- `config/legacy.php` (`landing.*`), `config/sources.php` (driver binding)
- `resources/fixtures/legacy/landing/{live,pins-rent,pins-sale}.json` and variants `live.missing_key.json`,
  `pins-rent.point_medians.json`, `pins-rent.phone.json`; `resources/fixtures/legacy/README.md` (their source)
- `tests/Unit/Sources/Legacy/{LandingLiveTranslatorTest,LandingPinsTranslatorTest}.php`
- `tests/Feature/Sources/Legacy/{LegacyLandingFilesTest,LegacyLandingSourceTest,LandingGoldenContractTest}.php`
- `tests/Feature/Api/V1/Landing/{LandingDriversContractTest,LandingHeadersTest}.php`
- Shared file, separate small PR: `.env.example` (`LEGACY_LANDING_URL`, `LEGACY_LANDING_MEDIA_PUBLIC_URL`);
  `docs/infrastructure/environments.md`
- `docs/api/openapi.json`, `frontend/packages/types/src/generated/api.ts` (only if a nullable or a header changed)

## Steps

Generators always with `--no-interaction`; tests first inside each step; Pint after every PHP edit.

1. Read the specifications of WP-13 (contract, stub driver), WP-10 (flags, `SourceManager`) and WP-41 (client,
   breaker, fake server, fixture rules). Note differences in "Handoff".
2. Fixtures: write the three files from the shapes of `08` (RES-010 … RES-012) and `03b` §1.5 with synthetic values
   — six `latest` items, about twenty pins per deal, district medians plus a few `pt:` rows, no real listing
   numbers, channels or photos. Record their source in the fixtures `README.md`.
3. `LandingLiveTranslator`, `LandingPinsTranslator` with unit tests on the fixtures and the variant files.
4. `LegacyLandingFiles`: conditional requests, timeout, retry, breaker; the fake-server entries;
   `LegacyLandingFilesTest`.
5. `LegacyLandingSource`: cache, lock, last-good copy, the withdrawn filter, the district-name lookup; bind the
   driver; `LegacyLandingSourceTest`.
6. `landing:refresh` and its schedule entry.
7. Controllers: headers and `304`; `LandingHeadersTest`.
8. `LandingDriversContractTest`: the stub and the legacy driver answer the same schema; `LandingGoldenContractTest`.
9. Locally: `php artisan sources:set source.landing.live legacy --by=<you> --reason=local-check`, call the method,
   see `meta.source = legacy`, then `php artisan sources:reset source.landing.live --all --by=<you>
   --reason=local-check` (the form WP-48 uses). Regenerate OpenAPI and the types if anything changed.
10. `make ci-backend`; the env key PR; PR; deploy with both features still on `stub`.
11. With the production track: env values, the nginx location, then the two `sources:set` calls on staging; check
    the two methods and three photo addresses; the same on production.
12. The defaults PR: `legacy` as the default of both features for `staging` and `production`, the case in
    `ServerDefaultsTest` of WP-48; after its deploy `sources:reset --all` for both and `sources:check`. *Prepared on
    2026-12-24 on `feat/wp-48-server-defaults`, in one pull request with WP-48 part B; nothing was run. It is merged
    only after both features have soaked on production (step 11).*

## Behaviour to reproduce

The legacy landing loads three JSON files and renders live blocks from them (LND-032). HOMI's landing gets the same
facts from two API methods; the table says what must stay true for the page of WP-61.

| # | Fact the page relies on | Rule | Kept by |
| - | ----------------------- | ---- | ------- |
| 1 | The counter shows `day` when it is at least 100, else `week` when at least 100, else nothing | BR-LND-007 | `day` and `week` are real numbers from the file, never padded |
| 2 | Up to four lock-screen pushes are built from `latest` | BR-LND-014 | `latest` keeps order and at most six items; fewer are not padded |
| 3 | The filter-sheet footer says «≈N в день», or a weekly number when `per_day` is below 1 | BR-LND-015, BR-LND-016 | `sheet.all`, `sheet.demo` with `per_day` as a float |
| 4 | Pins sit on the static map by `x`, `y`; the demo feed filters them by rooms, price, district, owner | BR-LND-010, BR-LND-011 | pin fields and types as the contract |
| 5 | Price tones | BR-LND-012 | the closed tone set, else `null` |
| 6 | The savings block uses district medians for 1 … 3 rooms | BR-LND-008 | district rows only; the page filters rooms |
| 7 | The bargains line appears when `bargains_week` is at least 100 | BR-LND-009 | the number as legacy gives it; `null` for sale |
| 8 | Every card and push links into the bot | LND-030 | `link` to HOMI's bot with `startapp=l_<number>-web` |
| 9 | Data may be a day old; a failed load leaves static text | LND-032 | `generated_at`; last-good copy; `503` only without one |

Defects fixed:

| # | Defect | Fix |
| - | ------ | --- |
| 1 | LB-LND-004 — point medians shown as districts | dropped in the translator |
| 2 | LB-LND-005 — constant cache key on the data files, dead `dots`, no build time | `ETag`, short `max-age`, `generated_at`; `dots` dropped |
| 3 | LB-LND-012 — photo copies of third parties kept without end and unsigned | no copy in HOMI; a one-day proxy cache; `noindex`; withdrawn listings unlinked |

Edge cases:

- Fewer than six `latest` items or an empty `pins` array: answered as they are; the page handles empty states.
- `tone` values the page does not know (`no_repair` appears for sale): passed when in the closed set, else `null`.
- The legacy host answers `200` with an HTML error page: treated as bad content; the previous copy stays.
- The files are rewritten while being read: a body that fails JSON decoding is retried once.
- A listing merged at legacy keeps the number legacy publishes; HOMI does not resolve aliases here.
- Staging and production each have their own cache; both read the same legacy files.

## Tests

| # | Layer | Test | Cases |
| - | ----- | ---- | ----- |
| 1 | Unit | `LandingLiveTranslatorTest` | field-by-field mapping of the fixture; `since` absent; `link` names HOMI's bot and never the legacy one; unknown tone → `null`; `day` above `week` clamped; a missing `latest` key → `LegacyContractError`; no value of the answer matches the phone pattern; `showcase` map → lists by code, a count of 0 dropped, no `showcase` → `[]`, `total` and `owners` absent |
| 2 | Unit | `LandingPinsTranslatorTest` | mapping; `pt:` medians dropped; `dots` absent; pin outside 0 … 100 dropped; `photo_url` built from the prefix, `null` without it; `is_owner` tri-state; sale → `bargains_week` null and `medians` empty; an item with a phone-like string dropped with a warning; a pin with `floor: null` and one with `district_code: null` kept |
| 3 | Feature | `LegacyLandingFilesTest` | sends no service key header; `If-None-Match` and `304`; timeout and one retry; breaker `landing` opens without touching the listing breaker; the fake server serves the fixtures |
| 4 | Feature | `LegacyLandingSourceTest` | fresh copy → no request; old copy → one refresh under the lock, concurrent callers served the stored copy; fetch fails → last good copy and one warning; no copy → `SourceUnavailable`; HTML body → previous copy kept; uz and en district names from the reference data, unknown code keeps the legacy name; a number with `gone_at` or a takedown mark is absent |
| 5 | Contract | `LandingDriversContractTest` | stub and legacy answers validate against the same schema for `live`, `pins?deal=rent`, `pins?deal=sale` |
| 6 | Contract | `LandingGoldenContractTest` | each recorded file fits its translator; removing a required key from a copy of the fixture fails with the key named |
| 7 | Feature | `LandingHeadersTest` | no token needed; `Cache-Control`, `ETag`, `Last-Modified`, `Vary`; `If-None-Match` → `304`; `deal=x` → `422`; `meta.source` follows the feature; `503` body in the envelope; the limiter answers `429` |
| 8 | Static | OpenAPI and generated types current (`make ci-backend`, `make ci-frontend`) | |

## Acceptance checklist

- [ ] With both features on `legacy`, `GET /api/v1/landing/live` and `/landing/pins?deal=rent|sale` answer in the
      shape of WP-13 with `meta.source = legacy`.
- [ ] Every `link` opens HOMI's bot of that environment; the string of the legacy bot name does not occur in any
      answer.
- [ ] `medians` contains district rows only; `dots` and `since` do not occur.
- [ ] District names follow `Accept-Language` in ru, uz and en.
- [ ] Three `photo_url` values of an answer load from HOMI's media host on staging and on production.
- [ ] With the legacy landing host unreachable (blocked in a staging test) the methods keep answering from the
      stored copy; after the copy is cleared they answer `503 source_unavailable`.
- [ ] No answer contains a phone number, a listing text or an author.
- [ ] `sources:list` shows `legacy` as the default of both features on staging and production with empty rules;
      `sources:check` exits 0. A rule that names `stub` is refused there, and without a driver the methods answer
      `503 source_unavailable` (tried on staging).
- [ ] `landing:refresh` runs from the scheduler; a page request does not wait for legacy.
- [ ] The contract tests for both drivers are green; OpenAPI and the generated types are current; `make ci-backend`
      is green.

## Fix round (2026-12-14)

After the build, two Claude reviews looked at it: a specification review (`executor`) and a security review
(`security-reviewer`). Neither found anything High. The decisions below bind the fix round. They override L1–L20
where they differ.

**Size and shape**

- **F1. Caps on the upstream file.**
  - The body is read up to 2 MiB.
    - A `Content-Length` above the cap is refused before the body is read.
    - A body without `Content-Length` is cut off at the cap plus one byte and refused.
    - Either case is a `LegacyContractError`: no retry, and it does not count as a breaker failure. The previous copy
      stays.
  - Item caps, checked after `pt:` medians and other ignored blocks are dropped. Exceeding one is a
    `LegacyContractError` for the whole file:
    - 2 000 pins;
    - 200 `latest` items;
    - 300 showcase districts per deal;
    - 500 medians.

    These are about ten times the real files, which hold about 160 pins and 36 medians (`03b`).
  - With these caps the takedown query stays far below PostgreSQL's limit on bound parameters, so it is not chunked.
- **F2. A showcase deal that is present but has no usable `districts` gives `[]`; it is not a contract error.**
  - District codes are canonicalised (L13). Codes that become the same after that are merged into one entry: their
    counts are added, and the first name is kept.

**Stored data (supersedes L8's raw body)**

- **F3. The cache keeps a projection, not the raw file.**
  - After a `200`, the translator builds a projection. It is a JSON object in the legacy shape that keeps only the
    fields the answers use.
  - Items are dropped at this step, never stored:
    - items that are invalid;
    - items with contact data (F4);
    - items that are too long (F4).
  - `dots`, `since`, `pt:` medians, `total`, `owners` and every unknown key are not stored.
  - The projection is stored as `body`, with the upstream `etag` and `last_modified`, so conditional requests keep
    working. Answers translate the projection the same way, for every language.
  - The drop warnings of F4 are written once per fetch, not on every answer. Each names the file and the count, never
    the text.
  - A `304` keeps the stored projection.
- **F4. Free text: contacts, length, control characters.**
  - Applies to `point` and a kept legacy district name. Steps, in order:
    1. Control characters (`\p{Cc}`, and the bidirectional overrides U+202A–U+202E and U+2066–U+2069) are removed,
       then the text is trimmed.
    2. An item whose text is still longer than 120 characters (`point`) or 64 (district name) is dropped.
    3. An item is dropped when any rule of `PiiMasker::mask()` finds something: a link, a handle, an e-mail, a phone,
       a card number or a long digit run. A new `PiiMasker::containsContact()` reports this through `mask()`'s
       `MaskedText::masked()`, and `mask()` itself is unchanged.
  - `containsContact()` replaces the build's `containsPhone()`.
  - Test: realistic addresses and district names in ru, uz Latin and uz Cyrillic drop nothing. If a realistic address
    trips a rule, the build reports it and does not loosen `mask()`.
  - A `point` that is empty after step 1 becomes `null`.
- **F5. `latest`: all valid items are stored (F1 caps them at 200). The answer drops withdrawn items first (L17),
  then keeps the first six.**

**Withdrawn listings**

- **F6. Aliases follow `TakedownListingSource::isTakenDown()`.**
  - A number is withdrawn in any of these cases:
    - its own `listing_refs` row has `gone_at`;
    - its own `listing_marks` row has `taken_down_at`;
    - its `merged_into` survivor has either of those.
  - All of it runs in one batched query per answer. This replaces the specification's "HOMI does not resolve aliases"
    for the landing.

**Refresh and logs**

- **F7. `landing:refresh` ignores the failure cooldown and always tries.**
  - The cooldown only throttles callers in the request path. The command runs at most every ten minutes.
- **F8. The hourly stale warning stays as built.** It also fires when the copy is older than `fresh_seconds` and
  another caller holds the lock. That is still "a stale copy served".
- **F9. Log context:**
  - `landing.legacy_contract_error` gets `LegacyContractError::context()`, which holds the path, the problem and the
    key names, never values;
  - both breakers' "opened" and "closed" lines get `breaker` with the key prefix.

  The existing breaker tests keep passing: they match level and message.
- **F10. `DATE_RFC7231` has been deprecated since PHP 8.5.** Use the literal format `'D, d M Y H:i:s \G\M\T'` in the
  code and in the tests.

**Configuration**

- **F11. On staging and production, the application refuses to boot when `legacy.landing.base_url` is not
  `https`.**
  - This follows `SourceServiceProvider`'s other boot guards.
  - It does not check private addresses. The origin is set by the production track, and resolving names at boot is
    not wanted.

**Photo proxy (production track, documentation only)**

- **F12. The nginx block under "Photos" is tightened:**
  - a regex location for `<id>.webp` only;
  - the upstream `Content-Type` is replaced by `image/webp`;
  - `Content-Security-Policy: default-src 'none'; sandbox`;
  - upstream redirects and errors answer `404`.

  Legacy serves the same photos publicly at its own origin, so the proxy adds no exposure beyond legacy's own.
  HOMI stops linking a withdrawn listing's photo at once. Whether the address may keep answering on HOMI's media host
  is the open question under L18.

**Tests**

- **F13. Missing tests to add:**
  - a pin outside the range on `y`, and one below 0;
  - a `latest` item with `district_code: null`;
  - contact data in a `latest` item's fallback district name;
  - a `304` at the source that keeps a `generated_at` built from `Last-Modified`;
  - the legacy driver's ETag changing with the language;
  - a `gone_at` takedown at the HTTP level;
  - an alias of a withdrawn survivor (F6);
  - the caps of F1, with and without `Content-Length`;
  - F2's merge of duplicate codes;
  - F3: the stored entry holds no dropped item, no `dots` and no unknown key;
  - F4;
  - F5: the seventh item fills a withdrawn slot;
  - F7;
  - F9's log context;
  - F11;
  - a unit assertion on `LegacyLandingFiles::refreshSeconds()`.
- **F14. Assertions that cannot fail are replaced:**
  - The checks for `since`, `total`, `owners` and `dots` on data objects (`LandingLiveTranslatorTest`,
    `LandingPinsTranslatorTest`) move to the stored projection (F3), where they can fail.
  - The phone check runs on the phone and contact fixtures. It walks every string of the HTTP answer through
    `PiiMasker::containsContact()`.

**For WP-61**

- **F15. `is_owner` and `tone` carry legacy's owner and price labels as they are (WP-13 contract).** WP-61 words them
  neutrally and can hide them (review rule 10).


## Re-review round (2026-12-15)

A Claude `security-reviewer` re-reviewed the fix round (`f15a62f6..59a1f36e`). It found no High and no Medium.
M1, M2, L1, L2, L3 and I1 of the first review are closed, and M3 is closed as documentation. It found four Low and
five Info, decided below.

**Code**

- **G1. `containsContact()` fails closed.**
  - When `mask()` cannot read the text, it returns an empty text with no placeholders. Input that is not empty is
    then treated as containing a contact.
  - Test: a phone in a text, with `pcre.backtrack_limit` forced low.
  - (L-1)
- **G2. No digits through unchecked fields.**
  - A district code with a run of 7 or more digits is invalid.
  - `now` and `seen_at` are re-formatted as `DATE_ATOM`. They are no longer served as received, so a long fraction
    or any other padding is dropped.
  - Tests for both.
  - (L-2)
- **G3. The 2 MiB cap also holds on the cURL handler**, where `stream` is ignored (for example with
  `allow_url_fopen` off):
  - an `on_headers` check of `Content-Length`;
  - a `progress` callback that aborts above the cap.

  Test: the callbacks themselves, without a socket.
  (L-3)
- **G4. One deadline for the whole fetch.**
  - Both attempts share 2 × (timeout + connect timeout).
  - Each attempt's `timeout` and `read_timeout` are at most the time left.
  - The refresh lock of `refreshSeconds()` still exceeds that budget by 5 s.
  - Test: a second attempt gets only the time left.
  - (L-4)
- **G5. `upgrade()` is removed.**
  - A cached entry without `projected` is treated as absent: it is never served and never upgraded. The raw format
    never left this branch.
  - (I-1)
- **G6. The https boot guard runs in every environment except `local` and `testing`.** (I-2)
- **G7. Answers trust the stored projection.**
  - Only `project()` writes it, so answers no longer repeat the contact scan and text cleaning.
  - The shape is still checked, which is cheap.
  - The tests that send contact data through a fetch still prove the drop.
  - (I-5)
- **G8. A PostgreSQL test of the takedown query** goes in `tests/Pgsql/Landing/LandingTakedownTest.php`:
  - a number's own mark;
  - its own `gone_at`;
  - its survivor's mark;
  - its survivor's `gone_at`;
  - a listing that is not withdrawn.

**Accepted as built**

- **I-3.** A contract error, an oversized body included, counts as an answered call for the breaker (F1). A `5xx`
  with a body over 2 MiB therefore becomes a contract error, not a breaker failure. Accepted.
- **No real-socket test of `readBody` in the suite.** The reviewer ran one by hand against the stream handler:
  - a declared 50 MB body was refused before reading;
  - an endless body was refused at 2 MiB + 1 byte with flat memory;
  - a drip answered `503` after 24 s;
  - a stall answered `503` after 20 s.

  G4 shortens the drip case.

**Documentation (lead)**

- **G9. Photo proxy, follow-ups to I-4:**
  - `405` and `501` added to the `error_page` list;
  - a note to repeat the server's `Strict-Transport-Security` header in the location, because a location-level
    `add_header` drops the server-level ones;
  - the single `Content-Type` was confirmed with a local run ("As built").


## Handoff

### Build (Codex)

1. Read WP-13's landing contract, WP-10's source resolution and WP-41's client, breaker and fixture patterns. The lead decisions govern the path, nullable field, default and test differences.
2. Added the six synthetic files in `backend/resources/fixtures/legacy/landing/` and documented their source in `backend/resources/fixtures/legacy/README.md`.
3. Added both translators, shared format and privacy rules, and unit tests. The nullable pin tests require the DTO change in step 6.
4. Added the unauthenticated file fetcher, separate breaker keys, conditional requests and the fake landing origin.
5. Bound the legacy driver behind the existing features and added raw-file validation, refresh locking, cooldown, last-good handling, locale lookup and the batched takedown filter with source tests.
6. Added the conditional refresh command and its schedule and tests. Extended Telescope filtering for the landing origin and raw cache namespace.
7. Made the pin total floor count nullable, retained the explicit resource key and updated one rent stub pin and its contract test.
8. Added HTTP validators, conditional 304s, no-store errors, Scramble response annotations and header/throttle/takedown regressions.
9. Added the golden and driver-parity contract tests, local switch/reset coverage in SQLite, and the L20 updates to the command and contract suites.

#### Lead decisions

Paths in this table are relative to `backend/`.

| Decision | Status | Implementation | Test |
| --- | --- | --- | --- |
| L1 | done | `app/Services/Sources/Contracts/LandingSource.php:17`, `config/sources.php:45`, `routes/api.php:74` | `LandingDriversContractTest` validates both drivers on all three reads. |
| L2 | done for PHP and stub, not done for generated artifacts | `app/Services/Sources/Data/LandingPin.php:22`, `app/Http/Resources/Api/V1/LandingPinResource.php:37`, `resources/fixtures/v1/landing/pins.rent.json:115` | `LandingContractTest` keeps both floor fields explicit and nullable, `LandingPinsTranslatorTest` keeps null totals, and `LandingDriversContractTest` checks the inferred nullable type. |
| L3 | done | `app/Services/Sources/Legacy/Translators/LandingLiveTranslator.php:122`, `app/Services/Sources/Legacy/Translators/LandingPinsTranslator.php:65` | `LandingLiveTranslatorTest` fills empty showcase deals and `LandingDriversContractTest` verifies the shared shape. |
| L4 | done | `app/Services/Sources/Legacy/LegacyBreaker.php:36`, `app/Providers/SourceServiceProvider.php:43` | `LegacyLandingFilesTest` keeps the two breakers isolated in both directions. |
| L5 | done | `app/Services/Sources/Legacy/LegacyLandingFiles.php:52` | `LegacyLandingFilesTest` covers the missing auth header, timeout, both validators, cold 304 and retry cases. |
| L6 | done | `app/Services/Sources/Legacy/LegacyFakeServer.php:88`, `resources/fixtures/legacy/README.md:61` | `LegacyLandingFilesTest` serves the three paths on the default and configured fake origins. |
| L7 | done | `app/Providers/TelescopeServiceProvider.php:74` | `LegacyTelescopeTest` drops outgoing landing calls and raw Redis entries. |
| L8 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:86` | `LegacyLandingSourceTest` checks raw metadata, first fetch failure, cooldown and retention after invalid HTML or JSON shape. |
| L9 | done | `app/Services/Sources/Legacy/LegacyLandingFiles.php:41`, `app/Services/Sources/Legacy/LegacyLandingSource.php:171` | `LegacyLandingSourceTest` covers the fresh copy, concurrent refresh, cold lock, expiry and hourly warning. |
| L10 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:199` | `LegacyLandingSourceTest` covers Last-Modified, the fetch-time fallback and a stable generated date after 304. |
| L11 | done | `app/Console/Commands/Sources/RefreshLanding.php:17`, `routes/console.php:12` | `RefreshLandingTest` covers scheduling, the unconfigured origin, fake refresh, validators and exit status. |
| L12 | done | `app/Services/Sources/Legacy/Translators/LandingTranslation.php:44` | Both translator tests cover unknown and supported tones. |
| L13 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:212`, `app/Services/Sources/Legacy/Translators/LandingTranslation.php:23` | `LegacyLandingSourceTest` covers ru, uz, en, unknown codes and unavailable reference data. |
| L14 | done | `app/Services/Sources/Legacy/Translators/LandingTranslation.php:33`, `app/Services/Parsing/PiiMasker.php:93` | `LandingLiveTranslatorTest` keeps realistic timestamps and prices, and `LandingPinsTranslatorTest` drops phone-like text with one safe warning. |
| L15 | done | `app/Services/Sources/Legacy/Translators/LandingTranslation.php:84` | `LegacyLandingSourceTest` fails closed and logs a missing bot username. `LandingDriversContractTest` excludes the synthetic legacy bot. |
| L16 | done | `app/Services/Sources/Legacy/Translators/LandingPinsTranslator.php:116` | `LandingPinsTranslatorTest` checks photo rewriting, invalid paths and the empty prefix. |
| L17 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:238` | `LegacyLandingSourceTest` filters both withdrawal states with one query per answer. |
| L18 | done | `app/Http/Controllers/Api/V1/Landing/LandingResponse.php:12`, `app/Http/ApiExceptionRenderer.php:45`, `app/Http/Controllers/Api/V1/Landing/LandingLiveController.php:18`, `app/Http/Controllers/Api/V1/Landing/LandingPinsController.php:18`, `app/Providers/AppServiceProvider.php:173` | `LandingHeadersTest` covers an old ETag and date after takedown, weak comparison, no-store, 422 and 429. `LandingDriversContractTest` checks the inferred response schemas. |
| L19 | done for implementation, not done for the lead's shared-file PR, rollout and defaults PR | `config/sources.php:64` keeps both defaults on stub. | `SourceCommandsTest` shows both bound drivers and `LandingDriversContractTest` switches and resets the live feature in isolated SQLite. |
| L20 | done | `tests/Feature/Api/V1/Landing/LandingContractTest.php:77` and the existing-test edits below. | `LandingContractTest`, `SourceCommandsTest`, `OpenApiConformanceTest`, `SourceHonestyTest`, `LegacyTelescopeTest`. |

#### Added files

- `app/Services/Sources/Legacy/{LegacyLandingFiles,LegacyLandingSource}.php`
- `app/Services/Sources/Legacy/Translators/{LandingLiveTranslator,LandingPinsTranslator,LandingTranslation}.php`
- `app/Console/Commands/Sources/RefreshLanding.php`, `app/Http/Controllers/Api/V1/Landing/LandingResponse.php`
- `resources/fixtures/legacy/landing/{live,live.missing_key,pins-rent,pins-rent.phone,pins-rent.point_medians,pins-sale}.json`
- `tests/Unit/Sources/Legacy/{LandingLiveTranslatorTest,LandingPinsTranslatorTest}.php`
- `tests/Feature/Sources/Legacy/{LegacyLandingFilesTest,LegacyLandingSourceTest,LandingGoldenContractTest,RefreshLandingTest}.php`
- `tests/Feature/Api/V1/Landing/{LandingDriversContractTest,LandingHeadersTest}.php`

#### Changed files

- `app/Services/Sources/Legacy/{LegacyBreaker,LegacyFakeServer}.php`, `app/Services/Parsing/PiiMasker.php`
- `app/Services/Sources/Data/LandingPin.php`, `app/Http/Resources/Api/V1/LandingPinResource.php`
- `app/Http/Controllers/Api/V1/Landing/{LandingLiveController,LandingPinsController}.php`, `app/Http/ApiExceptionRenderer.php`
- `app/Providers/{SourceServiceProvider,TelescopeServiceProvider,AppServiceProvider}.php`
- `config/{legacy,sources}.php`, `routes/console.php`
- `resources/fixtures/legacy/README.md`, `resources/fixtures/v1/landing/pins.rent.json`
- The L20 files below and this handoff.

#### Existing test updates under L20

| File | Reason |
| --- | --- |
| `tests/Feature/Api/V1/Landing/LandingContractTest.php:56` | Exercise the nullable stub floor count and explicitly unbind legacy in the unbound-driver test. |
| `tests/Feature/Sources/SourceCommandsTest.php:123` | Expect both drivers with stub as the default. |
| `tests/Support/ContractSamples.php:107` | Supply the landing fake origin and sample sale separately. |
| `tests/Feature/Contract/OpenApiConformanceTest.php:91` | Exercise the 503 envelope before landing is switched on. The shared driver loop now exercises both pin deals. |
| `tests/Feature/Contract/SourceHonestyTest.php:100` | Keep the pre-switch 503 and verify the legacy answer after the rule is stored. |
| `tests/Feature/Sources/Legacy/LegacyTelescopeTest.php:35` | Verify that Telescope filters the configured landing host and raw cache writes. |

#### Departures and remaining verification

- The PHP-side Scramble test infers the landing schema in memory. The lead owns the checked-in OpenAPI and types
  regeneration, the environment template and docs change, and the staging and production rollout. The two committed
  OpenAPI conformance samples will continue to report integer-versus-null drift until regeneration.
- Scramble needs an explicit 503 response attribute alongside `@throws SourceUnavailable`. The landing operation
  transformer strips the default content schema that Scramble adds to the 304 attribute.
- Generated `backend/AGENTS.md` and agent skills were absent in this checkout. The build followed the backend
  conventions in `CLAUDE.md` and the Scramble skill shipped with the installed dependency.
- This package handoff is the session record for the delegate. The broader save-session changes and git commands fall
  outside the delegated scope.

#### Checks

Commands ran from `backend/` using SQLite, an ephemeral `APP_KEY` and scratch storage. Absolute worktree paths in the output are shown relative to the repository.

`php artisan test --compact tests/Feature/Api/V1/Landing tests/Feature/Sources tests/Unit/Sources tests/Feature/Contract` → exit 1

```text
{"tool":"pest","result":"failed","tests":1375,"passed":1373,"assertions":12458,"duration_ms":14195,"failed":2,"failures":[{"test":"P\\Tests\\Feature\\Contract\\OpenApiConformanceTest::__pest_evaluable_it_answers_each_flagged_method_on_every_bound_driver_as_the_contract_says with data set \"dataset \"GET /landing/pins\"\"","file":"backend/tests/Feature/Contract/OpenApiConformanceTest.php","line":29,"message":"GET /landing/pins on stub\nFailed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n-Array &0 []\n+Array &0 [\n+    0 => '$.data.pins[5].floors_total: is null, expected integer',\n+]"},{"test":"P\\Tests\\Feature\\Contract\\OpenApiConformanceTest::__pest_evaluable_it_answers_each_flagged_method_on_every_bound_driver_as_the_contract_says with data set \"dataset \"GET /landing/pins, sale\"\"","file":"backend/tests/Feature/Contract/OpenApiConformanceTest.php","line":29,"message":"GET /landing/pins on legacy\nFailed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n-Array &0 []\n+Array &0 [\n+    0 => '$.data.pins[1].floors_total: is null, expected integer',\n+]"}]}
```

`php artisan test --compact --exclude-group=pgsql` → exit 2

```text
{"tool":"pest","result":"failed","tests":10128,"passed":10090,"assertions":140214,"duration_ms":143462,"failed":2,"failures":[{"test":"P\\Tests\\Feature\\Contract\\OpenApiConformanceTest::__pest_evaluable_it_answers_each_flagged_method_on_every_bound_driver_as_the_contract_says with data set \"dataset \"GET /landing/pins\"\"","file":"backend/tests/Feature/Contract/OpenApiConformanceTest.php","line":29,"message":"GET /landing/pins on stub\nFailed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n-Array &0 []\n+Array &0 [\n+    0 => '$.data.pins[5].floors_total: is null, expected integer',\n+]"},{"test":"P\\Tests\\Feature\\Contract\\OpenApiConformanceTest::__pest_evaluable_it_answers_each_flagged_method_on_every_bound_driver_as_the_contract_says with data set \"dataset \"GET /landing/pins, sale\"\"","file":"backend/tests/Feature/Contract/OpenApiConformanceTest.php","line":29,"message":"GET /landing/pins on legacy\nFailed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n-Array &0 []\n+Array &0 [\n+    0 => '$.data.pins[1].floors_total: is null, expected integer',\n+]"}],"errors":4,"error_details":[{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_serves_a_private_original_through_its_signed_temporary_url_only","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_refuses_a_tampered_or_expired_signature","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_never_writes_private_files_to_the_public_disk","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Telegram\\StickerRegistryTest::__pest_evaluable_it_uploads_a_file_sticker_once__then_sends_its_cached_file__id","file":"backend/vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/HandleExceptions.php","line":262,"message":"file_put_contents(): Failed to open stream: Operation not permitted","trace":["backend/vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/HandleExceptions.php:262","backend/tests/Feature/Telegram/StickerRegistryTest.php:64"]}],"skipped":32,"raw":["91/91 handlers, 76/76 buttons, 88/88 texts","BOT-009 \u2014 The avatar is set in BotFather and checked during the Telegram pass.","BOT-091 \u2014 The realtor waitlist notification is deferred to a later broadcast.","TXT-BOT-002 \u2014 The description picture is set in BotFather and checked during the Telegram pass.","TXT-BOT-088 \u2014 The team supplies the content for each service-news broadcast."]}
```

`vendor/bin/phpstan analyse --memory-limit=2G` → exit 1

```text
{"tool":"phpstan","raw":["Note: Using configuration file backend/phpstan.neon.","In TcpServer.php line 167:","Failed to listen on \"tcp://127.0.0.1:0\": Operation not permitted (EPERM)","analyse [-c|--configuration CONFIGURATION] [-l|--level LEVEL] [--no-progress] [--debug] [-a|--autoload-file AUTOLOAD-FILE] [--error-format ERROR-FORMAT] [-b|--generate-baseline [GENERATE-BASELINE]] [--allow-empty-baseline] [--memory-limit MEMORY-LIMIT] [--xdebug] [--tmp-file TMP-FILE] [--instead-of INSTEAD-OF] [--fix] [--fix-ignored] [--fix-round] [--fixed-files FIXED-FILES] [--watch] [--pro] [--fail-without-result-cache] [--] [<paths>..]"]}
```

`vendor/bin/phpstan analyse --memory-limit=2G -c "$WP60_CHECK_DIR/wp60-phpstan.neon" --debug` → exit 0

```text
{"tool":"phpstan","result":"passed","errors":0}
```

`vendor/bin/pint --test` → exit 0

```text
{"tool":"pint","result":"passed"}
```

`php artisan test --compact tests/Feature/Api/V1/Landing tests/Feature/Sources/Legacy/LegacyLandingFilesTest.php tests/Feature/Sources/Legacy/LegacyLandingSourceTest.php tests/Feature/Sources/Legacy/RefreshLandingTest.php tests/Feature/Sources/Legacy/LandingGoldenContractTest.php tests/Unit/Sources/Legacy/LandingLiveTranslatorTest.php tests/Unit/Sources/Legacy/LandingPinsTranslatorTest.php` → exit 0

```text
{"tool":"pest","result":"passed","tests":70,"passed":70,"assertions":384,"duration_ms":1458}
```

`NODE_DISABLE_COMPILE_CACHE=1 node_modules/.bin/vp fmt --check resources/fixtures/legacy/landing/*.json resources/fixtures/v1/landing/pins.rent.json` → exit 0

```text
Checking formatting...

All matched files use the correct format.
Finished in 239ms on 7 files using 10 threads.
```

The two conformance failures both come from the checked-in schema's integer-only `floors_total`. The four storage
errors are three cases in `PrivateMediaAccessTest` and one in `StickerRegistryTest`, whose paths are hard-coded under
the sandbox-denied `backend/storage`. The in-process PHPStan run used the repository config via a scratch config.

- `make ci-backend` — not run. Its OpenAPI step writes the deferred generated artifact and calls git.
- `make ci-frontend`, `composer openapi:export`, `pnpm types:generate` — not run. The lead owns regeneration and the frontend gate.
- PostgreSQL, Redis and live-origin checks — not run. Those services are outside the sandbox.
- `vendor/bin/pint --dirty --format agent` — not run because it uses git. Explicit-file Pint ran after the PHP edits.

### Fix round (Codex)

Paths are relative to `backend/` unless otherwise indicated.

| Decision | Status | Implementation and test |
| --- | --- | --- |
| F1 | done | `app/Services/Sources/Legacy/LegacyLandingFiles.php:176`, `app/Services/Sources/Legacy/Translators/LandingTranslation.php:51`. `LegacyLandingFilesTest` rejects an oversized stream; the translator cap datasets cover pins, latest, both showcase deals and medians. Tests failed before the caps and passed afterward. |
| F2 | done | `app/Services/Sources/Legacy/Translators/LandingLiveTranslator.php:177`. `LandingLiveTranslatorTest` checks unusable deals and canonical merging in first occurrence order. The old implementation threw or returned duplicates. The showcase has no name field in either shape. |
| F3 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:147`, `app/Services/Sources/Legacy/Translators/LandingLiveTranslator.php:68`, `app/Services/Sources/Legacy/Translators/LandingPinsTranslator.php:68`. `LegacyLandingSourceTest` compares raw and projected translations across live, rent, sale and phone fixtures, including localized names, and inspects the cached body. All four cases failed before projection and passed after it. |
| F4 | done | `app/Services/Parsing/PiiMasker.php:93`, `app/Services/Sources/Legacy/Translators/LandingTranslation.php:81`. The latest contacts, multilingual points and names, limits, empty point, and fetch-only count tests run in the landing translators and source suites. All six sample addresses were retained. The old code failed 11 of the 14 cases. |
| F5 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:49`. `LegacyLandingSourceTest` stores eight rows, serves six, then backfills the seventh on withdrawal. The pre-fix test lost the slot. |
| F6 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:280`. `LegacyLandingSourceTest` checks both withdrawn survivor states, a visible alias and one query per answer. The pre-fix test exposed both aliases. `LandingHeadersTest` exercises a direct gone reference on each HTTP endpoint. |
| F7 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:106`. `RefreshLandingTest` proves the command retries during request cooldown and clears it after recovery. The old command exited 1 on the second invocation. |
| F8 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:213`. `LegacyLandingSourceTest` now checks the warning on the existing busy-lock path and covers the hourly cadence on a failed fetch. The existing fallback already logs both cases. |
| F9 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:130` logs contract context. `app/Services/Sources/Legacy/LegacyBreaker.php:106` and `:148` add the prefix. The landing file/source log tests failed without the context. The existing `LegacyBreakerTest` passed unchanged. |
| F10 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:241` and `tests/Feature/Api/V1/Landing/LandingHeadersTest.php:21` use the literal HTTP date format. PHP 8.6 emitted the deprecation for the constant in a direct CLI probe. The existing non-landing legacy client's Retry-After code and test were kept outside this round. |
| F11 | done | `app/Providers/SourceServiceProvider.php:95`. `LegacyLandingFilesTest` exercises the provider boot guard in staging and production, including malformed origins and HTTPS acceptance without DNS resolution. All six refusal cases failed before the guard. The existing boot-guard suites passed unchanged. |
| F12 | done | `../docs/migration/wave-1/WP-60-landing-data.md:336`. Documentation checks verify the regex can win over the fallback, WebP and CSP headers, and exhaustive 3xx–5xx interception. The old prefix failed the regex-selection assertion. |
| F13 | done | `tests/Unit/Sources/Legacy/LandingPinsTranslatorTest.php:118` adds both `y` bounds. `tests/Unit/Sources/Legacy/LandingLiveTranslatorTest.php:140` adds null district and refresh-lock duration. `tests/Feature/Sources/Legacy/LegacyLandingSourceTest.php:337` adds the Last-Modified 304 and oversize last-good tests. `tests/Feature/Api/V1/Landing/LandingHeadersTest.php:33` uses the legacy driver for the language ETag. The remaining cases are covered in their decision rows. See the mutation results below. |
| F14 | done | `tests/Feature/Api/V1/Landing/LandingDriversContractTest.php:68` runs the masker over every HTTP response string from the phone and contact fixtures and matches only the exact public URLs and timestamps. `tests/Feature/Sources/Legacy/LegacyLandingSourceTest.php:216` checks the ignored keys in cache. |
| F15 | done | `app/Services/Sources/Legacy/Translators/LandingPinsTranslator.php:49` preserves legacy owner and price labels with WP-13's nullable types. `LandingPinsTranslatorTest` and `LandingLiveTranslatorTest` verify the supplied labels. Neutral wording and visibility belong to WP-61. |

#### Files changed

- `app/Services/Sources/Legacy/{LegacyLandingFiles,LegacyLandingSource,LegacyBreaker}.php`
- `app/Services/Sources/Legacy/Translators/{LandingLiveTranslator,LandingPinsTranslator,LandingTranslation}.php`
- `app/Services/Parsing/PiiMasker.php`, `app/Providers/SourceServiceProvider.php`
- `tests/Feature/Sources/Legacy/{LegacyLandingFilesTest,LegacyLandingSourceTest,RefreshLandingTest}.php`
- `tests/Feature/Api/V1/Landing/{LandingDriversContractTest,LandingHeadersTest}.php`
- `tests/Unit/Sources/Legacy/{LandingLiveTranslatorTest,LandingPinsTranslatorTest}.php`
- This specification's photo proxy and handoff.

#### Departures and operational details

- All six realistic address strings passed the existing masker rules. The showcase stores code-to-count maps and has
  no name field to carry through a merge.
- The cache entry carries a projected marker. When the driver encounters a build-era raw entry, it rewrites it under
  the refresh lock with its remaining TTL and original validators. A forced refresh clears the request cooldown on
  recovery. The fetcher requests identity encoding so the declared and streamed byte counts refer to the same body.
- The existing non-landing legacy client's HTTP-date code and tests are outside this fix round. The landing
  contract checks run against the checked-in schema. The package handoff serves as the delegated session record.
- Live-origin, PostgreSQL, Redis and deployed nginx verification remain with the lead and production track.

#### Regression verification

Temporarily removed one behavior at a time and ran its named test via `php artisan test --compact <file> --filter <test>`
with SQLite, scratch storage and an ephemeral application key. Each source file was restored after its run.

| Decisions | Behaviors removed | Result |
| --- | --- | --- |
| F1 | Declared-byte cap, streamed-byte cap, pin cap, median cap, latest cap, showcase cap | 6/6 caught. The byte-cap cases exercised HTTP 200 and 500. |
| F2 | Accept an unusable deal, add duplicate canonical counts | 2/2 caught. Three unusable cases threw after the fallback was removed. |
| F3 and F14 | Write the raw body, retain each of `since`, `total`, `owners` or `dots`, and bypass pruning for the HTTP fixture scan | 6/6 caught. Both HTTP fixtures failed with leaked strings. |
| F4 | Drop contacts in latest, remove controls, enforce each length cap, null an empty point, emit the contact warning | 6/6 caught. |
| F5–F8 | Slice after withdrawal, hide direct gone rows, hide each survivor state, bypass each cooldown check for the command, warn on a held lock | 7/7 caught. |
| F9 and F11 | Log contract context, label each breaker transition, enforce HTTPS at boot | 4/4 caught. |
| F13 | Each `y` bound, retain a null-code latest row, keep the Last-Modified date on 304, vary the legacy ETag, compute lock duration | 6/6 caught. |

```text
37/37 mutations caught
```

#### Checks

Commands ran from `backend/` with SQLite, an ephemeral `APP_KEY` and scratch storage. Worktree paths
in tool output are shown relative to the repository. The PHPStan fallback includes the repository NEON
and uses a temporary cache directory.

`php artisan test --compact tests/Feature/Api/V1/Landing tests/Feature/Sources tests/Unit/Sources tests/Feature/Contract tests/Unit/Parsing tests/Feature/Parsing` → exit 0

```text
{"tool":"pest","result":"passed","tests":1564,"passed":1564,"assertions":13303,"duration_ms":17245}
```

`php artisan test --compact --exclude-group=pgsql` → exit 2

```text
{"tool":"pest","result":"failed","tests":10188,"passed":10152,"assertions":140575,"duration_ms":146439,"errors":4,"error_details":[{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_serves_a_private_original_through_its_signed_temporary_url_only","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_refuses_a_tampered_or_expired_signature","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_never_writes_private_files_to_the_public_disk","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Telegram\\StickerRegistryTest::__pest_evaluable_it_uploads_a_file_sticker_once__then_sends_its_cached_file__id","file":"backend/vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/HandleExceptions.php","line":262,"message":"file_put_contents(): Failed to open stream: Operation not permitted","trace":["backend/vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/HandleExceptions.php:262","backend/tests/Feature/Telegram/StickerRegistryTest.php:64"]}],"skipped":32,"raw":["91/91 handlers, 76/76 buttons, 88/88 texts","BOT-009 \u2014 The avatar is set in BotFather and checked during the Telegram pass.","BOT-091 \u2014 The realtor waitlist notification is deferred to a later broadcast.","TXT-BOT-002 \u2014 The description picture is set in BotFather and checked during the Telegram pass.","TXT-BOT-088 \u2014 The team supplies the content for each service-news broadcast."]}
```

`vendor/bin/phpstan analyse --memory-limit=2G` → exit 1

```text
{"tool":"phpstan","raw":["Note: Using configuration file backend/phpstan.neon.","In TcpServer.php line 167:","Failed to listen on \"tcp://127.0.0.1:0\": Operation not permitted (EPERM)","analyse [-c|--configuration CONFIGURATION] [-l|--level LEVEL] [--no-progress] [--debug] [-a|--autoload-file AUTOLOAD-FILE] [--error-format ERROR-FORMAT] [-b|--generate-baseline [GENERATE-BASELINE]] [--allow-empty-baseline] [--memory-limit MEMORY-LIMIT] [--xdebug] [--tmp-file TMP-FILE] [--instead-of INSTEAD-OF] [--fix] [--fix-ignored] [--fix-round] [--fixed-files FIXED-FILES] [--watch] [--pro] [--fail-without-result-cache] [--] [<paths>..]"]}
```

`vendor/bin/phpstan analyse --memory-limit=2G -c "$WP60_CHECK_DIR/wp60-phpstan.neon" --debug` → exit 0

```text
{"tool":"phpstan","result":"passed","errors":0}
```

`vendor/bin/pint --test` → exit 0

```text
{"tool":"pint","result":"passed"}
```

The full SQLite suite reported four sandbox storage errors. Three `PrivateMediaAccessTest` cases could not
create `backend/storage/framework/testing/private-disk`. The file-upload case in `StickerRegistryTest`
could not write under `backend/storage`.

Photo proxy documentation assertions → exit 0

```text
F12 documentation assertions passed.
```

`nginx -t -p "$WP60_NGINX_DIR/" -e stderr -c "$WP60_NGINX_DIR/nginx.conf"` on the scratch configuration → exit 1

```text
2026/12/14 19:34:26 [alert] 27009#0: sysctlbyname(net.inet.tcp.sendspace) failed (1: Operation not permitted)
```

- `make ci-backend` — not run. The OpenAPI gate writes the generated contract and uses git.
- `vendor/bin/pint --dirty --format agent` — not run because dirty-file selection uses git. Explicit-file Pint ran after the edits.
- PostgreSQL, Redis, live origin and deployed photo proxy checks — not run. They require services or access outside this sandbox.

### Re-review round (Codex)

Paths are relative to `backend/` unless otherwise indicated.

| Decision | Status | Implementation and test |
| --- | --- | --- |
| G1 | done | `app/Services/Parsing/PiiMasker.php:93`. `tests/Unit/Sources/Legacy/LandingPinsTranslatorTest.php:21`, `treats an unreadable nonempty string as contact data`, failed before the fix and passed afterward. The test verifies that low PCRE limits produce empty text and no placeholders, then restores the limit. |
| G2 | done | `app/Services/Sources/Legacy/Translators/LandingTranslation.php:33` and `:40`. All three new tests in `tests/Unit/Sources/Legacy/LandingLiveTranslatorTest.php:39` failed before the fix and passed afterward. They are `formats now as DATE_ATOM without the upstream fraction`, `formats seen_at as DATE_ATOM without the upstream fraction`, and `drops district codes with a run of seven or more digits`. |
| G3 | done | `app/Services/Sources/Legacy/LegacyLandingFiles.php:196`. `tests/Feature/Sources/Legacy/LegacyLandingFilesTest.php:203`, `rejects oversized landing bodies from the transport callbacks`, exercises each callback at and above the cap for HTTP 200 and 500 and simulates Guzzle wrapping the rejection. Four cases failed before the fix and passed afterward. Both fake paths passed the same suite. |
| G4 | done | `app/Services/Sources/Legacy/LegacyLandingFiles.php:52` and `:159`. `tests/Feature/Sources/Legacy/LegacyLandingFilesTest.php:88`, `gives the second landing attempt only the remaining fetch budget`, observed the old full timeout on the retry. `bounds the transport buffer while the handler enforces the timeout` covers the capped sink. Both passed after the fix. |
| G5 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:158`. `tests/Feature/Sources/Legacy/LegacyLandingSourceTest.php:369`, `ignores a warm raw cache entry and uses an unconditional fetch`, caught the old upgrade with both a successful and a failing upstream. The new path stores a projection after success and answers HTTP 503 after failure. Both tests passed after the change. |
| G6 | done | `app/Providers/SourceServiceProvider.php:95`. `tests/Feature/Sources/Legacy/LegacyLandingFilesTest.php:261`, `refuses to boot with a non-HTTPS landing origin in protected environments`, failed for all three new `preview` cases before the fix. All 14 boot cases passed afterward, including the `local` and `testing` exceptions. |
| G7 | done | `app/Services/Sources/Legacy/LegacyLandingSource.php:48` and `:70`, `app/Services/Sources/Legacy/Translators/LandingTranslation.php:92`. `tests/Feature/Sources/Legacy/LegacyLandingSourceTest.php:398`, `answers from a stored projection without scanning its text again`, forces rescanning the stored string to fail closed. Both cases failed before the change and passed afterward. `still validates the row shape of a stored projection` covers rejected row types on both paths. The fetch-only contact tests passed. |
| G8 | done | `tests/Pgsql/Landing/LandingTakedownTest.php:8`, `filters direct and survivor takedowns from both landing answers on PostgreSQL`. The PostgreSQL run is pending. |

#### Files changed

- `app/Services/Parsing/PiiMasker.php`, `app/Providers/SourceServiceProvider.php`
- `app/Services/Sources/Legacy/{LegacyLandingFiles,LegacyLandingSource}.php`
- `app/Services/Sources/Legacy/Translators/{LandingTranslation,LandingLiveTranslator,LandingPinsTranslator}.php`
- `tests/Feature/Sources/Legacy/{LegacyLandingFilesTest,LegacyLandingSourceTest}.php`
- `tests/Unit/Sources/Legacy/{LandingLiveTranslatorTest,LandingPinsTranslatorTest}.php`
- `tests/Pgsql/Landing/LandingTakedownTest.php` and this handoff.

#### Departures and regression checks

- G4 gives the real handler a capped sink so the handler can enforce its request timeout while reading the body. The
  sink is installed below Laravel's fake handler, which preserves the streamed-body tests and the fixture server.
- G7 uses a failure probe because the masker is static and final. At a low PCRE limit the probe confirms that
  `containsContact()` rejects the fixture address. Both cached rows still appear with that address. Raw translations
  and fetches still scan and clean their text. The read path still checks the row shape and canonicalizes timestamps
  from projections written before G2.
- The PostgreSQL test uses the suite's inherited `Tests\PgsqlTestCase` and `pgsql` group. It was linted locally. The
  existing SQLite tests caught each removal from the same production query, and the PostgreSQL run remains with the lead.

For G1–G7 the table records failures against the old behavior. These additional checks temporarily disabled one
behavior at a time, used `php artisan test --compact <file> --filter <test>`, and restored the source after each run.

```text
G3 on_headers: exit 1, 2/4 tests failed
G3 progress: exit 1, 2/4 tests failed
G4 sink: exit 1, 1/1 tests failed
G7 live row shape: exit 1, 1/2 tests failed
G7 pin row shape: exit 1, 1/2 tests failed
G8 own mark: exit 1, 1/1 tests failed
G8 own gone_at: exit 1, 1/1 tests failed
G8 survivor mark: exit 1, 1/1 tests failed
G8 survivor gone_at: exit 1, 1/1 tests failed
```

#### Checks

Commands ran from `backend/` with an ephemeral `APP_KEY`, SQLite and scratch storage. Worktree paths in tool output
are shown relative to the repository.

`php artisan test --compact tests/Feature/Api/V1/Landing tests/Feature/Sources tests/Unit/Sources tests/Feature/Contract tests/Unit/Parsing` → exit 0

```text
{"tool":"pest","result":"passed","tests":1498,"passed":1498,"assertions":12928,"duration_ms":21227}
```

`php artisan test --compact --exclude-group=pgsql` → exit 2

```text
{"tool":"pest","result":"failed","tests":10207,"passed":10171,"assertions":140639,"duration_ms":154670,"errors":4,"error_details":[{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_serves_a_private_original_through_its_signed_temporary_url_only","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_refuses_a_tampered_or_expired_signature","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Media\\PrivateMediaAccessTest::__pest_evaluable_it_never_writes_private_files_to_the_public_disk","file":"backend/vendor/league/flysystem/src/UnableToCreateDirectory.php","line":18,"message":"Unable to create a directory at backend/tests/Feature/Media/../../../storage/framework/testing/private-disk. mkdir(): Operation not permitted","trace":["backend/vendor/league/flysystem/src/UnableToCreateDirectory.php:18","backend/app/Services/Media/HashedUploader.php:90","backend/app/Services/Media/HashedUploader.php:78","backend/app/Services/Media/HashedUploader.php:38","backend/tests/Feature/Media/PrivateMediaAccessTest.php:29"]},{"test":"P\\Tests\\Feature\\Telegram\\StickerRegistryTest::__pest_evaluable_it_uploads_a_file_sticker_once__then_sends_its_cached_file__id","file":"backend/vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/HandleExceptions.php","line":262,"message":"file_put_contents(): Failed to open stream: Operation not permitted","trace":["backend/vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/HandleExceptions.php:262","backend/tests/Feature/Telegram/StickerRegistryTest.php:64"]}],"skipped":32,"raw":["91/91 handlers, 76/76 buttons, 88/88 texts","BOT-009 \u2014 The avatar is set in BotFather and checked during the Telegram pass.","BOT-091 \u2014 The realtor waitlist notification is deferred to a later broadcast.","TXT-BOT-002 \u2014 The description picture is set in BotFather and checked during the Telegram pass.","TXT-BOT-088 \u2014 The team supplies the content for each service-news broadcast."]}
```

The four errors are sandbox-denied writes under `backend/storage` in three `PrivateMediaAccessTest` cases and one
`StickerRegistryTest` case. The suite reported zero assertion failures.

`vendor/bin/phpstan analyse --memory-limit=2G` → exit 1

```text
{"tool":"phpstan","raw":["Note: Using configuration file backend/phpstan.neon.","In TcpServer.php line 167:","Failed to listen on \"tcp://127.0.0.1:0\": Operation not permitted (EPERM)","analyse [-c|--configuration CONFIGURATION] [-l|--level LEVEL] [--no-progress] [--debug] [-a|--autoload-file AUTOLOAD-FILE] [--error-format ERROR-FORMAT] [-b|--generate-baseline [GENERATE-BASELINE]] [--allow-empty-baseline] [--memory-limit MEMORY-LIMIT] [--xdebug] [--tmp-file TMP-FILE] [--instead-of INSTEAD-OF] [--fix] [--fix-ignored] [--fix-round] [--fixed-files FIXED-FILES] [--watch] [--pro] [--fail-without-result-cache] [--] [<paths>..]"]}
```

`vendor/bin/phpstan analyse --memory-limit=2G -c "$WP60_CHECK_DIR/wp60-phpstan.neon" --debug` → exit 0

```text
{"tool":"phpstan","result":"passed","errors":0}
```

The in-process run used a scratch configuration that includes the repository NEON. Its first run reported
`notIdentical.alwaysFalse` on the callback error check. The rerun passed after the error was stored on a typed object.

`vendor/bin/pint --test` → exit 0

```text
{"tool":"pint","result":"passed"}
```

`php -l tests/Pgsql/Landing/LandingTakedownTest.php` → exit 0

```text
No syntax errors detected in tests/Pgsql/Landing/LandingTakedownTest.php
```

- PostgreSQL, Redis and real-socket tests — not run. The sandbox provides no PostgreSQL, Redis or network access.
- `make ci-backend` — not run. Its Composer gate exports OpenAPI and uses git.
- `vendor/bin/pint --dirty --format agent` — not run because it selects files via git. Explicit-file Pint passed after the PHP edits.

### As built (lead, 2026-12-15)

**How the package was made**

1. A Codex read-only check compared this specification with the code (2026-12-14).
2. The lead wrote decisions L1–L20 (`04948f1a`).
3. Codex built the package (`b66e2431`).
4. The lead regenerated the contract: `composer openapi:export` and `pnpm types:generate` (`03c77639`).
5. Two Claude reviews followed, one of the specification and one of security. Neither found anything High: the
   specification review had 2 Medium and 9 Low, the security review 3 Medium, 3 Low and 3 Info. They became fix
   round F1–F15 (`f15a62f6`).
6. Codex made the fix round (`59a1f36e`).

**Checks the lead ran on the final code `59a1f36e`**

- `php artisan test --compact --parallel`: 10 318 tests, 10 156 passed, 162 skipped, 0 failed.
- `make test-pgsql`: 130/130.
- The landing source, refresh and HTTP tests on PostgreSQL (`DB_CONNECTION=pgsql DB_DATABASE=homi_test`): 60/60.
  This covers the takedown query with its alias joins and union.
  - A probe test printed `current_database()` = `homi_test` under the same variables, so the Feature tests really ran
    on PostgreSQL.
  - A missing database name proves nothing here: `migrate` creates the database.
- Static checks:
  - `vendor/bin/phpstan analyse`: 0 errors;
  - `vendor/bin/pint --test`: passed;
  - `npm run check`: passed;
  - `composer openapi:check`: exit 0;
  - `make ci-frontend`: exit 0 (on `03c77639`; the fix round changed no contract).
- **Lead mutations: 46 of 47 caught, plus 1 equivalent.** The suites run were `tests/Feature/Api/V1/Landing`,
  `tests/Feature/Sources/Legacy`, `tests/Unit/Sources/Legacy`, `tests/Unit/Parsing`, `tests/Feature/Contract` and
  `SourceCommandsTest`, 1 320 tests per mutation. The mutations covered:
  - the weak ETag;
  - `If-Modified-Since` never giving `304`;
  - the ETag over the data;
  - `no-store` on `503`;
  - takedowns by mark, by `gone_at` and through an alias's survivor (both kinds);
  - six items after the takedown filter;
  - freshness, cooldown, the forced refresh and the hourly warning;
  - the contract-error log context;
  - the stored projection and `generated_at` from `Last-Modified`;
  - reference district names;
  - the body caps, with and without `Content-Length`;
  - the configured-origin rule;
  - the absence of the auth header;
  - the pin, latest and showcase caps and the showcase merge;
  - the pin range, the photo pattern and the tone allowlist;
  - both length caps, both contact checks, control characters, the phone-only regression of `containsContact()`
    and the missing bot username;
  - the breaker prefix and its log context;
  - the https boot guard;
  - in a second pass, after the final review:
    - F2's unusable `districts`;
    - the Telescope origin and key filters;
    - an upstream `304` with a stored copy and without one;
    - a `4xx` not being retried;
    - the medians cap.

  The one survivor removes the 24-hour limit in `lastGood()`. It is equivalent: the cache entry's own lifetime is
  the same 24 hours. With that lifetime also removed, the stale-copy test fails.

**Departures from the text above**

- The stored entry is a projection, not the raw file (F3, which supersedes L8).
- Codex rewrote the F12 nginx example:
  - a named capture;
  - `location /ls/`, because `^~` would stop nginx from checking the regex location;
  - `add_header Content-Type image/webp`, because `default_type` does not apply to proxied answers;
  - a `resolver` for the variable `proxy_pass`.
- **The lead's check of that example:**
  - `nginx -t` rejected Codex's `error_page` list of every code from 300 to 599, because `499` is not allowed.
  - The lead replaced it with the common codes, and added `proxy_hide_header Location` and `Refresh`, so an unlisted
    `3xx` cannot redirect.
  - The result passes `nginx -t`. It was also run on a local nginx against a local upstream:
    - `/ls/abc.webp` answers `200` with one `Content-Type: image/webp` and the sandbox CSP, although the upstream
      file is HTML;
    - a missing id, a `.txt` path, a `..` path, an encoded slash and `POST` all answer `404`.
  - The production track still checks it on the media host, with TLS to the real origin.
- Entries cached in the raw format by the build are upgraded to a projection on first read (`upgrade()`), or dropped
  when they cannot be projected.

**Left for others**

- **Production track**, on staging, then production:
  - set `LEGACY_LANDING_URL` and `LEGACY_LANDING_MEDIA_PUBLIC_URL` (#236);
  - add the `/ls/` photo proxy from "Photos";
  - deploy, then make sure `landing:refresh` runs on the scheduler;
  - switch with `php artisan sources:set source.landing.live legacy` and `source.landing.pins legacy` (with `--by`
    and `--reason`);
  - verify the answers.

  The defaults PR of step 12 follows that verification.
- **Production track, also:**
  - a `LEGACY_LANDING_URL` that is not `https` stops the whole application at boot on staging and production (F11);
  - suggested alerts:
    - `landing.legacy_contract_error`;
    - `landing.serving_stale` lasting more than 2 hours;
    - any `500` on `api.v1.landing.*`.
- **Product owner and legal, before the switch-on:** may a withdrawn listing's photo keep answering at
  `/ls/<id>.webp` while legacy keeps the file (L18)?
- **WP-61:** F15 (neutral wording, and a way to hide the owner and price labels).

### As built after the re-review round (lead, 2026-12-15)

This supersedes the check numbers of "As built (lead, 2026-12-15)" above.

**How this round went**

1. A Claude `security-reviewer` re-reviewed the fix round. It found no High and no Medium.
2. The lead decided G1–G9 (`1bff0714`), and Codex built G1–G8 (`0d0174e8`).
3. **Lead fix `33add016`:** Pest's `not->toContain(a, b, …)` passes when only one of the values is absent. A probe test
   showed it: `expect([1, 2])->not->toContain(1, 3)` passes. Nine such assertions in the landing tests, the new
   PostgreSQL test included, were split into one `not->toContain()` per value.

**Checks the lead ran on the final code `33add016`**

- `php artisan test --compact --parallel`: 10 338 tests, 10 175 passed, 163 skipped, 0 failed.
- `make test-pgsql`: 131/131, which now includes `tests/Pgsql/Landing/LandingTakedownTest.php`.
- Static checks:
  - `vendor/bin/phpstan analyse`: 0 errors;
  - `vendor/bin/pint --test`: passed;
  - `npm run check`: passed;
  - `composer openapi:check`: exit 0.

**Lead mutations, all re-run on the final code: 60 of 61 caught, plus 1 equivalent**

- 47 from the earlier passes. Two of them were re-targeted to the changed code:
  - storing the raw body instead of the projection;
  - a phone-only `containsContact()`.
- 10 for G1–G7:
  - failing open on unreadable text;
  - the digit-run code check;
  - timestamps re-formatted;
  - the sink cap, `on_headers` and `progress`;
  - the shared deadline;
  - raw entries served;
  - the environment guard;
  - re-scanning stored projections.
- 4 of the takedown predicates on PostgreSQL, against the new `tests/Pgsql/Landing` test: own mark, own `gone_at`,
  survivor mark, survivor `gone_at`.
- **The survivor** is still `lastGood()`'s 24-hour limit. It is equivalent to the cache entry's lifetime: with both
  removed, "serves stale data on fetch failure…" fails on the final code.

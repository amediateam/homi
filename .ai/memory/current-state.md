---
updated: 2026-12-28 (WP-113 merged, `main` at `77dd7c45`) — before: 2026-12-27 (WP-102 to WP-112) — before: 2026-12-26 (WP-96 to WP-101) — before: 2026-12-24, evening (the launch decisions DEC-136 … DEC-152 and the branches of that evening) — before: 2026-12-24, third session (WP-63 merged as #276, `main` at `bbc48e83`; WP-70's code and documents on `feat/wp-70-hardening` over the shared files #277) — before: 2026-12-24, second session (WP-63 built) — before: 2026-12-24 (PHP 8.6 pin, the six dependency updates of #264, the intakes of legacy `index-iUBzVnPW` with WP-93 and `index-BQ21TiYL` with WP-94; later that day the local e2e runner #271 and the radar link tests #273, `main` at `94e00a4f`) — before: 2026-12-19 (`main` at `913a6e4a`: the `codex-astra` provider #254, WP-61 part B2 #255 and part C #256 merged) — before: 2026-12-17 (`main` at `01e2c010`: WP-92 #248, #249, the Leaflet cluster fix #251 and WP-61 part B1 #250 merged)
source-of-truth: git log, docs/ai/reports/phase-2.md, docs/ai/reports/phase-4-plan.md, docs/ai/reports/production-notes.md, docs/architecture/decisions/, HANDOFF.md §6, `make dev-check`, `make ci-backend`, `make ai-hooks-test` output
---

# Current state (facts only)

## Repository
- **Channel listings (WP-102 to WP-105, 2026-12-27):** a collector pushes listings to `POST /api/v1/intake/listings` (`docs/api/intake.md`); HOMI stores them encrypted, publishes them (`App\Services\Intake`), copies their photos (`App\Services\Photos`), joins repeats of one author (`App\Services\Matching`), counts its own medians (`medians:compute`) and answers them through the `native` listing driver beside the owner listings. No default driver changed, no server runs this code, and no collector pushes yet. Settings a server needs: `INTAKE_MEDIA_HOSTS`, `MATCHING_ENABLED`, `AUTHOR_KEY_SECRET`. Migrations: `2026_12_27_120000`, `…140000`, `…150000`, `…160000`.
- **The code of the launch plan (WP-106 to WP-112, 2026-12-27; `docs/launch/plan.md`, DEC-158: the launch waits for the channels' listings):** on `main`, on no server. The default driver of all twelve source features is `native` on staging and production and `stub` elsewhere (WP-111). The landing counts and shows flats of channels, sales too (`ChannelLanding`, WP-110). `php artisan intake:status`, the intake metrics and four alerts watch the collector (WP-108; the alert rules were not run through `promtool`). A channel listing that leaves the feed changes its cards in the chats, and a removal of a phone or a channel takes the whole message down (`ChannelCards`, `channel_listings.removed_at`, WP-109, WP-112). The privacy texts of the bot and the site say what is stored of the channels' listings (WP-107, DEC-159: Russian approved, Uzbek and English unread); support works by `docs/launch/rollback.md` §3.15.
- **Branches of 2026-12-24, written in the evening, each merged only after a green CI** (`gh pr list` says what is on `main`; no server has any of them): `feat/owner-cabinet-closeout` (block holds listings, `owner:restore`, masked requests, limits kept after an erasure), `feat/launch-bot-decisions` (Meta event `Lead`, a click linked for 1 day, author hide rules on), `feat/wp-66-rich-card` (`rich_cards_enabled` of `GET /reference`), `fix/wp-70-ops-closeout` (`security:end-sessions`, new metrics and histograms, `horizon:snapshot`), `fix/wp-70-privacy-texts`, `fix/radars-before-switch-on`, `fix/app-focus-and-state`, `fix/app-exact-sizes`, `chore/launch-shared-files` (`MAP_TILES_URL`, queue `telegram-support`), `feat/wp-84-boundaries`, `feat/wp-61-bot-qr`, `infra/launch-servers`, `chore/dev-guards`. `feat/wp-48-server-defaults` waits for the soak on production.
- **Launch decisions (DEC-136 … DEC-152, `docs/migration/decisions/2026-12-24-developer-answers.md`):** everything of the plan is in the launch, the owner cabinet and the relay WP-87 too; no date; the head of HOMITECH, who is the developer of the development track, approves and signs, no lawyer; the Russian privacy texts are approved; until the launch the development track does the server work, production included. What blocks: `docs/launch/checklist.md` §1.
- Branches: `main` holds everything — the phase stack (phase-0 … phase-4) was merged on 2026-11-09 through PRs #1–#4 with merge commits (last `834d69d`); the `chore/phase-*` branches are history. PRs #6–#8 merged later the same day. On 2026-11-14 `main` is at `596d0db` (last merge PR #24); PR #9 (`docs/migration/` + `scripts/migration/`, the kvadro² audit and migration plan) is merged as `b583d3d`. Open (`gh pr list`, 2026-11-14): Dependabot PR #5 (TypeScript 7 — not to be merged, KI-4); PR #25 (`docs/three-wave-plan`: the three-wave strategy and the Wave 1 plan — not on `main` yet). No branch protection (free GitHub plan) and no local push guard yet (KI-19). On 2026-11-22 `main` holds the handoff documents (#114 … #116) and the composer updates #117 and #119 (`backend/composer.lock` and the regenerated registry; `composer.json` unchanged) above the last application-code merge #113 `a9e8955`; open (`gh pr list`): Dependabot #5 and #57 … #60; pushed without a PR: `chore/php-8.6` (`8464516`, the PHP pin 8.5 → 8.6, nothing run on it). Later on 2026-11-22 every branch already merged into `main` was deleted, locally and on GitHub: GitHub holds `main`, `chore/php-8.6` and the five Dependabot heads (`git ls-remote --heads origin`), the only checkout is the main one (`git worktree list`), and the branch names in older reports and specifications are history whose commits are in `main`. On 2026-11-26 #123 adds a third composer update the same way (25 bumps, Laravel 13.44.1, Guzzle 8.6.0), then WP-40 is merged as #124 (`a987ecd`) and its env keys as #125 (`d650cac`); both branches deleted (`git ls-remote --heads origin` → `main`, `chore/php-8.6`, five Dependabot heads).
- Two tracks since 2026-11-09: development (second developer, Codex) and production (first developer) — `HANDOFF.md`, `docs/handoff/parallel-work.md`.
- Tracked: backend baseline, frontend pnpm workspace (landing, app, arm, packages/*), `infra/local/nginx`, `scripts/dev`, `Makefile`, docs, ADRs 0001–0013 and 0015 (Accepted), 0016–0020 (merged 2026-11-15 with `Status: Proposed`, waiting for the first developer's acceptance), `scripts/packages/registry`, root CI workflows, CODEOWNERS, `HANDOFF.md`, `AGENTS.md`, `docs/handoff/`.
- Gitignored machine files: `infra/local/certs/`, `infra/local/nginx/snippets/paths.conf`, `infra/local/{run,logs}/`, `.ai/local.env`, `backend/.env`, `frontend/*/.env.local`.

## Backend (`backend/`)
- Laravel 13.46 (`php artisan --version` → `Laravel Framework 13.46.0` on the lock of the developer's second local `composer update` of 2026-12-10, `chore/deps-composer-update-2026-12-10`; 13.45 since #194, 13.44 since #123, 13.43 since #117, 13.42 since PR #26), PHP 8.5.12, `php ^8.5` + platform pin. Starter Inertia/React UI present and **frozen** (ADR-0002).
- `composer ci:check` (`make ci-backend`) exit 0 on 2026-11-09 after the AM-36 fixes (`vite.config.ts` fmt/lint ignores, `phpstan.neon` exclude): 47 Pest tests, PHPStan 0 errors. GitHub's `backend.yml` has not run on the phase 3/4 branches (PR/`main` only). PostgreSQL via `DB_CONNECTION=pgsql`, no pending migrations.
- `make dev-setup` installs Composer deps only; the frozen starter UI needs `cd backend && npm ci && npm run build` before `ci-backend` (CI does it through `composer setup`).
- Local `.env`: `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis` (ADR-0005 applied), `MEDIA_PUBLIC_URL=https://cdn.homi.loc`, blank `AWS_*` and `TELEGRAM_*`. `.env.example` is the authoritative key list; `dev-check` enforces key parity. On 2026-11-15 `scripts/dev/env-keys.sh` reports four template keys missing from the developer's local file: `RADAR_CREATION_ENABLED`, `SOURCES_ALLOW_STUB`, `TELEGRAM_SUPPORT_USERNAME`, `TELESCOPE_RECORD_ALL` (the agent may not write it: deny rule `Edit(**/.env)`).
- `config/cors.php` env-driven; `config/filesystems.php` `public` disk URL from `MEDIA_PUBLIC_URL`; `storage/app/public/{health.txt,originals,derived}` exist locally.
- **Phase 3 WIP (branch `chore/phase-3-cdn-webhook`, paused by the developer on 2026-11-08):** packages added with approval — `league/flysystem-aws-s3-v3`, `intervention/image` 4.4, `dedoc/scramble` (registry regenerated). Media module implemented and tested (`/api/v1/media*`: upload, show, delete, presign/register; `HashedUploader`, `GenerateImageVariantsJob` on queue `media`, CDN/temporary URLs); `ApiController` envelope + `ApiExceptionRenderer`; `AssignRequestId`; rate limiters `api|uploads|intake|telegram-webhook`; Horizon queues `default+notifications|telegram|media|ingest`; tables `media_files`, `telegram_updates`, `sources`, `source_listings`, `intake_requests`, `intake_events` (migrated locally). Webhook route `POST /telegram/webhook` exists but is fail-closed (403/501 stubs). Intake endpoints, Telegram pipeline, OpenAPI export and Phase 3 docs are NOT done — the plan is `HANDOFF.md` §4 T1–T4 (development track), re-planned by the kvadro² migration tasks (PR #9, `docs/migration/10` §9). 47 tests green, PHPStan clean.
- Media ownership: the fix WP-00 is on `main` since PR #27 (merged 2026-11-15): `media_file_references`, owner-scoped load and policy, actor-typed upload prefix, migration `2026_11_14_150551_create_media_file_references_table` (run on the developer's dev database only). Staging and production still run the old code (KI-25) until the production track deploys it and approves the migration on production. KI-27 is open (PR #28, merged); KI-28 is narrowed by #73 (`register` checks the size before reading), and the tmp bucket's size bound and the replace race between the size check and the read are still open.
- **Since WP-10 (#42, merged 2026-11-15; staging and production do not run it yet):**
  - **Errors:** every `/api/v1` error body has `code` (`ApiException`, the renderer table, `SourceUnavailable` 503, `SourceNotFound` 404).
  - **Source drivers:** `config/sources.php` (no features yet), `SourceConfig`, `SourceSelector`, `SourceManager`, Pennant rules in the global scope, and `meta.source` in every sourced answer.
  - **Commands and audit:** `sources:list|set|reset|check|publish-stub-media`; the audit table `source_flag_changes` (migration `2026_11_14_224945_…`, run on the local test databases only; production approval pending).
  - **Stubs:** `FixtureStore` over `resources/fixtures/v1` (empty) with the `X-Stub-Scenario` header.
  - **OpenAPI:** the committed `docs/api/openapi.json`, `composer openapi:check` in `ci:check`, and `/docs/api` behind `viewApiDocs`.
  - **Tests:** `make ci-backend` → exit 0 (215 passed, 4 skipped); `make test-pgsql` → 4 passed; `backend` and `frontend` green on `main` after the merge (runs 43652932665, 43652932624).
  - `backend/.env.example` has `SOURCES_ALLOW_STUB` since PR #43 (merged).
- **Since WP-11 (#45, merged 2026-11-15 as `2e3d3bf`; staging and production do not run it yet):**
  - **Methods on stubs:**
    - `POST /auth/telegram` issues a real Sanctum token for the stub user `stub@homi.invalid`;
    - `GET /me`, `GET|PATCH /settings`, `GET /reference` (public), `GET /cities` (public), `POST /events`.
  - **Plumbing:**
    - `SetRequestLocale` on the whole `v1` group;
    - `AccessDenied` (`403 access_denied` + `reason`);
    - `StubResponder`;
    - the reference data objects with strict `fromArray()`.
  - **Sources and config:**
    - `StubReferenceSource` and the features `source.reference` and `source.cities`;
    - `config/{radar,settings}.php` and `telegram.support.username`;
    - the fixtures under `resources/fixtures/v1/{me,settings,reference,cities}`.
  - **Tests:** `make ci-backend` → exit 0 (343 passed, 4 skipped); `make test-pgsql` → 4 passed; `backend` and `frontend` green on `main` after the merge (runs 43657763081, 43657762964).
  - `backend/.env.example` has `TELEGRAM_SUPPORT_USERNAME` and `RADAR_CREATION_ENABLED=true` since PR #46 (merged as `e1a65f2`; `backend` run 43658186462 green). Staging and production leave the radar key unset until WP-57.

- **Since WP-12 (#48, merged 2026-11-15 as `b16993e`; staging and production do not run it yet):**
  - **Methods on stubs** (bearer, `app:read`): `GET /listings`, `/listings/count`, `/listings/new`, `/listings/flow`,
    `/listings/map`, `/listings/{number}`; `POST /listings/{number}/contact|translation|share`.
  - **Filters:** `SearchFilters` (25 keys, `canonicalHash()`), `SearchFiltersNormaliser`, `config/filters.php`
    (three DEV switches off), `ListingFiltersRequest`.
  - **No phone on the card:** `PhoneMasker` masks every author number to its last two digits; only `POST …/contact`
    gives a number (DEC-52).
  - **Stub:** `StubListingSource` over `resources/fixtures/v1/listings/catalog.json` (20 listings — 100018–100021 are WP-26's
    listing-screen variants outside the default set — 45 for the default filters); the eight `source.listings.*` features; six placeholder photos and `sources:publish-stub-media`.
  - **Tests:** `make ci-backend` → exit 0 (603 passed, 4 skipped); `make test-pgsql` → 4 passed; `backend` and
    `frontend` green on `main` after the merge (runs 43662113261, 43662113325).
- **Since WP-13 (#50, merged 2026-11-15 as `6c48ce6`; staging and production do not run it yet):**
  - **Methods on stubs:** favourites, history, hidden listings, blocked authors, the hidden list, reports, the two
    found-survey methods, the six radar methods, and the public `GET /landing/live` and `/landing/pins`. With them
    the `/api/v1` route list equals the 39 pairs of `25` §4.2 (a test pins it; 40 since the intake of
    `index-BnFvC-Ft`, #88, added `POST /settings/card-sample`; 41 since the intake of `index-CIa0Ldj2`, which added
    `DELETE /listings/{number}/reports`). Since the landing intake (#96, `efa4f9b`) `GET /landing/live` has
    `showcase.{rent,sale}` (lists of `{district_code, count}`) and a pin's `floor` may be `null`.
  - **Radar switch (DEC-51):** `EnsureRadarsEnabled` on the four radar writes answers `403 radars_disabled` while
    `radar.creation_enabled` is false; `GET /radars` answers `[]`; `DELETE` works.
  - **Stubs:** personal fixtures hold listing numbers resolved through the card source (`StubListingRefs`);
    `StubCursor` ends every stub list quietly on a foreign cursor (the feed included); `StubRadars`;
    `StubLandingSource` and the features `source.landing.live`, `source.landing.pins`.
- **Since WP-40 (#124, merged 2026-11-26 as `a987ecd`; staging and production do not run it yet):**
  - **Native:** `POST /auth/telegram` verifies `initData` (`App\Services\Identity\TelegramInitDataVerifier`,
    `signature` inside the data-check-string, 1 h window, 20 exchanges per value), resolves a Telegram user
    (`UserResolver`; the users migration deleted the WP-11 stub user), runs the gate and issues a `miniapp` token
    (`TokenIssuer`: `app:read` + `app:write`, 24 h, at most 5); `GET /me`, `GET|PATCH /settings` read and write
    `user_settings` (`SettingsService`). All four answer `meta.source = native`; every other method is still a stub.
  - **Stub mode:** `SOURCES_NATIVE_STUBS=true` (only with `APP_ENV` local/testing — the API refuses to boot
    otherwise) answers those four from `App\Services\Sources\Stub\NativeStubs` through `AnswerNativeStubs`;
    the e2e suite and the first developer's local env run so (`php artisan config:show sources.native_stubs` →
    `true`, `access.mode` → `open`, 2026-11-26).
  - **Gate:** `config/access.php` (`ACCESS_MODE` blank = `private`), `access_grants`, `AccessGate`,
    `EnsureAccessGranted` on the 59 bearer routes (`access:lenient` on `POST /events`), `access:block|unblock`.
  - **Limits:** 13 named `v1-*` limiters (`config/rate_limits.php`; `throttle:api` and the `api` limiter are gone),
    the daily cap `CountListingOpens` (DEC-104 … DEC-107), `config/trustedproxy.php` (`TRUSTED_PROXIES`).
  - **Tests:** CI's `ci:check` runs the Feature suite on PostgreSQL (AM-113); the `pgsql` connection's session zone is
    UTC (AM-114). Local: `php artisan test --compact` → 1 362 tests, 1 350 passed, 12 skipped; the same suite with
    `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1` → 1 362 passed; CI of `cca81c2`: `backend` pass
    (run 45845272293), `frontend` pass, `frontend-e2e` pass on attempt 2 (927 + 20 + 10; attempt 1 hit KI-63).

- **WP-41 (merged as #128 `84a4387`, env keys #129 `1096636`; not deployed, the key pending):**
  - **The legacy driver** of the reference capability is bound (`config/sources.php`); the defaults of
    `source.reference` and `source.cities` stay `stub` (WP-48 switches). `LegacyReferenceSource` answers both from
    legacy's `GET /api/meta` and `GET /api/cities` through `ReferenceTranslator` and `CityStatsTranslator`, cached
    10 min per language, last good copy for a day, one refresh at a time, 60 s pause after a failed refresh.
  - **`LegacyClient`** (`app/Services/Sources/Legacy`): the service key in `LEGACY_AUTH_HEADER` (default
    `X-Service-Key`), never anonymous, never logged; `LegacyLimiter` (5 a second, per-second buckets in the cache),
    `LegacyBreaker` (5 failures in 30 s → 30 s open; `429` → `Retry-After` ≤ 300 s), one retry of a read, the outcome
    table of WP-41. `php artisan legacy:ping` for the production track.
  - **Fixtures:** `LEGACY_FAKE` (blank = on in local and testing; the API refuses to boot with it in production) makes
    the client answer from `resources/fixtures/legacy` through `LegacyFakeServer`'s own HTTP factory. Telescope keeps
    no entry of a legacy request.

- **WP-42 (merged as #131 `e2c6361`, env keys #130 `e8f05d9`; not deployed — the migrations run before the code):**
  - **The legacy driver of the listing capability** is bound (`config/sources.php`); the six `source.listings.*`
    defaults stay `stub`. `LegacyListingSource` answers feed, count, new-since, flow, map, card and previews from
    legacy through the translators of `Legacy/Translators` (golden fixtures in `resources/fixtures/legacy`); shared
    caches hold arrays, filled once under `{key}:fill`; previews share a 4 s limiter wait and end by 12 s (DEC-110).
  - **The overlay on every driver** (`ListingOverlay`, `scoped`; skipped while `sources.native_stubs` is on): flags from
    `OverlayData` (`NullOverlayData` bound, `viewed` from `listing_views`), hidden/blocked/vote exclusions, realtor
    marks, `owner.entry`; `ViewRecorder` writes `listing_views` on a full card read.
  - **Tables:** `listing_refs` (number, channel, post, pseudonymous author key — `AuthorKey`, HMAC with
    `AUTHOR_KEY_SECRET`, never weakened once filed) and `listing_views` (two new migrations; they must run before the
    code serves on staging and production).
  - **`PhoneMasker`** reads numbers in rounds to a fixed point over the whole text, links included, never weaker than
    WP-12's (property tests); `LinkGuard` drops links and names with nine digits.
  - **Tests:** `php artisan test --compact` → 2 731 tests, 2 714 passed, 17 skipped (the Pgsql suite); on PostgreSQL
    2 731 passed; the Pgsql suite 17 passed (on `e804673`, the integrator's run).

- **WP-43 (merged as #133 `d3c96aa`, env keys #132 `86a1a95`; not deployed — the call page's nginx location comes first):**
  - **`POST …/contact`** through `ContactService` (`hasContact` → quota → contact): with a phone, HOMI's signed call link
    to `GET /call/{token}` (`routes/pages.php`, views `call/*`, texts in the new `backend/lang/`, DEC-111); with only the
    operator's call link, that link on an allowed host. The phone of a legacy card lives only in an encrypted cache
    entry. `ContactDisclosure`: a per-user Tashkent-day quota, off while `CONTACT_SOFT_LIMIT` / `CONTACT_HARD_LIMIT` are
    blank; its flag updates existing `access_grants` rows only.
  - **`POST …/translation`** through `TranslationService` (cache per listing, locale and selector; misses limited to 30 an
    hour; an optional call that never moves the legacy breaker). **`POST …/share`** through `ShareService` and the new
    minimal `TelegramClient` (`savePreparedInlineMessage`; token never in an exception or log).
  - While `sources.native_stubs` is on, the three answer their fixtures as before.
  - **Tests:** `php artisan test --compact` → 3 071 tests, 3 051 passed, 20 skipped; on PostgreSQL 3 071 passed; the Pgsql
    suite 20 passed (on `9cfb247`, the integrator's run).

- **WP-44 (merged as #134 `05d4b35`; not deployed — its eight migrations run before the code):**
  - **Eight tables** `favorites`, `hidden_listings`, `blocked_authors`, `listing_votes`, `vote_decisions`,
    `listing_marks`, `author_marks`, `found_answers` with models and factories; `EloquentOverlayData` is bound in place
    of `NullOverlayData` (deleted).
  - **Lists and blocks** in HOMI's tables (`App\Services\Personal`): favourites and history paged by 20 with a cursor,
    hidden listings, blocked authors (`AuthorLabel`, at most two digits of a phone; `404` on the stub driver), «Скрытое»
    and `DELETE /hidden`; `ListingResolver` resolves a write and `ResolveListingRef` (queue `default`) back-fills channel
    and post. Legacy files the merge a preview answers.
  - **Votes:** `VoteService` with weights, per-subject recounts under a mark-row lock, `vote_decisions`, thresholds and
    voter floors of DEC-112 (`config/votes.php`, proposals); kill switches `votes.rented-detector` /
    `votes.realtor-detector` (`php artisan votes:detector`, audited in `source_flag_changes`, kept off across a purge).
    The found survey; `IdorMatrixTest` over the 59 bearer routes.
  - Every `{number}` route of `/api/v1` takes `ListingNumber::ROUTE_PATTERN` (1–18 digits, no leading zero).
  - While `sources.native_stubs` is on, the 16 routes answer their WP-13 fixtures and no query touches the eight tables.
  - **Tests:** `php artisan test --compact` → 3 636 tests, 3 610 passed, 26 skipped; on PostgreSQL 3 636 passed; the Pgsql
    suite 26 passed (on `1c0f321`, the integrator's run).

- **WP-45 (merged as #136 `77a2e97`, env keys #135 `7d83353`; not deployed — its two migrations run before the code):**
  - **Two tables** `radars` (upper-case ULID, the 25-key filters, `filters_hash`, unique `user_id` + `filters_hash`) and
    `radar_hide_rules`, both cascading; `config/radar.php` with `max` 10, `max_total` 50 (DEC-113),
    `preview_max_rounds` 10 and the switches `creation_enabled`, `require_chat`, `starter_enabled` (blank = off).
  - **`App\Services\Radar`:** `RadarService` (switch → owner → `no_chat` → per-user lock → twin → limits; `find()` is
    the one lookup; `RadarSaved` / `RadarDeleted` after commit), `StarterSelector` (`DeliveredSet` bound to WP-46's `DeliveryLedger`),
    `RadarRelaxOptions` (the remembered set `{for, options}` under `radar:<id>:options`), `RadarHideRuleService`,
    `RadarPreviews` (shared part per filters, `posted_days`, polygon, locale, currency, 120 s), `FoundAskPolicy`;
    `RadarPolicy`; `ListingSummary::toArray()` and `SearchFilters::polygonDigest()`; hint texts in `backend/lang/*/radar.php`.
  - The six radar methods answer `meta.source = native`; while `sources.native_stubs` is on, `NativeStubs` answers the
    WP-13 fixtures and no query touches the two tables. While `radar.creation_enabled` is off the list is `[]` and
    every write but delete refuses, in the middleware and in the service.
  - **Tests:** `php artisan test --compact` → 3 977 tests, 3 947 passed, 30 skipped; on PostgreSQL 3 977 passed; the
    Pgsql suite 30 passed (on `206a5d5`, the integrator's run); CI #136 green (e2e attempt 2 after KI-63).

- **WP-46 (merged as #142 `c58b956`, Horizon `supervisor-radar` #141 `59369dc`, env keys #140 `03a03cc`; not deployed —
  its four migrations run before the code):**
  - **Tables:** `radar_filter_sets` (key = sha256 of `filters_hash` and the polygon as drawn, AM-133; ring, watermark
    AM-135, back-off), `radar_deliveries` (the delivered set, numbers only, kept for good), `radar_outbox` (with
    `sending_at`, DEC-114, and `author_checks`); `radars.activated_at` (`2026_11_29_000335`).
  - **`App\Services\Delivery`:** `FilterSetRegistry`, `RadarMatcher` (fan-out, one transaction per pair, pair failures
    isolated except database outages), `DeliveryLedger` (replaces `NullDeliveredSet`), `DeliveryPlanner` (Asia/Tashkent
    wall clock, stored UTC), `DatabaseRadarOutbox` (claim with every exclusion again, the access gate's read-only
    `AccessGate::peek()` — DEC-115 —, quiet hours, the author card of an unfiled listing; at most once with the claim
    moment as token and `lock_timeout`), contracts `RadarOutbox` / `RadarSender` (`NullRadarSender` bound until WP-57).
  - **Jobs and commands:** `PollFilterSet` (queue `radar`), `DeliverRadarItems` (queue `notifications`, one run per
    user, 20 sends / 30 s per run); `radar:poll`, `radar:release` (every minute), `radar:prune` (04:10 Tashkent),
    `radar:status`; four listeners on `default`. `RADAR_MATCHING_ENABLED` off (default) stops polling and delivery;
    the poller never runs on `stub` or `legacy.fake` (AM-136).
  - **Tests:** on `607f635d` (the branch rebased on `af254d8`, the integrator's run): SQLite 4 395 tests, 4 359 passed,
    36 skipped; PostgreSQL 4 395 passed; Pgsql suite 36 passed; `openapi:check` exit 0; CI #142 green (ci 4m15s,
    e2e 32m29s, first attempt).

- **WP-47 (merged as #149 `ec38878`, env keys #144 `e28d8d8`; not deployed — its four migrations run before the code,
  `ERASURE_SUBJECT_KEY` must be set first, else every first sign-in answers `503`):**
  - **Tables:** `user_action_log` (monthly partitions, `config/partitions.php`), `erasure_requests` (with `key_id` and
    the PostHog first pass), the age indexes of the retention rules (`2026_11_29_090838`, `_125227`, `_145859`,
    `_145900`).
  - **Registries:** `config/retention.php` (every table has a rule or `kept` with its reason; `RetentionRegistryTest`),
    `config/erasure.php`; `config/analytics.php` (PostHog server keys, `server_only` events).
  - **Code:** `App\Services\Analytics\{ActionLogger,EventIngest,ServerEvents,PartitionManager,PostHogClient}`,
    `App\Services\Privacy\{ErasureService,ErasureLedger,SubjectKey}`; commands `partitions:ensure` (03:50),
    `partitions:drop-expired` (04:20), `privacy:purge-operational` (04:30, all Asia/Tashkent, one server),
    `privacy:retry-posthog` (hourly), `privacy:erase-user`, `privacy:replay-erasures` (for the restore procedure).
    DEC-116, DEC-117; AM-137, AM-138 (`docs/ai/reports/phase-3-notes.md`). Schedule lines read in
    `backend/routes/console.php` on `9345148`; the rest of this entry is from the merged diff, tests not re-run here.

- **WP-90 (merged as #153 `2bb4d44`, 2026-12-04; no migration; not deployed):** the catch-up with legacy
  `index-BWBs2Kjq` (`baseline.md` rows 56 – 63 closed).
  - **Backend:** the public `POST /api/v1/no-access` (`NoAccessController`, `StoreNoAccessRequest`, route
    `api.v1.no-access.store`), verified by `initData` and `AccessGate::peek()` (no seat taken), recorded by
    `ActionLogger`; limiter `v1-no-access` (`config/rate_limits.php` `no_access.per_address` 20, `per_user` 10 a
    minute); `ErasureService::forgetCache()` clears `no-access:user:<id>`.
  - **Mini App:** the BFF route of the report (5 KB cap); the tab re-tap refresh (`kickRefresh` / `onRefreshKick`) and
    the legacy pull (`usePullToRefresh`, 6 s cap `cappedWait`); the settings tab re-reads on pull; the feed radar
    card's save phases (keyed by `filtersHash`); the owner form's price check (`features/owner/form/rules.ts`,
    `PRICE_RULES`, DEC-119 — the server half is WP-84's); the stale-chunk reload (`lib/errors/staleChunk.ts`, once a
    minute, never offline); PostHog drops `ResizeObserver loop` exceptions.
  - **Checks:** CI on `a4d3adb2` green (ci, e2e 33m31s); app unit tests 4 527 passed locally; local e2e not run (the
    local `homi_db` lacks the WP-46/47 migrations, so `/bff/session` answers 502).

- **WP-84 (part A merged as #156 `22c13ad`, part B as #158 `3b4e4df`, 2026-12-04; env keys #154, #157; not
  deployed):** every `/owner/*` method is native (the WP-80 stub bodies stay in `NativeOwnerStubs` while
  `sources.native_stubs` is on, as in the e2e suite). Twelve additive migrations (part A: `owner_listings` with
  `geography(Point,4326)` points and the number sequence from 10 000 000, `owner_listing_photos`,
  `owner_listing_opens`, `geo_boundaries`, PostGIS; part B: the phone columns, `owner_waitlist`,
  `owner_phone_denials`, `owner_moderation_actions` with an append-only trigger, `owner_check_results`,
  `harvested_medians`, partial indexes on native numbers). The specification's "As built" lists the choices.
  - **Services (`App\Services\Owner`):** `OwnerListingService`, `OwnerPhotoService` (originals under a key lock,
    public copies by `WritePublicPhotos`), `ShownPoint`, `PostgisPlaceLookup`, `OwnerPhone` (masked digits,
    `[hidden]`), `PhoneWindow`, `OwnerPublisher` / `OwnerChecks` (locks: the number's key, the account, then
    listings by id), `OwnerStatuses`, `OwnerModeration` and the `owner:hold|release|withdraw|deny-phone|remind-holds`
    commands, `OwnerSummary`, `OwnerStats`, `MedianBook` / `MarketVerdict` / `DemandMatcher` / `DemandEstimator`
    (`HarvestMedian` on `LegacyCardFetched`), `OwnerRetention` (`owner:purge` 04:45, `owner:reprice` 05:00, `owner:sweep-photos` 05:10 Tashkent),
    the erasure-ledger kinds `owner_listing` `delete` / `purge` replayed by `privacy:replay-erasures`.
  - **Checks on `a456accc`:** CI green (ci 5m47s, e2e 44m45s); locally SQLite 4 988 of 5 073 (84 skipped,
    `ExampleTest` only red: no Vite manifest in a worktree), PostgreSQL 5 072 of 5 073, `--testsuite=Pgsql` 84,
    PHPStan 0, `openapi:check` exit 0 (the contract did not move).
- **WP-85 (merged as #161 `62380ea`, 2026-12-04; env keys #160; DEC-125 follow-up #162 `0bbef76`; not deployed):**
  contact requests on native numbers. Four additive migrations (`contact_requests` with a partial unique index of one
  open request per seeker and listing and `refusal_sent_at`, `owner_seeker_blocks`, `request_blocks`, and DEC-125's
  `requests_blocked_at`, `seeker_marks` and an index on `db_erased_at` in `erasure_requests`).
  - **Services (`App\Services\Requests`):** `ContactRequestService` (the ten steps; locks: the seeker's advisory lock,
    the owner's and seeker's account rows `FOR KEY SHARE`, then the listing row), `RequestLimiter`, `SeekerFirstName`,
    `RequestForm` (hidden characters out of the texts), `RequestAnswers` (give, decline, reason_found, reason_agent,
    late, undo; the listing row shared-locked before the request's), `FinalizeDecline` (released while the undo
    window is open; at most once by `refusal_sent_at`), `NativeContact::forCaller()` (the contact-mode rule and the
    owner's blocks, also on every visit of HOMI's call page), `ResponseTime`, `SeekerMarks` (the several-owners
    warning, carried numbers included); commands `requests:expire` (every 5 minutes), `requests:prune-texts`,
    `requests:block|unblock`; `CancelRequestsOnRent`. The WP-80 stub bodies stay in `NativeOwnerStubs`.
  - **DEC-125:** an erasure keeps `requests_blocked_at` and the number of owners who marked the seeker within 30 days
    (no owner, at most 50; cleared by `privacy:purge-operational` 30 days after the erasure); a first contact of the
    same Telegram account gets its `request_blocks` row back; the ledger's copy carries both in `user` objects.
  - **Checks:** #161 on `5e78ec6f` and #162 on `d747ca3d`: CI green (#162 e2e on attempt 2, KI-63); locally on
    `d747ca3d` SQLite 5 271 of 5 363 (91 skipped, `ExampleTest` only red: no Vite manifest in a worktree), PostgreSQL
    5 362 of 5 363, `--testsuite=Pgsql` 91, PHPStan 0, `pint --test` passed, `openapi:check` exit 0.

- **WP-86 (merged as #164 `cd1ec15`, 2026-12-05; no migration, no env key; not deployed):** the mixed feed. On the
  `legacy` driver `SourceManager::listings()` wraps the source in `App\Services\Listings\OwnerListingMerge`: feed (all
  sorts; cursor `m1.` from `MergeCursor`, legacy's own `l1.` once the natives run out), count, new-since, the flow's
  `week`, the map, card, preview and personal lists show `origin: native` listings (`NativeListingSource`,
  `NativeListingPresenter`, `NativeListingFilter`; cap `owner.merge.native_cap` 1 000, day counter
  `listings:native:capped:<Y-m-d>`); the stub driver is never merged. `FeedSortKey` / `PostedWhenParser` give the
  cross-source order (a keyless legacy item keeps its place only in `new`; `cheap`/`expensive` read the dollar amount
  of the price text when `usd` is missing). WP-42's `l1.` state gained an optional anchor `a`, so a re-read legacy
  page neither repeats nor skips items. `listing_refs` files native numbers (`RememberNativeListingRef`, under the
  listing's lock) and retires them on erasure and purge (`ForgetNativeListingRef`, and the purge itself, replay
  included); `PhoneWindow::accept()` moves the filed key after a phone change. `OWNER_LISTINGS_PUBLIC` fails closed
  (read raw; blank/`true`/`1`/`yes`/`on` on). The unlisted card holds title, price, deal and district only; a
  never-published or purged number is `404`; personal writes and radar sends on a native number follow the card
  source and the feed.
  - **Checks:** #164 on `f92e1996`: CI and e2e green (first attempt); locally PostgreSQL 5 951 of 5 952 (`ExampleTest`
    only), `--testsuite=Pgsql` 96, PHPStan 0, `pint --test` passed, `openapi:check` exit 0; SQLite `--parallel`
    5 952 with `ExampleTest` and `RequestLimiterTest` red — the latter an order-dependent test of WP-85, red on
    `origin/main` too, fixed by #165.
- **WP-48 part A (merged as #167 `1361eb0`, 2026-12-05; no migration, no env key):** the contract tests across
  drivers in `backend/tests/Feature/Contract/` (`DriverParityTest`, `OpenApiConformanceTest`, `SourceHonestyTest`,
  `StubIsolationTest`, `SwitchingDryRunTest`; `Tests\Support\ContractSamples`, `Tests\Support\OpenApiSchema`); the
  media answers and two media types of `openapi.json` changed. Part B (the service key, `legacy:ping`, the switching
  steps, then the defaults PR with `ServerDefaultsTest`) is the production track's.
- **WP-50 (env keys #168 `88cdd0c`, part A #169 `f216572`, part B #170 `ebf97f5`, 2026-12-05; not deployed — its
  migrations, keys, scheduler and `setWebhook` first):** the webhook on the `TELEGRAM_WEBHOOK_URL` host (secret by
  `hash_equals` with a rotation window), the `telegram_updates` ledger (`insertOrIgnore`, job after commit, atomic
  `claimable()` claim, re-arm on a repeat, `telegram:close-abandoned`), `UpdateRedactor`, `EncryptedJsonPayload`,
  `PhoneHmac`; the Bot API client `App\Telegram\Client\{TelegramClient,TelegramBot}` with its exception classes
  (retries only for reads and edits, any method on a 429; a 22 s budget), the metrics (`BotMetrics`, Redis-backed),
  `telegram:webhook` (local, or testing under PHPUnit only) and `telegram:health`; the test kit `FakeBotApi`; doc
  `docs/infrastructure/telegram-webhook.md`.
- **WP-51 (env keys #171 `67feec9`, part A #172 `88a7e59`, part B #173 `fcc1462`, 2026-12-05/06; no migration; not
  deployed):** the bot core, with an **empty handler registry** — the deployed bot answers every button silently and
  sends nothing else until WP-52.
  - Part A: `config/{brand,bot}.php`, `App\Support\Brand`, `App\Telegram\Rendering\{Html,BotFormat,BotLocale,BotText}`
    (the only place that formats or translates), `lang/{ru,uz,en}/bot.php` (300 keys; uz and en drafts in
    `tests/Fixtures/Bot/translation-status.json`), `UpdateRouter` (actor by `UserResolver::fromBotUpdate()`, limits
    before the block check, `AccessGate::isBlocked()`, DEC-51 switch, failure notice at most once per chat in ten
    minutes), `HandlerRegistry`, the handler contracts, `NonPrivateHandler`; `TelegramArchTest` (an `Arch` suite in
    `phpunit.xml`).
  - Part B: `App\Telegram\Replies\` and `Responder` (replies done once per ledger row, `bot:replies:<row>`),
    `InlineKeyboard`/`ReplyKeyboard`, `CallbackCodec` (`k1`, 64 bytes), `ConversationStore` keyed by the internal user id
    (`bot:conv:<bot>:<user id>`, `begin()` idempotent per ledger row, draft guard, TTL ≤ a day),
    `StaleCallbackHandler`, `StickerRegistry` and `telegram:assets:refresh`, the conversation runner
    (`tests/Support/Bot/Conversation.php`, JSON transcripts in ru/uz/en).
  - Telescope keeps no query, exception, cache or Redis entry naming the Telegram id or `bot:conv:`; Pulse ignores
    `bot:` keys. Telescope's filter and tag callbacks are `static` (bound ones kept every test's application alive).
  - **Checks:** #172 on `4198c47a` and #173 on `e36583bb`: `ci` and `e2e` pass. Locally on `e36583bb` (worktree,
    SQLite `--parallel`): 7 205 tests, 7 105 passed, 99 skipped, `ExampleTest` red (no Vite manifest); PHPStan 0; Pint
    passed. The whole suite in one process passes at 512 MB and at 448 MB, not at 256 MB (KI-75). Pgsql suite 99 of
    99 (reported by the builder on `b916c23b`, not re-run).
- **WP-52 (env key #175 `744a382`, part A #176 `234ad3e`, part B #177 `8a85b4d`, 2026-12-06; two additive migrations;
  not deployed):** the first handlers — `/start` with its payloads (`StartPayloadParser`; no stored payload with nine
  digits in a row), attribution (`AttributionRecorder`), the listing hand-off (`l_<n>`, limits 5 a minute and 50 a
  day), the welcome and its counters, the command menus per locale (`SyncChatCommands`, a queued unique job),
  language, `/help`, `/ping` (details only for `TELEGRAM_ADMIN_USER_IDS`), groups (`GroupChatHandler` leaves, capped),
  and the chat reachability (`ChatMemberHandler`, `users.bot_chat_state`, routed before the limits).
- **WP-53 (env key #178 `2a3e8c8`, part A #179 `21c436d`, part B #180 `7184285`, 2026-12-06; one additive migration;
  not deployed):** listing cards in the bot — `CardSender` (photo by address or cached `file_id`, text fallback, the
  "photos gone" flag), `bot_listing_messages` (ids nulled after 30 days), the renderer and keyboard, `/fav` with
  paging, the number button, map, photos and phone (counted with the Mini App, DEC-126: `ListingOpens`), and the card
  actions: favourite, rented and `↩️ Не сдано`, the realtor vote (`bot.dev010`, off), «Скрыть похожие» with the radar
  choice (`card.hide.no_radar` while radars are off), presses on older copies. A redraw needs a delivered copy or
  counts as an open (`CardCopyGate`); `rt:1`/`ag:1` count toward the Mini App's `v1-reports` day bucket (DEC-127,
  `ReportQuota`); the newest press per user, listing and operation wins (`CardRowMemo`); `bot.card.actions` is the kill
  switch (true). **Checks:** #179 on `4f5d9400` and #180 on `7fdadd48`: `ci` and `e2e` pass.
- **WP-54 (part A #182 `8297102`, part B #185 `2e85dae`, 2026-12-06; one additive migration
  `users.first_radar_tip_sent_at`; not deployed):** the bot's radar wizard — the engine (`Wizard`, `WizardState`,
  `WizardRun`, `StepGraph`; the draft as positional lists and byte-coded codes, the store's rules), steps 1–8 with the
  typed amount (`TypedAmountInput`, `dev029` off: commands are read as the amount), the review with flow line, relax
  by position and step edits, the save (`SaveRadar`: lock `bot:wz:lock:<user>:<sid>` 30 s, per-row memo, "saving"
  mark; `sv` only for a new radar), the saved message, the starter list (`SendStarterList` after the sticker, claims
  taken over after 60 s) and the first-radar tip (only for the user's only radar). `/new` left the interim list; every
  entry carries the radar mark (DEC-51). Handoff 5 lists two low edges for WP-57. **Checks:** #182 on `f8389b48` and
  #185 on `b373a644`: `ci` and `e2e` pass.
- **WP-64 (#183 `112cbd7`, 2026-12-06; no migration; not deployed):** DEC-128 — `SearchFiltersNormaliser` keeps
  `tenant` for both rents (a sale strips it); `switchRentTerm()` keeps it on the switch to daily rent; the `Tenant`
  description in the contract. Native listings stay long rent only. **Checks:** `ci` and `e2e` pass on `1378967e`.
- **KI-75 (#184 `b17d183`, 2026-12-06; tests only):** `tests/TestCase.php` uses `WithCachedConfig` and
  `WithCachedRoutes` and empties Telescope's static lists; `OpenApiDocumentTest` empties Scramble's caches. The suite
  passes in one process at 448M on `2e85dae`'s branch (8 381 tests).
- **WP-55 part A (#198 `cacef0e`, 2026-12-10; no migration, no env key; not deployed):** the bot's radar screens —
  `/subs` (list, empty state, card; `SubsCommand`, `RadarCardRenderer`, `RadarScreenText`), pause with the «Нашли
  жильё?» poll (`FoundPoll`; the open poll `bot:fp:open:<user>` = trigger and message id, marks in
  `bot:fp:marks:<user>`), resume with the unseen list, mode, hidden rules (`dev033` off), delete with confirmation,
  edit through the wizard (`EditScreenStep`; an edit never widens a radar silently after a retired reference code).
  SEC-REQ-027: one per-user radar-write bucket of 30 a minute shared by the API's `v1-radars` limiter and every bot
  radar write (`RadarWriteLimit`). Telescope hides `bot:sb:`/`bot:fp:`; erasure forgets the new keys. While radars
  are off `subs`/`sb` answer «скоро». **Checks:** `ci` and `e2e` pass on
  `de37e98f`; locally 8 522 tests (8 387 passed, 135 skipped), Pgsql 111 passed, phpstan 0.
- **WP-55 part B (#206 `1ff305a`, 2026-12-12; migration `llm_calls`; env keys `AI_*` #204; queue `llm` #203; not
  deployed):** `laravel/ai` only behind `App\Services\Parsing\LlmGateway` and its agent `LlmAgent` (arch test
  `LlmBoundaryTest`): `PiiMasker` masks first, a 512-token output cap, a worst-case reservation against
  `AI_DAILY_SPEND_LIMIT` (USD per UTC day, blank = 5) in `llm:spend:<date>`, an audit row without text in `llm_calls`
  (HMAC of the masked input). `QueryParser` → `SearchFilters`; the bot's `FreeTextQuery` / `VoiceQuery` queue
  `ParseUserQuery` / `TranscribeVoiceQuery` on `llm` and open the wizard's review. Two Pennant switches, both off:
  `LlmQueryParsing` and `LlmVoiceQueries` (`php artisan llm:feature query-parsing|voice-queries on|off|status`);
  `llm:benchmark` over `resources/fixtures/llm/phrases.json`. No provider configured anywhere → TXT-BOT-043; radars
  off → «скоро». `bot.limits.queries_per_day` 40, `bot.voice.max_bytes` 393 216. **Checks:** `ci` and `e2e` pass on
  `ae9494d5`; locally 8 753 tests (8 617 passed, 136 skipped), Pgsql 111, phpstan 0, `openapi:check` exit 0.
- **WP-57 part A (#215 `7f99673`, 2026-12-13; no migration, no API change; not deployed):** `RadarSender` is bound
  to `TelegramRadarSender` (cards through WP-53's `CardSender` over `TelegramClient::forPacedSend()`, one attempt per
  call, `CardSender`'s fallbacks after a definite `400` kept; digests through `DigestComposer`: one `sendMessage`
  ≤ 4 096 characters, ≤ 30 rows, «И ещё N — в приложении» `web_app` button, `bot_listing_messages` rows `digest`).
  `TelegramPacer` (global 1–28/s, default 25; one per chat per second; `tg:pause_until` from a `429`; breaker 20 a
  minute), `DeliveryPause` / `delivery:pause` (`on` and `off` with `--by= --reason=` since 2026-12-25), `PaceTelegramSends` (for part B), `delivery:reconcile` every 10 min.
  An ambiguous outcome is `unknown_outcome` (never twice, DEC-114); a pre-request failure goes back to the outbox;
  only `ChatUnreachable` marks a chat blocked. WP-46's `digest_max_items` 50 unchanged. Horizon `supervisor-delivery`
  on `notifications` (#213); env `TELEGRAM_SEND_RATE_GLOBAL`, `TELEGRAM_SEND_RATE_PER_CHAT` (fixed 1),
  `TELEGRAM_BROADCAST_ENABLED` (#214, #216). Nothing is sent until `RADAR_MATCHING_ENABLED` is on.
- **WP-57 part B (#219 `81e6d37`, 2026-12-13; four additive migrations, no API change; not deployed):**
  `ListingWithdrawn` (source or takedown) fans out `EditCardWithdrawn` / `EditDigestWithdrawn` («🚫 Объявление
  снято», a takedown also reaches the phone reply and the album); `RecheckDeliveredListings` with a daily cap, the
  pause, the breaker and the anomaly stop (`delivery:recheck-delivered --accept-anomaly --by= --reason=`, G26);
  `delivery:withdraw {number} --by= --reason= [--restore]` with the append-only `operator_actions` audit (PostgreSQL
  trigger); broadcasts (`telegram:broadcast`, `broadcasts` + `broadcast_recipients`, the switch
  `TELEGRAM_BROADCAST_ENABLED` stops a running one, recipients pruned after 90 days); `bot_digest_snapshots` for the
  digest re-render; `card_style` and the native `POST /settings/card-sample`; the Mini App reads `?radar=<id>`.
- **WP-59 part A (#232 `972c5b6`, 2026-12-14; no migration, no API change; support disabled until configured):**
  - The webhook pipeline serves two bots. The new route is `POST /telegram/support/webhook`, with the bot fixed by the
    route default. Each bot has its own secret and rotation window, and boot refuses shared ids or secrets.
  - One ledger: `UpdateProcessorResolver` picks the processor, and an unknown bot ends `failed` / `unknown_bot` with
    a log line and `telegram_updates_unknown_bot_total`.
  - The support payload is allow-listed (ids, a closed `kind`, six commands, `l_<n>`, chat type, member status,
    `ru`/`uz`/`en`), and a failed support row is stripped.
  - The `TelegramBotKey` enum: an unknown serialized bot refuses.
  - The pacer is keyed by bot id, and the `support_*` metrics are separate.
  - `--bot` on `telegram:webhook` and `telegram:health`; `telegram:webhook` refuses when either URL is on a server
    host.
  - The env keys (#230): `TELEGRAM_SUPPORT_BOT_TOKEN|WEBHOOK_URL|WEBHOOK_SECRET|WEBHOOK_SECRET_PREVIOUS|`
    `WEBHOOK_SECRET_ROTATED_AT|OPERATOR_IDS`, all blank.
- **WP-92 (#248, 2026-12-16; Mini App only, no backend change, env key or migration; not deployed):** the two map
  lifecycle races of WP-91's review. `features/map/mapRun.ts` (`createMapRun`: a run ended in a layout-effect cleanup
  and checked with `container.isConnected`; `removePartialMap`) guards every GL and Leaflet construction and failure
  path of search, spot and picker; a retired map's vector failure does not switch the basemap. The owner picker keeps
  a position that arrives without a map and applies it once on attach; `located` belongs to the attached instance;
  its map host stays mounted under the failure message. Decisions N1–N4, fix rounds R1–R6, S1–S2; two pre-existing
  picker issues (Done during the Locate flight, the camera reset on a theme restart) wait for a product call in the
  specification's Handoff. **Checks (lead, local):** `make ci-frontend` exit 0 (app 4 697 tests); five map e2e specs
  → 83 passed.
- **WP-93 (#267, 2026-12-24; Mini App and backend, no contract change, env key or migration; not deployed):** the
  catch-up with legacy `index-iUBzVnPW` (its intake is in the same pull request). `features/listing/share/`: the rules
  and the state `homi-share` (`sharePrompt.ts`), `useSharePrompt`, `SharePromptStrip`; `useShareListing` answers whether
  a share started and sends `src`; the bottom mark `share`; `share_bot` in `lib/deeplinks/parse.ts` and
  `s_share_bot` in the bot's parser; `?from=greeting` with one `owner_entry`; 26 client event names in
  `config/analytics.php`. Lead decisions L1–L15 in the specification. The strip needs the bot's name in the build.
- **WP-94 (#269, 2026-12-24; Mini App and backend, new answer fields, no env key or migration; not deployed):** the
  catch-up with legacy `index-BQ21TiYL` (r54; its intake is in the same pull request). `features/feed/ownerMark.ts` is
  the one rule of who placed a listing («Опубликовано на HOMI», «Разместил хозяин», «Хозяин подтвердил номер») for the
  badge, the shield, the chip and the sheet; the deposit note of a rent over the CTA bar; `review` and `review_code` on
  the owner answers with their done screen, status and note (HOMI's server always sends `false` and `null`, DEC-73);
  `?from=news`. `POST /events` keeps the nine owner-cabinet events (35 client names). The author label of a legacy card
  is dropped when it repeats the tier, also behind an emoji, or names the legacy brand. `tabular-nums` stands on `body`,
  because the production build reset it in the rule of `font`. Lead decisions L1–L13 in the specification.
- **WP-101 (#319; backend, landing, Mini App, texts):** the landing's third driver, `App\Services\Sources\Native\NativeLandingSource`: whole flats for long-term rent in Tashkent from the owner listings, built at most once a minute; no phone, description, true point or name, and no landmark with a contact (DEC-157). `own.siteNote` above the publish button; `siteListing` in the site's policy and a sentence in the bot's. The landing knows the district `yangi_toshkent` and lists it only with a count. No default changed.
- **WP-100 (#318; backend):** the third driver of the listing capability, `App\Services\Sources\Native\NativeListingDriver`, over the owner listings alone (cursor `m1.` without a legacy part); `GET /cities` on `native` counts them; `LEGACY_SERVICE_KEY` and `legacy:ping` are asked for only while a reference or listing feature names `legacy` (`SourceRuleStore::usesLegacyApi()`). No default changed.
- **WP-99 (#317; backend):** a search, a radar and an owner's demand of the whole Andijan region take in the city of Andijan (`App\Services\Search\SearchCities`, `filters.city_covers`, DEC-156).
- **WP-98 (#316; data, Mini App):** `backend/resources/geo/boundaries-uz.geojson` has every code of the reference data (222 shapes, OpenStreetMap) and loads only on the `native` reference; no server has it. The location row of the city list finds the region on the device in `frontend/app/features/city/regionOutlines.json`, built by the same script.
- **WP-96 (#314, 2026-12-25; backend) and WP-97 (#315, 2026-12-26; data, two bot texts, one Mini App caption):** HOMI's own reference data is in `backend/resources/reference/reference.json` (15 cities and regions, 206 towns and districts; source and naming rules in the `README.md` beside it), loaded by `reference:load`; the daily rate comes from `reference:refresh-rate`. The `native` reference driver reads it and is no default anywhere; what has to happen first is in "Before `native` becomes a server default" of both specifications.
- **WP-113 (#349 and #350, merged 2026-12-28; Mini App and backend, one new answer field, no env key or migration; not deployed):** the catch-up
  with legacy `index-DCrcEeq-` (the working copy over r61), the one release taken in after DEC-154 (DEC-160). A listing in
  review with `review_photos` asks for photos on the card and the panel. In review the three photo methods work; the
  form, the contact mode and the deletion stay locked (`photosLocked()` of the data object, `inReview()` and `photosAsked()` of
  `features/owner/status.ts`), and the form shows the photos alone (`form/PhotosOnly.tsx`). HOMI's server never asks
  (DEC-73). Lead decisions L1–L10 in the specification. The fixes of its review (#350): a delete of a
  photo that failed no longer lets the owner form go on, in ordinary drafts too.
- **WP-95 (#301, 2026-12-25; Mini App and backend, one new answer field and one error code, no env key or migration; not
  deployed):** the catch-up with legacy `index-cC-e-lty` (r61; its intake is in the same pull request). `refused` on the
  owner answers with its done screen, status, note and actions; `review` without a code says that the video has come;
  `409 owner_answer_in_bot` of a status change with one toast in the list and on the panel. HOMI's server never sends any
  of them (DEC-73). `isRefused` (`features/owner/status.ts`) is asked after `inReview` and before `held` everywhere. Lead
  decisions L1–L7 in the specification.
- **WP-70 (#277 shared files and `feat/wp-70-hardening`, 2026-12-24; backend, CI, scripts, documents; env keys
  `METRICS_TOKEN`, `METRICS_ALLOWED_IPS`; no migration; not deployed; tests in `feat/wp-70-tests`):** `App\Logging` redacts secrets,
  tokens, `initData`, phones and message texts on nine log channels (not `emergency`, not Telescope's log watcher);
  `security:check`; `perf:burst`; `GET /api/internal/metrics` (404 without the token and a listed address, 503 without
  Redis) over the 45 names of `MetricCatalogue`; the scheduler heartbeat; `scripts/security/{scan-secrets,scan-logs,check-headers}.sh`,
  `scripts/perf/bundle-size.mjs`; the secret scan on every pull request, `composer audit` and the full `pnpm audit` blocking,
  the bundle size reporting only; the ESLint rule against `dangerouslySetInnerHTML`; `docs/security/`,
  `docs/testing/performance.md`, `docs/legal/privacy-facts.md` (draft). The checklist counts 27 of 53 requirements covered, 19 partly, none without a test; its section "Security review" lists the 13 findings of 2026-12-24 and their results.
- **WP-63 (#275 and #276, merged on 2026-12-24 as `16e4af43` and `bbc48e83`; backend, landing, one migration `ad_clicks`, six env keys; not
  deployed):** HOMI's Meta ads, off until `META_ADS_ENABLED` and both keys are set (`config/meta_ads.php`). `GET
  /go/{code}` (`routes/ads.php`, no middleware) answers a `302` into the bot and records a click only for a listed
  campaign with the switch on; `ad_clicks` is pruned hourly after 7 days and erased with the user; the start payload
  `go_<code>[--c<click>]` is kind `ad`; `App\Services\Ads\AdAttribution` queues `SendMetaConversion` for the first
  start and, from the listener `ReportFirstRadarToAds`, for the first radar; `meta_ads` of `GET /reference` shows the ads
  paragraph of the landing's privacy page and of the bot's `/privacy`. Its tests and its security review came with WP-70:
  a `HEAD` records no click, 300 clicks a minute together, IPv6 counted by its /64, one first-radar event a user.
- **WP-91 (#247, 2026-12-16; Mini App only, no backend change, env key or migration; not deployed):** the catch-up with
  legacy `index-Bu4n8zm5` (intake #246 `764f2a9`, pin since 2026-12-16). `features/map/gl/glFailure.ts` classifies a map
  `error` (typed GPU → `webgl`, worker prefix → `chunk`, basemap `sourceId` → raster, then
  `/webgl|shader|could not compile/i`) and a `window` `error`, one latch and one disposer per map; search, spot and
  picker use it, and each GL construction re-checks `hasGlFailed()` (`engine.ts`) after its `import()`. `boot/stubs.js`
  has the absent-only `Telegram.WebView.receiveEvent` no-op (TMA-049). Lead decisions L1–L8 in the specification.
  **Checks (lead, local):** `make ci-frontend` exit 0 (app 4 669 tests); `scripts/dev/e2e-local.sh` with the four map
  and boot specs → 66 passed.
- **WP-60 (#237 `d1a061a`, env keys #236 `de54346`, 2026-12-15; no migration; contract: a pin's `floors_total`
  nullable, landing headers, `304`, `503`; both landing features still `stub`, WAITING):**
  - `LegacyLandingFiles` fetches legacy's public `data/live.json` and `data/pins-{rent,sale}.json` without the service
    key:
    - its own breaker (`legacy:landing:breaker`; `LegacyBreaker` takes a prefix);
    - conditional requests, one retry, one deadline;
    - a 2 MiB cap on the stream, the sink, `on_headers` and `progress`;
    - no redirects.
  - `LegacyLandingSource` caches a projection per file (`legacy:landing:*`), never the raw body.
    - An item is dropped before it is stored when it is invalid, contains contact data (`PiiMasker::containsContact()`,
      which fails closed), is too long or carries control characters.
    - Withdrawn listings are dropped on every answer by one query: an own mark, an own `gone_at`, or the same on an
      alias's survivor.
    - `landing:refresh` runs every ten minutes.
  - Controllers: a weak ETag over the final data, `304` only on `If-None-Match`, `no-store` on `503`.
  - An https boot guard on `LEGACY_LANDING_URL` runs outside `local` and `testing`.
  - The photo proxy `/ls/` is documented for the production track in the specification ("Photos").
  - Open for the product owner: a withdrawn listing's photo address keeps answering while legacy keeps the file (L18).
- **WP-59 part B (#233 `b6c2b7b`, 2026-12-14; one additive migration, no API change; support disabled until
  configured, WAITING):**
  - The support bot itself. `SupportUpdateProcessor` dispatches to `SupportUserFlow` (threads, the receipt, the
    listing context `l_<n>`, the hourly limit, blocked users) and `SupportOperatorFlow` (reply routing, `/close`,
    `/block`, `/unblock`, `/unblock t_<n>`, `/who`).
  - `SupportRelayService` fans out to at most 10 operators (`TELEGRAM_SUPPORT_OPERATOR_IDS`) outside any transaction,
    with one relay row per send. `SupportSender` is the paced, deduplicated transport, and its send records are
    non-numeric markers.
  - Tables `support_threads`, `support_relays` and `support_operators`, with PostgreSQL CHECK constraints. Erasure
    deletes threads or minimises blocked ones and logs `support.thread_erased` with the thread id after the commit.
    `telegram:support-prune` keeps closed threads 30 days, others 180 days and blocked ones 12 months.
  - `telegram:support status [--prune]`, the separate support profile and texts in `lang/{ru,uz,en}/bot.php`.
  - `TelegramPacer::reserve()` gained `$claim` and `$feedBreaker`, and `recordFloodWait()` is new. The main bot keeps
    the defaults.
  - Runbook: the "Support bot" section of `docs/infrastructure/telegram-webhook.md`.
  - Accepted: copies stay in operators' accounts after erasure; the clean-up is best effort (Y16, R7).
- **WP-58 (#229 part A, #231 part B, 2026-12-14; no migration; WAITING for the pass inside Telegram):**
  - `telegram:profile diff|sync` writes the bot profile from `config/telegram_profile.php`. The sync needs
    `TELEGRAM_PROFILE_SYNC_ALLOWED`, `--approved` and `--by`.
  - The bot action log goes through `BotEvents` (server-only events).
  - `BotCoverageTest` checks 91 handlers, 76 buttons and 88 texts, with the exceptions named in
    `tests/Fixtures/Bot/coverage.json`.
  - The injection, forgery, locale and radar-switch sweeps are tests.
  - `docs/testing/bot-pass.md` is the empty pass record.
- **WP-89 part A (#220 `329c4a9`, 2026-12-13; one additive migration `bot_notices`, no API change; not deployed):**
  the `bot_notices` ledger and the paced jobs `SendBotNotice` / `EditBotNotice` / `EraseBotNotice` on `notifications`
  (at most once; `unknown` never resent; silent in quiet hours). The owner gets «📩 Отклик…» with the `rq` answers
  (work while the cabinet is off), a burst fold after five an hour, and the message follows every change of the
  request. The seeker gets `given` with «📞 Показать номер» (`cd:<n>:ct:<request ulid>`, discloses only, through
  `NativeContact::forCaller`), the soft refusal with similar listings, the flat let, expiry. `OwnerNoticeRedactor`
  turns the owner's copies into `erasing` tombstones on every path that deletes a request or prunes its texts
  (erasure, `requests:prune-texts` now 04:30, `owner:purge`, listing delete); tombstones outlive both users
  (`user_id` null on delete), `notices:sweep-erasing` 05:20 retries after an hour and gives up after 30 days.
  Telescope drops `App\Jobs\Notices` and `App\Listeners\Notices`.
- **WP-89 part B1 (#224 `382ff2e`, 2026-12-13; no migration, no API change):** native cards in the bot (masked owner
  description, «Это риелтор», «✉️ Связаться с хозяином» `startapp=c_<n>` in request mode); `WithdrawNativeCards`
  maps WP-84's events to WP-57's withdrawn edits (`takedown` for withdrawn/erased/purged replaces photo and text);
  `TakedownMarks` writes the mark in the change's transaction and keeps its first time; hourly
  `delivery:sweep-native-takedowns` (three dispatches per copy, skips while paused); `delivery:withdraw`
  refuses native numbers (with `--restore` from the start, without it since 2026-12-25). The bot's «Удалить мои данные» runs as the encrypted unique job `EraseUserFromBot` with a
  token-carrying running mark. One lock order for every writer: owner_listings → listing_marks → contact_requests →
  bot_notices; `owner:purge` retries a deadlock, skips a listing that still fails and exits non-zero
  (`owner_retention_retries_total`, `owner_retention_failed_total`).
- **WP-89 part B2 (#225 `fa526d9`, 2026-12-13; one additive migration `bot_notices.is_photo`, applied locally; no
  API change):** the operators' notices `owner_published` (first; every release `r<YmdHis>`), `owner_edited`
  (hourly fold), `owner_held`, `owner_hold_reminder` to each `OWNER_MODERATOR_IDS` id with a HOMI user and an open
  chat, rendered at send time (a stale one frees its claim), with a cover from the private original (≤ 1280 px, no
  metadata; a refused or unreadable cover sends text); one masking helper `NoticeText`; every operator copy becomes
  a tombstone on withdrawal, purge or erasure (also an erased operator's own copies) and `EraseBotNotice` swaps in
  the placeholder; the `mo` «Снять» button (confirm; only a current moderator id; audit `by=user:<id>`);
  `notices:test-moderators`; `OWNER_CABINET_ENABLED` now on only for `true`/`1`/`yes`/`on`. WP-89 is WAITING for the
  production track (migrations, `OWNER_MODERATOR_IDS`, the switch-on of DEC-81).
- **#222 (`64818df`, 2026-12-13):** `usePullToRefresh` also listens on the touched element during a pull (a card photo
  swapped for its placeholder under the finger stalled the pull in `pulling`); `PostHogDeletionTest` freezes the second.
- **WP-88 (#211 `ce1df55`, 2026-12-12; no migration, no env key, no API change; not deployed):** a private contact is
  taken at the webhook: `UpdateLedger`'s winning insert calls `ContactInterceptor` (`CabinetContactInterceptor` →
  WP-84's `PhoneWindow::acceptWithOutcome()`; `AccessGate::peek()` refuses a refused sender; a cheap `hasOpenWindow()`
  pre-check before the author key); the stored contact keeps `{is_own, phone_hmac}` plus `cabinet: {listing_id,
  result, reason}`. `CabinetContactReply` answers `set` / `rejected` (a refused replacement of a published listing
  keeps the old number) with a `startapp=o_<id>` button, `not_own` / `not_uz` with the share keyboard; the marker wins
  on `ContactMessage::handle()`, `verifyIn()` and the `OwnerPhone` input, so a cabinet contact never verifies `/owner`.
  `/start owner_phone` (conversation `OwnerPhone`, every non-contact message cancels it, never free text) and `/start
  owner_new` (a `web_app` button to the owner form), both only with `owner.enabled` and `owner.allowed_ids`. Telescope
  filters queries naming `author_key`, `owner_phone_denials` or `pg_advisory_xact_lock`. Built by Codex through the
  dispatcher, reviewed by Claude agents. **Checks:** `ci` and `e2e` pass; locally 9 042 tests (8 895 passed, 147
  skipped), Pgsql 113, phpstan 0, `openapi:check` exit 0.
- **WP-56 (#209 `9a3d2cf`, 2026-12-12; migrations `user_settings.service_news` and `owner_verifications`; env key
  `BRAND_LLM_VENDOR` #208; not deployed):** the bot's `/settings` (one panel, saved on every press, the language view,
  the bot-only `service_news` — not in `/api/v1/settings`), `/owner` (verification by the sender's own contact only
  inside the `Owner` conversation; only `PhoneHmac`, `verified_at` and `consent_version` kept; status and removal),
  `/privacy` (ru/uz/en draft pending WP-70; every promise tied to a mechanism in `PrivacyPromisesTest`, 13 rows; the
  language-model, analytics and erasure sentences follow the configuration) and «Удалить мои данные» (confirmation,
  then `ErasureService`, whose new `BotUserState` step resets the bot's own state for every erasure source).
  `/privacy` and `pv` pass an operator's block (`blockFree`); a block survives an erasure (DEC-116). The stored
  contact is `{is_own, phone_hmac}`; a press from an unknown Telegram id creates no user. **Checks:** `ci` and `e2e`
  pass; locally 8 952 tests (8 807 passed, 145 skipped), Pgsql 111, phpstan 0, `openapi:check` exit 0.
- **WP-65 (#200 `899ab9a`, 2026-12-10; no migration, no env key; not deployed):** the catch-up with legacy
  `index-BUU2_cHg` — before a radar of 15 or more listings a day (`features/radars/noisy.ts`) the new-radar sheet shows
  the step «Уточним радар» once per opening (`NarrowStep`, `useNarrowStep`; `step=narrow` in the address, removed in
  place by `useLayerState.drop()`), from the sheet, the feed radar card, the return banner and the follow nudge
  (DEC-129 … DEC-134); the footer's «≈N в день»; the events `narrow_step_shown` / `narrow_step_skipped`; the stub
  scenario `flow_noisy`; `BottomSheet`'s `leading` in the full variant. Nothing of it while radars are off. **Checks:**
  `ci` and `e2e` pass on `22223e26`.

## Frontend (`frontend/`)
- pnpm 11.24 workspace, Node 26, Next 16.5.0 × 3 apps (since #148, 2026-12-03) on dev ports 3000/3001/3002, TypeScript ^6. `pnpm -r lint` and `pnpm -r typecheck` exit 0 (3 apps + 8 packages; on `fb4a2b2` of WP-23, merged in #68, and on `5fd06c9` of WP-24, merged in #71, where the packages are linted with the app's rules since #70).
- `packages/`: `@homi/config`, `@homi/types`, `@homi/utils`, `@homi/api-client`, `@homi/ui`, `@homi/i18n` (WP-20; `./format` since WP-22), `@homi/search` (WP-22) — each with lint/typecheck/test scripts (since #70 the `lint` scripts run the app's ESLint binary with `packages/eslint.config.mjs`; KI-29 resolved); `app` uses `@homi/config`, `@homi/i18n` and `@homi/ui` since WP-20, `@homi/search`, `@homi/api-client` and `@homi/types` since WP-22.
- Since WP-03 (#39, merged 2026-11-15):
  - **Packages:** the 31 Wave 1 npm packages are installed (lockfile 665 entries). The install scripts of `@parcel/watcher`, `@swc/core` and `core-js` are denied in `allowBuilds`. The map packages are used since WP-27 and WP-28; `posthog-js` is imported by the landing's `SiteAnalytics` since WP-61 C (#256; the landing's `package.json` has 1.457.5, the Mini App's version, approved by the developer on 2026-12-19).
  - **Unit tests:** Vitest 5 runs through `frontend/vitest.config.mts`, with one project per package. `pnpm test` → `@homi/testing` 89 passed, `@homi/utils` 2 passed.
  - **`@homi/testing`** is a dev-only package. `@homi/testing/playwright` provides the fake Telegram and the external-request guard.
  - **End to end:** Playwright 1.65.1 runs `frontend/playwright.config.ts`, with the `app/e2e/smoke.spec.ts` test. `pnpm test:e2e` → 2 passed.
  - **Gates:** `make ci-frontend` includes `pnpm test`, and `make e2e` is new. The workflow `frontend-e2e.yml` is new.
- Since WP-10 (#42):
  - `@homi/types` generates `src/generated/api.ts` from `docs/api/openapi.json`, and `pnpm types:check` runs in CI and
  in `make ci-frontend`.
  - `@homi/api-client` gains `put`, a required `ApiError.code`, `null` data for a `204`, and `createTypedClient`.
- Since WP-11 (#45): the generated types cover the seven contract methods; `@homi/testing` 90 passed, including a `fixture()` test on the real backend fixtures.
- **Since WP-20 (#52, merged 2026-11-15 as `2ef9b2f`; staging and production do not run it yet):**
  - **`frontend/app`:** the route tree of `25` §3.2 under `app/[locale]/` with `RoutePlaceholder` on every address;
    sheets and the listing layer intercepted into `(main)/@sheet` and `(main)/@overlay`; the three catch-alls are
    `[...rest]`. `proxy.ts` redirects to the `NEXT_LOCALE` cookie's locale or `ru`. next-intl reads the locale from
    `next/root-params` (pages stay static). `lib/navigation/routes.ts`, `lib/brand`, `lib/flags.ts` (17 flags off),
    the `track` and `reportError` facades, the sources store and `DemoDataMarker`. Starter files removed.
  - **`@homi/i18n`:** the `legacy` layer generated by `scripts/import-legacy.mjs` from the release pinned by WP-02
    (476 keys per locale, 15 plurals, 4 keys at `<key>._`; since the intake of `index-BnFvC-Ft`, #88, from that
    release: 504 keys, 5 at `<key>._`; since the intake of `index-CIa0Ldj2`: 581 keys, 16 plurals; since the intake of
    `index-CBlEKxdL`: 563 keys, 6 at `<key>._`; since the intake of `index-YX9bFVws`, #95: 591 keys, and four
    `homi` overrides for texts that carry the legacy brand; since the intake of `index-BWBs2Kjq` (2026-12-03): the
    same 591 keys and 210 of the owner dictionary, 801 names in all — the three price hints `own.priceSale`,
    `own.priceSum`, `own.priceRange` are new; since the intake of `index-BUU2_cHg` (2026-12-10): 598 keys and the
    same 210 of the owner dictionary, 808 names in all, 20 plurals — the seven `sheet.narrow*` texts of the step
    «Уточним радар» are new), the `homi` layer, `getMessages`, `createIntlHandlers`,
    `labelFor`.
  - **`@homi/ui`:** tokens, themes, lite and motion CSS (`@homi/ui/styles.css`; Tailwind's default palette removed),
    the restyled shadcn/ui base components, `cn` = clsx + tailwind-merge.
  - **Tests:** `make ci-frontend` → exit 0 (app 135, `@homi/i18n` 30, `@homi/ui` 24, `@homi/testing` 90 passed);
    `pnpm exec playwright test --project miniapp` → 20 passed; `frontend` and `frontend-e2e` green on the PR,
    `frontend` green on `main` after the merge (run 43697001406).
- **Since WP-21 (#55 merged 2026-11-15 as `31b53f4`, shared files #54 as `68751f3`; staging and production do not
  run it yet):** the Telegram adapter `tg` (`lib/telegram/`), the ES5 boot script and update screen (`boot/`),
  storage and graphics mode, the session exchange `/bff/session` with `lib/session/`, the history stack with
  BackButton and SettingsButton, launch links, the locale and fragment guards, the development-only emulator
  (`dev/`), the nonce CSP and security headers of `proxy.ts` (every document at request time, ADR-0020; unknown
  address → `200` + `noindex`, AM-57); `frontend/app/.env.example` has the server-only keys `API_URL`, `CSP_*`.
  `frontend-e2e.yml` starts the API on stubs. On the branch: `make ci-frontend` → exit 0 (app 362 + the launch-order
  test, `@homi/testing` 95), Playwright `miniapp` → 51 passed; `frontend` and `frontend-e2e` green on the PR,
  `frontend` green on `main` after the merge (run 43732411072).
- **Since WP-22 (#61 merged 2026-11-16 as `e8c8f9e`; staging and production do not run it yet):** `lib/api/*` (typed server calls, `UiError`,
  `/bff/[...path]` with its read allow-list, `bffFetch`, stub scenarios), `lib/actions/{run,validate,useAction}`,
  `lib/data/{useResource,sessionMaps}`, `lib/reference/*` (cached per locale), `lib/search/*`, `lib/money/useMoney`,
  the packages `@homi/search` and `@homi/i18n/format`; the feed and map placeholders show a data proof. On the branch:
  `make ci-frontend` → exit 0 (app 480, `@homi/search` 238 + 1 todo, `@homi/i18n` 108), Playwright `data.spec.ts` → 5
  passed; `frontend` and `frontend-e2e` green on the PR (`3bb7831`, e2e 56 passed).
- **Since WP-23 (#68 merged 2026-11-16 as `901eaad`; staging and production do not run it yet):** `@homi/ui` shell
  primitives (`BottomSheet`, `SubPageFrame`, `FilterChip`/`HeaderChip`, `SegmentedControl`, `ChoiceList`,
  `EmptyState`, `ErrorState`, the gesture hooks, the icons) and the gallery `/dev/ui` (`local`, `ci`, `staging`
  builds); `lib/ui/*` (toast, feedback, confirm, `shellState`); `features/shell/*` (`AppShell`, top bar, tab bar, view
  toggle, mini title, pull-to-refresh, `RouteSheet`, `RouteOverlay`, `SubPage`, `ToastHost`); `features/gates/*`
  (`resolveGate`, `GateRedirector`, the boot retry, `/outside`, `/no-access`, `/welcome/language`, `/welcome/city`,
  the expired and crash screens); `features/city/*`; `lib/actions/settings.ts` (`updateSettings`, the first Server
  Action); `error.tsx`, `not-found.tsx` (the catch-all throws under `<Suspense>`, AM-59), `global-error.tsx`; WP-21's
  parser keeps the whole campaign code (AM-63). The screens behind the tabs were still placeholders (only settings is left, WP-31). On `fb4a2b2`:
  app 977, `@homi/ui` 111, `@homi/i18n` 109 tests passed, `pnpm -r lint` and `pnpm -r typecheck` exit 0,
  `make ci-frontend` exit 0; Playwright
  `miniapp` (85 tests, one worker, local API) → 82 passed, 3 failed on the stub user's 120/min API limit (AM-61),
  `shell.spec.ts` alone 16 passed; the D2 integrator's full run, before the D2 review fixes → 85 passed; `frontend` and `frontend-e2e` green on the PR
  (`f12574c`, e2e 85 passed), `frontend` green on `main` after the merge (run 43888986489). Known issues KI-32 … KI-43.
- **Since WP-24 (#71 merged 2026-11-17 as `780aea9`; staging and production do not run it yet):** the search tab
  shows the feed.
  `features/feed/*`: `FeedServer` (`readFirstPage`: page one with the cookie; on an address without a city `/me` first and
  `profileCity`; `unauthorized` → `null`), `FeedScreen` (`useScreenSearchState('feed')`, the per-search refresh
  version, the scroll to the top, the lite scroll measurement on the first scroll), `feedQuery.ts` (the query and
  list key of both sides), `ListingFeed` / `useCursorFeed` (the cursor list WP-29 reuses; the hook calls
  `onForbidden()` for DEV-001, AM-68), `ListingCard`,
  `PhotoStrip` / `Photo` (the small variant, the server's `serverSmallOnly`), `FavButton`, `FeedHeader` (the chips
  in the top bar), `FewResultsNote`, `FeedEmpty`; `features/radars/{capability,subscribe}.ts` (`radarsReady = false`,
  stubs, until WP-30 wired them); `lib/actions/favorites.ts` (`setFavorite`), `lib/data/previewCache.ts`, `lib/analytics/firstContent.ts`,
  `lib/device.ts`, `lib/search/useScreenSearchState.ts` (KI-43 for the feed). Changed WP-21/WP-22 code:
  `SessionState.renewed` and the router refresh only after a sign-in of the launch (AM-66), the saved city through
  `useSyncExternalStore` and `profileCity` (AM-67);
  `@homi/ui`'s lite card size 360 px (AM-69); `GET /listings` documents a nullable `meta.next_cursor`
  (`ListingController`, `openapi.json`, `@homi/types`; AM-65); `@homi/testing/playwright` gains `stubMedia`;
  `frontend-e2e.yml` sets `NEXT_PUBLIC_CDN_URL`; one `homi` key, `feed.loading`. `RefreshProof` is deleted;
  `data.spec.ts` ran on `/ru/map` until WP-27 deleted the proof and re-hosted it on the map's read and the feed (AM-86). On `1d1c964`: app 102 files / 1402,
  `@homi/i18n` 110, `@homi/ui` 112 tests passed, `pnpm -r lint`, `pnpm -r typecheck`, `pnpm types:check` and the
  app build exit 0; backend on `9163d26` 720 passed, 4 skipped.
  On `f58cf88`: `make ci-frontend` exit 0 (app 1402, search 238, testing 95, ui 112, i18n 110, api-client 14, utils 2
  tests); `feed.spec.ts` 19 passed, csp + smoke 4 passed; every e2e file alone green in the verify run (shell after a
  `429` rerun).
  `frontend`, `frontend-e2e` (104 passed) and `backend` green on the PR (`6ae7331`); `frontend` and `backend` green on
  `main` after the merge (runs 44002675075, 44002675246). Known issues KI-44 … KI-53 (among them the local OpenAPI
  export, KI-47, and the Vitest path filter, KI-52); KI-32 counts the feed spec's share of the API limit, and KI-43
  names the feed's fix and what is left.
- **Since WP-25 (#79 merged 2026-11-17 as `f2f58cc`; staging and production do not run it yet):** the four sheet addresses render the real sheets.
  - `features/filters/*`:
    - `FiltersForm` with `FiltersFooter`: three modes; it owns the `RouteSheet`, the draft, the nested `pick=city`
      picker and the sheet's `ToastHost`;
    - seventeen sections over `sectionsFor`, plus `RoomsPicker`;
    - `QuickFilterForm`, with the server `QuickFilterPage`, which answers not-found for an unknown kind;
    - `SortList`, an own radiogroup;
    - the logic: `useDraft`, `useLiveStats` / `normalizeFlow`, `applyFilters` / `onFiltersApplied`, `formKey`,
      `newFeatures`;
    - the `…SheetRoute` glue, the only files that read `devFlags`.
  - `features/city/{CityPickerSheet,CitySheetRoute,useCityPick}`.
  - `@homi/ui`'s `IntInput` and `PriceInput`.
  - `lib/reference`: `refreshCitiesStats()` (AM-70) and `cityStats.ts` (`cityStatsOf`).
  - `lib/api/browser.ts`: `anySignal()` (KI-55, resolved).
  - Tests: `e2e/filters.spec.ts` and `e2e/city.spec.ts`.
  - On `37ffd27`, `make ci-frontend` → exit 0, with the app at 120 files / 1731 tests. End to end: city 6, filters 20
    and feed 19 passed; on `c41d07c` every related spec passed as well (KI-32 reruns). Known issue KI-54.
- **Since WP-26 (#81 merged 2026-11-17 as `95315fd`; staging and production do not run it yet):** `/listing/[number]`
  and its `photos`, `market` and `actions` children render the real listing screen in both route trees (`location`
  since WP-28: the spot map).
  - `features/listing/*`: `ListingLayer`, `ListingServer`, `ListingScreen`, `useListing` (string key `listing:<n>`,
    the merge redirect, the seen map), the hero, title row, key facts, the sections, the CTA bar with `useContact`
    (only on a tap) and `useTranslation`, the viewer (`gestures.ts`, `ZoomableImage`), the market block and sheet
    (`marketText.ts`), the actions sheet with `useListingActions`, `closeListing` and `useShareListing`.
  - `lib/actions/{listing,hidden,reports}.ts`; `lib/phone/masked.ts`; `lib/navigation/{useCloseOnce,history}`
    (`backBy`); `lib/data/useResource.ts` (`seedResource`, a render-time seed announced, an entry without data
    dropped when its last user leaves); `lib/telegram/links.ts` allows the host of `NEXT_PUBLIC_API_URL` (the stub
    call page); `@homi/ui` gained 28 icons, `prefersReducedMotion` and `BottomSheet`'s `leading`.
  - Backend: stub listings 100018–100021 and the per-m² values of 100008/100009 (contract tests).
  - Tests: `e2e/{listing-open,listing-contact,listing-actions,photo-viewer}.spec.ts`. On `fed314d`,
    `make ci-frontend` → exit 0 with the app at 153 files / 2304 tests, `composer ci:check` clean; in CI on
    `43d558a` the 18 e2e files passed in one run (180). Known issues KI-56, KI-57, KI-58.
- **Since WP-27 (#83 merged 2026-11-19 as `4e35154`; staging and production do not run it yet):** `/map` renders the
  search map on MapLibre GL; a device the engine rule sent to Leaflet saw «Карта на этом устройстве пока недоступна»
  until WP-28 replaced that state.
  - `features/map/*`: `MapScreen` (the session's engine, the lazy GL view, the pills, the note, locate,
    `MapAttribution`, the loading, empty and error states), `engine.ts` (`pickEngine`: WebGL2 for a saved `gl`,
    AM-80; with `failIfMajorPerformanceCaveat` and lite off when nothing is saved; `markGlFailed`, `warmMap`),
    `useMapPoints` and `pins` (pins, stacks, `supercluster` clusters, the spread), `camera`, `mask`, `tiles`,
    `palette`, `tilePrefetch`, `MapSelectionCard` with `useCardLayer` (DEV-013), `MapWarmup`; `gl/`: `library.ts`
    (`maplibre-gl` 6.11.2 and `pmtiles`, the worker URL, `prewarm()`), `useMapInstance`, `style.ts` (one pure
    builder, `setStyle(…, { diff: true })`), `fonts.ts`, the text-only DOM markers.
  - Basemap: the OSM raster, its tile requests with `strict-origin-when-cross-origin` (`osmTransformRequest`,
    AM-82), until a PMTiles file is hosted; the twelve Noto Sans woff2 label subsets with `OFL.txt` in
    `public/map-fonts/` (cut with fonttools in a throwaway virtual environment, AM-83).
  - Worker: `scripts/copy-maplibre-worker.mjs` (`predev`, `prebuild`) copies the worker and its shared module into
    the git-ignored `public/maplibre/<version>/`; `proxy.ts` answers `/maplibre/` with the worker's own policy from
    `lib/security/csp.ts` (`connect-src 'self' <CSP_TILE_HOSTS>`), cached as Next.js's revalidated `max-age=0`
    (AM-81).
  - Shared changes: `lib/deeplinks/{parse,launch}.ts` (`mapDebug`, `launchMapOptions()`, AM-85);
    `lib/telegram/links.ts` (the two attribution hosts); `ViewToggle`'s `onIntent`; `TopBar`'s `MapBar` on
    `useScreenSearchState("map")` (KI-43's map part done); `SearchProof` deleted and `data.spec.ts` re-hosted on the
    map's read and the feed (AM-86); the ESLint HTML-injection rule (also `setHTML`); `CSP_TILE_HOSTS` in
    `.env.example`, `frontend/playwright.config.ts` and `frontend-e2e.yml`; the guard of `@homi/testing/playwright`
    answers OSM tiles with a blank PNG (AM-84); the `homi` keys `map.empty`, `map.loading`, `map.unavailable`.
  - Backend: no change.
  - Tests: `e2e/map.spec.ts`. On `782216a`, `make ci-frontend` → exit 0 with the app at 168 files / 2608 tests;
    each of the 19 e2e files alone against a local `next start`, 198 passed; in CI on `94a414d` `frontend` (run
    44196889825) and `frontend-e2e` (run 44196889879, 198 passed) green. Known issues KI-59, KI-60.
- **Since WP-28 (#84 merged 2026-11-19 as `0ab4417`; staging and production do not run it yet):** every device gets
  a map — where GL cannot run, Leaflet shows the same pins, stacks, clusters, card, note, states and locate; the
  search area is drawn on either engine; `/listing/[number]/location` and the listing's location section show the
  spot map (the WP-20 placeholder and WP-26's `SpotMapSlot` are gone).
  - `features/map/leaflet/*`: `MapViewLeaflet`, `library.ts` (`loadLeaflet()`: `leaflet` 1.9.4,
    `leaflet.markercluster`, `protomaps-leaflet` 5.1.0 in order, for the global `L`, AM-90), `useLeafletMap` with
    `useLeafletCamera`, `listingLayer` and `useSpiderfy` (LB-APP-013), `icons.ts`, `basemap.ts`, `basemapRules.ts`
    (written layer by layer from GL's style, AM-89), `useDeferredBasemap`, `useLeafletMask`, `useMyLocation`,
    `lassoHandlers.ts`. `features/map/useBasemap.ts` holds the basemap rule and the session's vector failure for both
    engines; `markerElements.ts` moved up from `gl/`; `MapUnavailable` and `map.unavailable` removed; no attribution
    control on either engine, `MapAttribution` serves both (AM-88).
  - Drawing: the `draw=1` layer of `MapScreen` (`requestDraw()` / `consumeDrawRequest()` in `lib/ui/shellState.ts`,
    a request younger than 3 s), `lasso/polygon.ts` (the pure stroke → polygon rules) and `LassoOverlay` over
    `gl/GlLasso` and `leaflet/lassoHandlers.ts` (the deferred marker re-sync, AM-93); the finished stroke through
    `applyFilters`.
  - `features/listing/spot/*`: `SpotMap` (the mini map in `LocationSection`), `SpotMapRoute` and
    `SpotMapFullscreen` in both listing trees, `useSpotMap` (the one owner of the container, LB-APP-001),
    `spotGeometry`, the lazy `spotGL` / `spotLeaflet`; `SpotMapRoute` reads `useListingRecord()` and the listing
    layer's reported state (AM-92).
  - Shared changes: `prefetchTileUrls` in `tilePrefetch.ts` (one session cap for the list's and Leaflet's
    prefetch); `@homi/ui`'s `Maximize2`; `eslint.config.mjs` ignores the copied worker. Nothing new for the
    production track beyond WP-27's `CSP_TILE_HOSTS` (AM-91).
  - Backend: no change.
  - Tests: `e2e/{map-leaflet,map-lasso,spot-map}.spec.ts`. On `f7ba4b2`, `make ci-frontend` passed (its test step
    after one `ENOENT` on the Vitest cache, then `pnpm test` again) with the app at 183 files / 2831 tests; each of
    the 22 e2e files alone, 237 passed; in CI on `9e9587e` `frontend` (run 44254527108) and `frontend-e2e` (run
    44254527223, 237 passed) green, and `frontend` green on `main` after the merge (run 44410445948). Known issues
    KI-61, KI-62, KI-63 (two CI-only e2e flakes outside the package).
- **Since WP-29 (#85 merged 2026-11-19 as `ee5f7cd`; staging and production do not run it yet):** the saved tab's
  two lists render: `/saved` (SCR-024) and `/saved/history` (SCR-025).
  - `features/saved/*`: `server.tsx` (`readSaved`: page one with the cookie and a `renderId` drawn after `io()`;
    `FavoritesServer`, `HistoryServer`), `useSavedList` with `listKey.ts` (a new server render re-creates the list,
    AM-94; history's `seen` rule checked on the return to the list, AM-95; pulls, the top, a lost focus),
    `FavoritesScreen` and `HistoryScreen` over WP-24's `ListingFeed` (20 at a time, DEC-53; favourites drop the
    listings un-favourited or hidden in this launch, history shows every entry), `ClearHistoryButton` («Очистить»:
    a confirm, `DELETE /history`, the empty state with the success haptic and the focus).
  - `lib/actions/history.ts` (`clearHistory`); `FeedServer` exports `smallPhotosOnly`; `@homi/ui` re-exports
    `Trash`. `ListingFeed`, `useCursorFeed` and the `/bff` allow-list are unchanged.
  - Backend: no change.
  - Tests: `e2e/saved.spec.ts`. On `fcba4ca`, `make ci-frontend` → exit 0 with the app at 157 files / 2405 tests;
    each of the 19 e2e files alone against a local `next start` (the branch did not have the map specs yet), 190
    passed; in CI on `e3b24f3` (`main` with WP-27 and WP-28 merged in) `frontend` (run 44410780522) and
    `frontend-e2e` (run 44410780607, 247 passed) green. No new known issue; LB-APP-027 stays as DEV-016 decides.
- **Since WP-30 (#86 merged 2026-11-19 as `a818440`; staging and production do not run it yet):** the radar part
  of the Mini App works on stubs; where `RADAR_CREATION_ENABLED` is unset (staging and production, DEC-51) the
  radar tab shows its "soon" state and nothing sends a radar request or offers a radar.
  - `features/radars/*`: `capability.ts` (`radarsReady = true`, `useRadarsEnabled`), `useRadarsOffRedirect`;
    `normalize.ts`, `useRadars` (both lists through `/bff`), `match.ts`, `useRadarPreviews`, `radarStatus`;
    `subscribe.ts` (`runSubscribe` / `runSaveEdit` / `runRelax`, `useSubscribe()`) with `toasts.ts`; `server.tsx`
    (`readRadarTab` at request time, the cookie first, with a `renderId`, AM-96); the tab (`RadarScreen`,
    `RadarTiles`, `RadarEmptyState`, `RadarSoonState`, `RadarSweep`); the sheet (`RadarSheetRoute`, `RadarSheet`,
    `RadarStrip`, `radarReturn`); `RadarCreateSheet` and `RadarEditSheet` over `FiltersForm`; `FoundSheet`.
  - `features/nudges/*`: `NudgeHost` (mounted by `AppShell`; one slot, return banner > follow nudge > home offer;
    a polite live line), the follow nudge, the search visits (`homi-visits`), the return banner, the radar card in
    the feed (`FeedRadarCard` in `ListingFeed`'s inline slot), "shown" on the first render (LB-APP-050);
    `features/settings/{useSettings,format}` for the digest hint.
  - Shared changes: `lib/actions/{radars,surveys}.ts` with `invokeAction`; `lib/telegram/chatAccess.ts`
    (`withChatAccess` after a `409 no_chat`); `lib/api/server.ts` (`radars(query?)`, `relaxRadar(id, { code })`);
    `lib/data/useResource.ts` (`readResource`; `seedResource` aborts a read in flight; `invalidate` keeps an entry
    with data and no user as stale); `currentAddress()` (`lib/navigation/address.ts`); `routes.radarNew(q?, entry?)`
    and `routes.radarFound({ trigger })`; `write` drops `from=radar` and `rememberHref` skips it; `TabBar`, `TopBar`
    («+» only while radars are on), `RouteSheet` / `BottomSheet` `instant`; the restyled `Switch` of `@homi/ui`;
    `filtersHash` of `@homi/search`; the radar buttons of WP-24 and WP-25 wired (`FewResultsNote`, `FiltersFooter`,
    `FiltersSheetRoute`).
  - CI: `frontend-e2e.yml` gains a second run after a green first one — an API on stubs on `127.0.0.1:8081` with
    `RADAR_CREATION_ENABLED: 'false'`, checked through `GET /reference`, then the `@radars-off` tests with
    `E2E_RADARS_OFF=1` (AM-97).
  - Backend: no change.
  - Tests: `e2e/{radars,radar-subscribe,radar-forms,follow-nudge,return-nudge,feed-radar,radars-soon}.spec.ts`. On
    `0eafcf8`, `make ci-frontend` → exit 0 with the app at 181 files / 2833 tests. Locally (a second stub API with
    radars on, KI-65): every default file green before the review fixes; after them `radars.spec.ts` 31, back 11,
    boot-failure 6 and city 6 passed before the local database host went down, so the whole suite is CI's:
    `frontend` (run 44459187188) and `frontend-e2e` (run 44459187243, 350 passed, then the `@radars-off` run 14 passed) on `4abd8d0`. Known issues KI-64, KI-65, KI-66.
- **Since WP-34 (merged as #92, `5949365`, 2026-11-20; WAITING for the deploy):** the code of the rows 4, 21 – 25, 27 and 30 of
  `docs/migration/wave-1/baseline.md` is at the pin `index-CIa0Ldj2`.
  - `lib/flags.ts`: 19 flags; on by default (DEC-58) `dev010AgentMarkedToast`, `dev014TashkentDates`,
    `dev016ErrorToastOnFailure`, `dev051RentedUndo`; `dev016SuccessToastOnDestructive` (new) and the rest off.
  - `failed({ flags?, toast? })`: the heart, «Очистить» and the radar writes toast «Не получилось сохранить»; the
    contact failures and the language picker pass `toast: false` (the picker shows a `role="alert"` line).
  - `unreportListing` (`lib/actions/reports.ts`, `serverApi().unreport`) behind «Вернуть» of «Уже сдано»; the fraud
    undo reads «Показывать у меня»; the realtor toast by `agent_marked`; the realtor reason only for a phone author;
    the `homi` text `toast.reportedAgentReview` is gone.
  - `lib/ui/shellState.ts`: `useBottomMark` (`ViewToggle`, `SubPage`, `ListingCtaBar`) and `useToastPlacement`;
    `ToastHost` places the app's toast by them and follows a touch drag on a `data-toast-drag` frame.
  - Backend: no change. Tests: unit 3 501 in the app (`make ci-frontend` exit 0 on `08c07e9` plus the title fix); e2e `listing-actions.spec.ts` 20 and `feed.spec.ts` 19 passed
    each alone (KI-32 when together); `radars.spec.ts` not runnable here (KI-65).
- **Since WP-35 (merged as #93, `989d041`, 2026-11-20; WAITING for the deploy):** the code of the rows 1, 2, 11, 12, 20, 26, 31, 32 and 38 – 42 of
  `baseline.md` is at the pin.
  - `features/feed/minuteClock.ts` (`useMinute`, the minute read from the device clock, a 15 s check and
    `visibilitychange` while anything listens) and `CardAge.tsx` (`useAgeLabel`, `CardAge`): the card's age is
    `ageLabel` of `cardText.ts` from `posted.at`, the server's string on the server and in the hydration render; the
    radar strip computes it at render without listening. The author section keeps `ageText`.
  - Floor `0` / negative: «цокольный этаж» / «подвал» on the card, «Цокольный этаж» / «Подвал» tiles; `Photo` starts
    over on a new `src`; the badge tones `warn | verified | quiet | plain` (`data-badge-tone`) and the compact card's
    `ShieldCheck` (exported by `@homi/ui`); the collapsed daily-rent title is the summary alone (DEC-66).
  - `@homi/search`: `area` for every deal (DEC-62); the rule key `dev017PetsLongRentOnly` (default on; app flag of
    the same name, 20 flags, five on); `dev017TenantPetsDailyRule` governs the tenant section only; `isRoomPicked`
    counts from 1 with only `rooms_max`.
  - `@homi/i18n` money: the dollar field drops one `$`; the сум field's text has no grouping. An inactive tab is
    tinted in `styles/shell.css`; a disabled `primary` button is at opacity 0.5.
  - The listing's key-fact values wrap (hyphenated) instead of being cut off; the tab tint fades (`color 0.2s`).
  - Tests: `pnpm test` app 216 files, 3 553 tests; `make ci-frontend` exit 0 on `61fd4bf`; e2e each alone `feed` 23,
    `listing-open` 18, `filters` 22, `map` 18, `shell` 16 passed; `radars.spec.ts` not runnable here (KI-65).
- **Since WP-36 (merged as #94, `d03a34f`, 2026-11-20; WAITING for the deploy):** the code of the rows 5, 6, 8, 9, 10, 15, 17, 18, 19, 28 and 29 of
  `baseline.md` is at the pin `index-CIa0Ldj2`.
  - Listing states: `ApiError.reason` (`@homi/api-client`), `ApiFailure.reason` `"daily"` only on a `429`; the view
    `day_limit` («Лимит на сегодня», `ErrorState kind="server"`); `not_found` is the "gone" block with `SearchX`
    (exported by `@homi/ui`) and «Смотреть свежие».
  - One close of the listing layer: `close` of `ListingLayerContext`, owned by `ListingLayer` (leave 200 ms by insets,
    `animate-listing-out`; entrance `animate-listing-in` for the overlay copy; none in lite / reduced motion / after a
    swipe / for an overlay copy at depth 0; a new opening during the leave cancels it; the settle releases a refused
    step back after 1 s). Telegram's Back reaches it through `lib/navigation/backHandler.ts` (`takeOverBack`, read by
    `TelegramButtons`). `closeListing(step, close)` steps back over the sheet, then closes; on a directly loaded
    listing it keeps the single move and the replace with the feed. `leaveListingRoute()` returns `back | replace`.
  - `features/shell/FallbackClose.tsx`: the app's cross while `webApp()` is null, in `RouteOverlay` (with `onClose`)
    and in `SubPage`'s `back` slot. `SubPageFrame` holds `body.subpage-open` (locked in `layout.css`).
  - The mini chrome stays on for a listing over the `search-list` variant. `AccessReason` has `paused` (no source in
    the bot link, re-checked like the others); `noAccessStartUrl(source, number, locale)` writes `seo_en` / `seo_uz`.
  - `lib/storage.ts` has the `session` policy (`homi-launch-done`, `sessionStorage`); `lib/deeplinks/launch.ts` marks a
    shown launch listing as `<cyrb53 of the hash>:<number>` and `launchTarget` skips a marked one. `app_launch` has `tg`.
  - The spot map's boxes are `isolate` (`data-spot-map-frame`): Leaflet's panes had painted over the controls and,
    from the mini map, over the whole fullscreen map. The swipe's own jump of the fixed children is KI-67.
  - Tests: `make ci-frontend` exit 0 on `028a144` (app 217 files, 3 629 tests); e2e each alone on `5ef3961`: `listing-open` 21,
    `listing-actions` 22, `spot-map` 14, `shell` 19, `back` 11, `saved` 10, `gates` 11, `launch` 6, `photo-viewer` 6,
    `map` 18 passed (the other specs on `006cb5a`; the radar ones need radars on, KI-65).
- **WP-38 (merged in #97 `a0a618d` on 2026-11-21):** rows 13, 14, 16 and 37 of `baseline.md`.
- **WP-39 (merged in #100 `c180b0b` on 2026-11-21):** rows 44 – 54 of `baseline.md` — the leave of sheets, sub-pages and toasts on a lifeless copy (`@homi/ui` `lib/leave.ts`: `playLeave`, `useLeave`, `leaveRef`, `skipLeave`; a leave layer at the end of `body`), `RollNumber` and the app's `rollText` in the filter footers (`flowParts` of `@homi/i18n/format`), the save phases of «Сохранить» and «Включить радар» (`SaveState`, `useSavePhase`, the `confirm` option of `subscribe` and `saveEdit`), the favourite's heart and burst and the countdown ring of an action toast (`app/styles/motion.css`), the thumb of `SegmentedControl`, the release's curves (`--ease-out`, `--ease-spring`, `--ease-pop`; the chrome's springs; the market marker by transform), the survey's `moved` step and «Это всё по вашему поиску» at the end of the search feed. `e2e/motion.spec.ts` reads the copies and their animations in the browser.
- **WP-31 (merged in #101 `8d5f9be` on 2026-11-21):** the settings tab and its eight sub-pages on stubs (`features/settings/`): the screen as the layout of `/settings` with the server read of `GET /settings` and `GET /hidden` in cookie mode; theme, graphics, language and currency (`applyProfileChange.ts`: the profile's locale through `patchMe`, the locale guard switches the address in place; the currency with `router.refresh()`), quiet hours and digest (`usePresetSave`), «Вид карточек» with the two bot-message mocks and «Прислать пример в чат» (`sendCardSample`), «Скрытое» with the three returns (`unblockAuthorById`, `unhideListing`, `unhideAll`); «О приложении»; the home-screen offer in `NudgeHost` (`features/nudges/{homeScreen.ts,useHomeScreenOffer.ts,HomeScreenNudge.tsx,NudgeFrame.tsx}`); the map's points follow the feed epoch. Specs `settings`, `settings-language`, `settings-hidden`, `home-nudge`. KI-68: the stub stores no setting.
  - The feed epoch (`bumpFeedEpoch`, `features/feed/feedQuery.ts`) counts as one more pull of the search shown.
  - The long return (`features/feed/fresh.ts`, the visit tracker's `onLongReturn`): another tab re-creates the feed and
    drops its scroll memory; uncovered within 60 px of the top a silent reload; otherwise `GET /bff/listings/new` and
    the pill «Показать N новых» (`FreshPill`, under the search bar; `ArrowUp` in `@homi/ui`).
  - The scroll memory (`features/feed/feedScroll.ts`) per `FeedScreen` instance and list key; the sale switch of a
    launch listing (`features/listing/saleSwitch.ts`, `launchListing()`, `leaveListingRoute(number)`); the radar
    sheet's body and strip scrolls (`RadarReturn.via`, `stripX`, `sheetY`).
  - Tests: `make ci-frontend` exit 0 on `95289e3` (app 220 files, 3 704 tests); `e2e/feed-continuity.spec.ts` not run
    here (the local API answered `500`: database host unreachable); CI on `1330323`: e2e 392 passed + `@radars-off` 14.
- **WP-37 (merged in #102 `820ff97` on 2026-11-21):** the map's cut note («На карте — N самых свежих. Остальные — в списке», from `with_point`; `mapCounts` → `{ shown, cut, missing }`), `MapViewBoundary` (a render error of either view shows the error pill with «Повторить» inside the map, reported as `render`), and the camera memory of the launch (`rememberCamera` / `recallCamera` in `features/map/camera.ts`, one per engine and search; the views skip the first fit for the restored search). Baseline rows 33 – 35 closed.
- **WP-32 (merged in #103 `78722b8` on 2026-11-21):** the journal (`lib/analytics/journal.ts`: `track()` → `POST /bff/events`, queued until the session is ready), the error reports (`lib/errors/{report,sanitize,global}.ts`, installed by `instrumentation-client.ts`), `POST /bff/boot-error`, the full screen-name table (`screenNameOf`), `ScreenTracker`, `AnalyticsBoot`, `useScreenLayer` and the PostHog loader (`lib/analytics/posthog.ts`; no PostHog code without `NEXT_PUBLIC_POSTHOG_KEY`/`_HOST`). The `@analytics` e2e run (`E2E_ANALYTICS=1`) is a step of the existing e2e job (DEC-98). KI-69.
- **WP-80 (merged in #104 `984c9e8` on 2026-11-21):** the owner cabinet's contract on stubs — 18 pairs (`/owner/*` and `POST /listings/{number}/contact-request`, 59 in all), the owner fields of the card and the map point, `owner` of `GET /me`, `owner_enabled` and the owner limits of `GET /reference`; the content writes answer `403 owner_disabled` while `OWNER_CABINET_ENABLED` is off (`config/owner.php`, DEC-81; `.env.example` keys in #105). Stub native listings `10000001` … `10000008`, two at each of the four addresses of the default search.
- **WP-81 (merged #107 ee33352):** the owner form on stubs (`features/owner/`): `/owner/new` and `/owner/<id>` with `place`, `phone`, `mode` and `done` in both trees (standalone and `@overlay/(.)owner`), the questionnaire with its autosave controller (`form/autosave.ts`, the server's bounds), photos over XHR to `/bff/owner/listings/{id}/photos` (`CSP_PRIVATE_MEDIA_HOSTS`), the place picker on both engines, demand and usual price, the phone step with `tg.requestContact()` and the poll, the contact mode, publish and the done step; the launch links `owner_new`, `owner-new`, `?owner=new`, `o_<id>`; the events `owner_place_set`, `owner_place_autofill`, `owner_mascot_tap` (24 in the journal); the `@owner-off` e2e run with `@radars-off`; the owner dictionary from `import-legacy.mjs --owner`.
- **WP-82 (merged #108 2b5736c, #109 fd20d1a):** «Мои объявления», «Отклики», the owner panel, the signals, the invitations and the survey's landlord block on stubs. **WP-83 (merged #110 4aa44fb):** the seeker's request sheet `/listing/<n>/contact`, the bar's request states, the owner chip and sheet `/listing/<n>/owner`, the owner sections, `c_<number>`.
- **WP-33 part 1 (merged #111 61d78c6):** Playwright projects `miniapp-cookie` (every spec) and `miniapp-header` (every test that names no mode, DEC-101); the other clients' projects only with `E2E_FULL=1` (manual run, DEC-100). `@homi/testing` `modes.ts` checks the session mode, console errors, CSP violations and missing messages after every passed test; `setScenario`/`withScenario`; `app/scripts/check-bundle.mjs` (`make bundle-check`, a CI step). Verified: local strict run 566 passed, `@radars-off` 20.
- **WP-33 part 2 (merged #112 27142e3):** `e2e/support/pages.ts` (the list of addresses with the scenario each needs), `e2e/coverage/{routes,render,version-gates,brand}.spec.ts`, a screen annotation on every describe, and `app/scripts/e2e-coverage.mjs` with its CI step "Screens without an end-to-end test" (`.github/workflows/frontend-e2e.yml`).
- **WP-33 part 3 (merged #113 a9e8955):** the eight journeys in `e2e/journeys/` (`first-launch`, `deep-link`, `search-to-radar`, `moderation`, `locale-currency`, `session-expiry`, `source-unavailable`, `demo-marker`), tagged `@journey` and run by both pull-request projects. CI of #113: `gh pr checks 113` → `ci` pass, `e2e` pass (runs 45002838031 and 45002837960). Reported in #113, not re-run: the full local strict run 919 passed in 25.3 min, `@radars-off` 20, `@analytics` 8.
- **WP-40's Mini App side (merged #124 `a987ecd`):** `lib/api/forwarded.ts` — every server-side API call forwards
  the incoming `X-Forwarded-For` (`publicApi()`, a cached shared read, forwards none); `/bff/session` passes a `429`
  through with `Retry-After` and the boot retry waits once for it (KI-37 resolved); `frontend-e2e.yml` and
  `scripts/dev/e2e-local.sh` boot the API with `APP_ENV=local`, `SOURCES_NATIVE_STUBS=true`, `ACCESS_MODE=open`, and
  the e2e job also runs on the backend's code (DEC-108).
- **WP-33 part 4 (merged #121 a27b277):** the `perf` project (only with `E2E_FULL=1`), `e2e/perf/{startup,chunks,scroll}.spec.ts` (`@budget` rows 3–6 in both PR projects, `@analytics` row 4 with a key, `@perf` rows 1, 2, 7–10), `e2e/support/perf.ts`, `app/perf-budgets.json` (rows 7–9 `provisional`, DEC-103), `app/scripts/check-budgets.mjs` (CI steps after the e2e run and the analytics run; `make perf`), `docs/testing/wave-1-telegram-pass.md` (empty). `MapWarmup` waits for the list's first content (`FIRST_CONTENT_WAIT_MS` 8 s in `lib/analytics/firstContent.ts`) before its 2.5 s. Verified locally: `make perf` → 24 passed, all rows within limits; `chunks.spec.ts --repeat-each 10` → 80 passed. CI of #121: `e2e` 927 passed, budget rows 3–6 at 0 (run 45107265874). The `perf` project has not run on GitHub's runner yet (DEC-103).
- **WP-61 (landing, `frontend/landing`):** A1 #242, A2 #245, B1 #250, B2 #255 (merge `78f76d94`, 2026-12-19: the live map in the phone, D37–D44) and C #256 (merge `913a6e4a`, 2026-12-19: the sections, the showcase with `app/api/showcase`, the privacy and owners' pages behind `owner_enabled`, `SiteAnalytics`, the 47 parity scenarios `e2e/parity.spec.ts`, D45–D58) merged; not deployed. Status `WAITING` in the queue (production track: hosts, env keys, deploy, Lighthouse and the checklist; product owner: owners' texts, `faq.a8`; WP-70: the privacy texts' legal review). The Mini App links the landing's owners' and privacy pages from its new `NEXT_PUBLIC_SITE_URL` (https only). New landing env keys: `NEXT_PUBLIC_LLM_VENDOR`, `NEXT_PUBLIC_TRANSCRIPTION_VENDOR`. Verified for #256: `gh pr checks 256` → `ci` pass, `e2e` pass (35m9s).
- `next.config.ts`: next-intl plugin (WP-20); `allowedDevOrigins` for the `.homi.loc` hosts; `images.remotePatterns` for `cdn.homi.loc`, `cdn.staging.homi.uz`, `cdn.homi.uz`. `.env.example` per app; `.env.local` present locally.

## Infrastructure
- Local (ADR-0008 + ADR-0012), **working on the first developer's machine** as of 2026-11-08: six `*.homi.loc` hosts in `/etc/hosts`; mkcert cert (valid to 2029-02-08) trusted by the system keychain; Homebrew nginx vhosts symlinked from `infra/local/nginx/`; nginx started by hand (`sudo nginx`, never `brew services` — KI-13); php-fpm :9000, PostgreSQL :5432, Redis :6379 as brew services; Horizon + Next dev servers via `make dev-start`; media on disk behind `cdn.homi.loc` (no local MinIO). `make dev-check` → 24 PASS / 0 WARN / 0 FAIL; HMR WebSocket (`/_next/hmr`) upgrades through nginx.
- Local database (2026-12-12): `backend/.env` points at `homi` on `127.0.0.1` (Homebrew PostgreSQL 18.7, PostGIS available); `php artisan migrate` applied every migration incl. `llm_calls` (`migrate:status` → none pending). Before (2026-12-10): `homi_db` on the LAN DB host (Debian 13, PostgreSQL 19 cluster on 5432, other projects' databases beside it; `php artisan config:show database.connections.pgsql`; role `homi_db` without superuser). PostGIS 3.7.0 created by `postgres` on 2026-12-10; every migration applied (`make dev-check` → "no pending migrations"); dump before PostGIS on the host in `/var/backups/homi/`. Test databases `homi_test` on `127.0.0.1`.
- Second developer's machine: `make dev-setup` end-to-end on a clean clone done in T0 (PR #7, 2026-11-09; `docs/testing/verification-log.md`). A fresh Homebrew nginx lacks the `sites-available`/`sites-enabled` layout `scripts/dev/nginx.sh` expects — manual step in `docs/handoff/setup.md` B1. On 2026-11-16 the shared nginx lost its `~/Documents` access after a reload (KI-31); `make dev-nginx-restart` from Terminal restored it, and `make dev-check` → `dev:check OK (0 warning(s))`, 24 PASS, on `main` = `59a34ad`.
- Local tooling since #63/#64: `dev-check` follows redirects on the three Next hosts (the app's `/` → `/ru`, KI-30); `scripts/dev/nginx.sh` has `start`, `stop` (waits, TERM after 10 s), `restart` and `reload` as separate commands, signals only the root master, and reports "Operation not permitted" with the restart hint; `make dev-nginx-restart`.
- Local tooling since 2026-11-21 (branch `chore/pipeline-speed`): `scripts/dev/e2e-local.sh [playwright arguments]` runs Playwright against an API of its own on stubs, as the CI job does (`php -S`, a temporary SQLite database, the array cache; no nginx, no database of `backend/.env`) — run on this machine while the shared local API answered `500`: `smoke.spec.ts` + `session.spec.ts` → 9 passed in 25 s. Since #271 (2026-12-24) it sets `MEDIA_PUBLIC_URL` and `APP_URL` itself, and its `E2E_RADARS_OFF=1` run takes the port after `HOMI_E2E_API_PORT`, because the landing's build cache keeps an API's answers by its address. `scripts/audit/session_audit.py` splits the wall clock of the Claude Code sessions into model, tools and the kinds of waiting, from the local transcripts (`--gh` adds merged pull requests and CI runs); run on the window 2026-11-19T22:14:56Z … 2026-11-20T22:14:56Z.
- Staging/production (production track, 2026-11-09): PostgreSQL 18.6 on `5.45.127.98` has `homi_db` (production) and `homi_staging_db` (staging) with same-named owner roles, reachable only from the app host `159.253.19.121` (`pg_hba` + ufw + nftables), `DB_SSLMODE=disable` by the developer's decision — verified with `psql` and PHP PDO from `159.253.19.121`. The app host (Debian 12) already runs nginx, PHP 8.5.12 (`pdo_pgsql`, `redis`, `imagick`) and a shared Redis for other projects; PostGIS is not installed on the DB host. **Production is live on `159.253.19.121` since 2026-11-09**: `/var/www/homi.uz` (git, read-only deploy key) at `main`, Laravel API `https://api.homi.uz` and webhook host `https://hook.homi.uz` over php8.5-fpm, Next SSR `https://homi.uz`, `app.`, `arm.` as systemd units on `127.0.0.1:3100–3102`, Horizon as a systemd unit (Redis DB 3/4), Let's Encrypt certificates to 2027-02-06 — all verified from outside (`production-notes.md` §4). **Staging is live on the same host** since 2026-11-09: `/var/www/staging.homi.uz` at `main`, `*.staging.homi.uz` (five hosts, all `noindex`), Next SSR on `127.0.0.1:3200–3202`, `horizon-homi-staging`, database `homi_staging_db`, Redis DB 5/6. Deploys run with `homi-deploy <production|staging>`. The script is in `infra/production/bin/` and installed as `/usr/local/sbin/homi-deploy`. On 2026-11-09 staging ran a full repeat deploy plus a rollback and a forward deploy through it; production has had dry runs only (`production-notes.md` §3c). Not yet: bot tokens/webhooks (both environments), MinIO buckets + `cdn.*` DNS (still → app host), backups, atomic releases. Copies of the vhosts/units: `infra/production/`; runbook `docs/infrastructure/deployment.md`; log `docs/ai/reports/production-notes.md`.
- The application host has PHP 8.6.1, CLI and FPM (read on 2026-12-24, nothing changed); HOMI's vhosts there still use the PHP 8.5 socket. The way to `main` is the runbook "First deploy of Wave 1" in `docs/infrastructure/deployment.md` (on `infra/launch-servers`, not executed).
- Telegram: three bots exist (dev/staging `@shaharbot`/prod `@homiuzbot`, DEC-144); support is the ordinary account `@homisupport`, the support bot of WP-59 stays off at the launch (DEC-142); tokens not in repo; no webhook registered by us. The webhook pipeline (WP-50), the bot core (WP-51), `/start` and the commands (WP-52) and the listing cards (WP-53) are on `main`, not deployed.

## AI tooling (Phase 4 in progress)
- Claude Code 2.1.319; Agent models sonnet/opus/haiku/fable. codex 0.167, gemini 0.67, grok 1.0.70 present. Codex: root `AGENTS.md` (2026-11-09) is loaded and the 37 skills in `.agents/skills` are listed (`codex debug prompt-input`); Boost MCP for Codex is a user-level `codex mcp add` (`docs/handoff/environment.md` §4), not committed. Gemini/Grok not configured (waiting).
- Laravel Boost 2.10.4 MCP: root `.mcp.json` runs `php backend/artisan boost:mcp` (project scope); the server answers `initialize` + `tools/list` (9 tools), also with the absolute artisan path from another directory. Claude Code asks each user to approve the project server once (`claude mcp list` → "Pending approval" on 2026-11-09). Sessions must start at the repository root.
- One knowledge base: canonical skills in `.ai/skills/` (19 vendored third-party skills + HOMI's own `save-session`, `SOURCES.md`), `backend/.ai → ../.ai`, `backend/boost.json` tracked (every skill must be listed there), `config/boost.php` agent paths; `php artisan boost:update` (`make ai-sync`) regenerates gitignored `.claude/skills` (37 = 17 official + 20 symlinks), `.agents/skills`, `.grok/skills`. Claude Code discovers the root skills.
- Guard rails: committed `.claude/settings.json` (permissions allow/ask/deny, `worktree.baseRef: head`) wires `.ai/hooks/guard_paths.py` (PreToolUse: reference codebases read-only; `envprod*`, `key.md`, private keys and reference `.env*` never printed; HOMI's own local `.env*` readable, edits ask — ADR-0022, #205), `session_context.py` (SessionStart: handoff + next AM/KI numbers), `format_on_edit.py` (PostToolUse: Pint / eslint / vp fmt). `make ai-hooks-test` → 58 tests OK (2026-12-12); CI `tooling.yml`. `.ai/local.env` exists on both developer machines (gitignored). The guard has no key for the legacy kvadro² checkout (`KVADRO_ROOT`, KI-26).
- External models (2026-12-19, #254): `scripts/ai/routing.json` has the provider `codex-astra` (`gpt-6.3-astra`), in no chain, picked with `--provider codex-astra`; `codex` is `gpt-6.2-sol`. A quota hit is remembered in `~/.ai-run/state.json`; after an account switch `python3 scripts/ai/run.py provider <name> reset` clears it.
- Subagents: `.ai/agents/` (`reference-reader`, `telegram-bot-engineer`, `intake-pipeline-engineer`, `listing-matching-engineer`, `postgis-geo-engineer`, `security-reviewer`), loaded through `.claude/agents → ../.ai/agents`.
- Not yet: `GEMINI.md`, `.ai/{rules,tasks}`, hook adapters for other agents (Codex has no guard — `AGENTS.md` hard rules only), plugins (`php-lsp`, `security-guidance`, `hookify`, `claude-md-management`), Codex/Gemini/Grok smoke tests, remaining marketing skills — waiting for the developer (`docs/ai/reports/phase-4-plan.md`).

## Collectors (outside this repo, read-only)
- `telegram.uz`: Laravel 13 + MadelineProto, PostgreSQL, stores listings/phones(HMAC)/photos, public API `/api/public/v1/listings` (tokens `tk_live_*`); rules + an Anthropic LLM; no push into HOMI, production use not confirmed. `geo.uz`: not a housing source (elmarket). `datahub.uz`: dedup/canon platform, intake not built, no consumer API. None of them mentions kvadro. ADR-0009's push model is not backed by any collector yet (AM-44; reported by `reference-reader` 2026-11-09, not re-run).

## kvadro² (the legacy product being migrated)
- Legacy sources: SVN checkout `kvadro.uz` (`KVADRO_ROOT` in `.ai/local.env`), read-only. The guard hook protects it by key and by folder name since PR #29 (merged 2026-11-14, KI-26). Since PR #37 (WP-02, merged 2026-11-15) the audit describes legacy release `index-DY_DH7h-.js` (`demo/app` SVN r27, `docs/migration/wave-1/baseline.md`); since its intake (#88, 2026-11-19) `index-BnFvC-Ft.js` (SVN r29: the card style, `card_style` and `POST /settings/card-sample` on stubs); since the intake of `index-CBlEKxdL.js` (2026-11-19) that release (SVN r31: the owner cabinet «Сдать квартиру» and the contact request to an owner are in the audit only — HOMI has no code and no contract for them yet; the merged code that is behind the pin is listed in `baseline.md`). Since the intake of `index-CIa0Ldj2.js` (2026-11-19, #90) the audit describes that release (source at SVN r33, the state of the checkout): the contract changes of the release are on stubs (41 pairs), the developer's eleven answers are DEC-58 … DEC-68, and the merged screens behind the pin are listed in `baseline.md` for the catch-up packages WP-34 … WP-38. Since the intake of `index-YX9bFVws.js` (2026-11-20, #95 `3f9baa0`; source at SVN r38) the audit describes that release: no contract change, DEC-89 … DEC-94, and the catch-up package WP-39 (rows 44 – 54). Since the intake of `index-BWBs2Kjq.js` (2026-12-03, with `index-D95lzbQ1.js`, `index-K96obfF-.js` and `index-B8IA72mi.js`; source at SVN r47) the audit describes that release: no stub or contract change in the intake, DEC-118 … DEC-120, and the catch-up package WP-90 (rows 56 – 63), which adds HOMI's public `POST /no-access` (verified by `initData`, DEC-118); the server's price check is WP-84's (DEC-119). Since the intake of `index-BUU2_cHg.js` (2026-12-10; source at SVN r50) the audit describes that release (the step «Уточним радар» before a radar of 15 or more listings a day, two journal events): no stub or contract change in the intake, DEC-129 … DEC-134 (the six open points of WP-65, each as recommended), and the catch-up package WP-65 (rows 65 – 68; row 69, the texts, closed by the re-import), which adds the two event names to the action log's catalogue and the stub scenario `flow_noisy`. The 2026-12-16 intake pins the Mini App at `index-Bu4n8zm5.js` (SVN r52, live GL recovery and the Android pre-SDK callback, WP-91, rows 70–73, no API contract change). The 2026-12-24 intake pins it at `index-iUBzVnPW.js` (SVN r53: the share strip of the listing screen, its events, the source `share_bot`, the greeting launch; WP-93, `TODO`). Since the intake of `index-BQ21TiYL.js` (2026-12-24; source at SVN r54) the audit describes that release (who placed a listing instead of «Проверенный хозяин», the deposit note, the check before a publication, the news launch; WP-94, in progress, rows 78–83). Since the intake of `index-cC-e-lty.js` (2026-12-25; source at SVN r61) it describes that release (the refusal of a new owner listing, the received video, the question in the bot; WP-95, rows 84–86). The legacy landing has its own pin (`baseline.md`, "The landing pin"): since the landing intake (#96, `efa4f9b`, 2026-11-20) `03b` described landing release `d9bbbc696337` (2026-11-19, landing r37), with DEC-95 … DEC-97 and the new WP-62; since the landing intake of 2026-12-03 it describes `d82e3a08283c` (2026-12-01, landing r46: the call to owners, Meta ads in the privacy text, the structured data's logo and profiles), with DEC-121 … DEC-124 (the owners' page, from a copy of legacy's or HOMI's own, and the call while the cabinet is on; Meta ads as the new WP-63 behind `META_ADS_ENABLED`; legacy's figures ×11 and 40 %); no contract change. The checkout holds the Mini App rebuilt from the production bundle, the landing and SEO pages, and docs. The legacy backend (Python/FastAPI) and its PostgreSQL/PostGIS database are not available.
- The audit and plan are in `docs/migration/` on `main` (start: `22-agent-handoff.md`); the merged packages are in the queue `docs/migration/wave-1/README.md`.
- Course decided by the developer on 2026-11-14 (PR #25, merged 2026-11-14): HOMI ships a new product under its own bot and brand instead of taking over the legacy bot, hosts and users; the frontend talks only to `/api/v1`; each method answers from a stub, from legacy through a service key, or from HOMI's own code. Strategy `docs/migration/24-three-wave-strategy.md`, plan `25-wave-1-plan.md`, queue `docs/migration/wave-1/README.md` (45 work packages including the support bot WP-59 at first; 50 with the catch-up packages WP-34 … WP-38 of #90 60 with the owner cabinet's WP-80 … WP-89 of #91, whose code is not started, and 61 with WP-39 on the intake branch of `index-YX9bFVws`; WP-00, WP-01 and WP-02 merged and `WAITING` (deploy; ADR acceptance; the operator request is not sent); WP-03 merged (#39, 2026-11-15) and `WAITING` for the deploy: the confirmed packages, the test tooling and the backend `pgsql` test group (`backend/tests/Pgsql`, `make test-pgsql`) are on `main`; the rest not started; 45 specifications `wave-1/WP-NN-*.md`, decisions DEC-31 … DEC-56, drafted by subagents, then read in full against the code and each other in a verification pass), answers `docs/migration/decisions/2026-11-14-developer-answers.md`.
- Not existing yet: the service key and its contract, the dump and schema, any `/api/v1` product method, the bot handlers, the landing. `frontend/app` renders the Wave 1 screens on stubs except settings, which is still a WP-20 placeholder until WP-31.

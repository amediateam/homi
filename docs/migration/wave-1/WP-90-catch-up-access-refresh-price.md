# WP-90 — Catch-up: the no-access report, the tab refresh and the pull, the price check, the radar card, stale chunks

| Field | Value |
| ----- | ----- |
| Stage | B (the Mini App), with one public API method |
| Status | WAITING (merged; the production track: the deploy, see Handoff) |
| Depends on | intake `index-BWBs2Kjq` (`baseline.md`, rows 56 – 64); WP-47 (the action log), WP-39 (the save phases), WP-81 (the owner form) — all merged. The queue's place: right after the intake, before WP-84 (DEC-120) |
| Size | about 800 changed lines with tests, M (the integrator's estimate: the no-access method and report about 260, the tab refresh and the pull about 260, the price check about 120, the radar card about 60, the stale-chunk guard about 120, the PostHog filter about 30) |
| Behaviour reference | `03` §1.9, §2 (SCR-003, SCR-006, SCR-010, SCR-047, SCR-052), §3.3, §3.4, §4 (BR-APP-122 … BR-APP-128); `08` API-056; `09` DEV-068, DEV-069; `wave-1/baseline.md`, built code behind the pin, rows 56 – 63; the four sync reports under `$KVADRO_ROOT/demo/app/docs/releases/` (2026-11-22 … 2026-12-02) |
| Needs from the production track | the regular deploy with one new public route (`POST /api/v1/no-access`, no migration, no new environment key of the API); `NEXT_DEPLOYMENT_ID` set at the Mini App's build, a value per deploy (the git SHA), so a client of the old build reloads on its next navigation; then the manual checks inside Telegram on staging that the acceptance checklist names |

## Goal

The built Mini App behaves as the pinned release `index-BWBs2Kjq.js`. The no-access screen puts the bot first and
reports its show and each button to HOMI's action log; a tap on the active tab at the top refreshes it with the
spinner, and the pull moves as legacy's new one; «Включить радар» on the feed's radar card goes spinner → tick; the
owner form refuses an implausible rent with a hint; a chunk lost to a deploy reloads the page once; PostHog drops
«ResizeObserver loop».

## Scope

In (paths under `frontend/app/` unless they start with `frontend/packages/` or `backend/`; sizes are estimates):

- Rows 56, 57, about 260 lines: the button order; the public method `POST /no-access` and the client's report
  (BR-APP-122, DEC-118).
- Rows 58, 59, about 260: the refresh by a tap on the active tab; the pull's new motion; the 6 s cap of the feed's and
  the saved lists' wait (BR-APP-123, BR-APP-124).
- Row 60, about 60: the radar card's save phases (BR-APP-126).
- Row 61, about 120: the owner form's price check on the client (BR-APP-125, DEC-119).
- Row 62, about 120: the reload after a lost chunk (BR-APP-127).
- Row 63, about 30: the PostHog filter (BR-APP-128).

Out:

- The server's price check at publish: WP-84 (DEC-119), with the same thresholds.
- Legacy's `409 {"detail":"duplicate"}`: HOMI's contract already answers `kind: existing` or `reactivated` and
  `409 radar_duplicate` (WP-45, WP-30); nothing changes.
- Legacy's build-tool fix of `import()` and `.then`, and the Leaflet race of the mini map (`03` LB-APP-001): Vite
  only, and HOMI's spot map has one owner of its container (WP-28).
- Any dedup or rate rule of the `shown` report beyond the method's limiter: legacy's question (`02` Q-API-091) is open;
  HOMI stores what comes.

## Decisions that bind this package

- DEC-118: the no-access report is an event `no_access` of HOMI's action log, delivered by a public method
  `POST /no-access` that verifies the launch's `initData` as the sign-in does, is rate-limited and needs no token (a
  refused sign-in issues none); every reason, `blocked` and `paused` included. WP-40's token model is unchanged.
- DEC-119: the client refuses an implausible rent as legacy does; the server's check is WP-84's.
- DEC-120: this package comes right after the intake, before WP-84.
- DEC-93 (as applied by WP-39): motion is ported as legacy has it; lite graphics and reduced motion follow legacy.

## Design

### No-access screen (rows 56, 57)

- `features/gates/accessReason.ts` `noAccessView()`: the rows are the main row («Перейти в бота» or «Вернуться в
  бот»), then the post, then support. The haptics stay (medium for the bot, light for the others, TMA-025).
- The client's report, `features/gates/noAccessReport.ts`: `reportNoAccess(action, reason, source)` posts
  `{ init_data, action, reason, source }` to `POST /bff/no-access` with `keepalive: true` and ignores every failure.
  `init_data` is `tg.initData()`; nothing is sent when it is empty (outside Telegram). `source` is the launch source as
  it came (`parseLaunch(…).source` of `lib/deeplinks/parse.ts`), also for `blocked` and `paused`, where the bot link
  drops it; `reason` is the screen's reason (`accessReason()` already brings an unknown one to `private`).
- `NoAccessScreen` sends `shown` once per mount, on the first render at which the session's status is `denied` and
  the reason is known (the screen can mount while the sign-in still runs), in an effect that stands before any other
  of the screen's effects; a reason changed by a re-check sends no second `shown`. It sends `to_bot` / `back`, `post` or `support` in each button's handler after the haptic and before the link opens or
  the app closes. The report does not go through `track()`: the journal stays closed on `denied` (WP-32).
- The BFF: `app/bff/no-access/route.ts`, a route of its own, so `no-access` joins `BFF_RESERVED` of
  `lib/api/bffAllowList.ts` beside `boot-error` and `session` (not `BFF_WRITES`, the session pass-through). It copies
  `boot-error`'s same-origin check, JSON content type and 2 KB body cap, forwards the body to `POST /api/v1/no-access`
  with `forwardedForHeaders()` of `lib/api/forwarded.ts` as the session exchange does, without a session, and
  answers `204` whatever the API answered (the report is fire-and-forget; an API error is a server log line, never
  shown to the client).
- The API, in the public `v1` group of `backend/routes/api.php`: `POST /no-access`, named `no-access.store`, throttled
  by `throttle:v1-no-access` per address on the route and, inside the controller after the lookup, per user under
  the key `no-access:user:<users.id>`, as the sign-in's `auth` limits are split (`RateLimits::DEFAULTS` of
  `app/Services/Access/RateLimits.php` and the comment of `config/rate_limits.php` gain `no_access.per_address` 20 and
  `no_access.per_user` 30 a minute; the user's excess is answered `204` and dropped, as `events`'). `StoreNoAccessRequest`:
  `init_data` required string read from the JSON body only and at most the sign-in's length cap (as
  `TelegramSignInRequest::validationData()`), `action` in `shown`, `to_bot`, `back`, `post`, `support`; `reason` in `private`, `invite`,
  `full`, `blocked`, `join`, `paused`; `source` nullable string of at most 64 characters, `[a-z0-9_-]` only.
  `NoAccessController` verifies `init_data` with `TelegramInitDataVerifier` (a bad or expired value answers as the
  sign-in does, `401 invalid_init_data` / `auth_expired`), does not count an exchange and creates no user: it
  finds the user by `telegram_user_id`; a user that does not exist (the screen shows only after a refused sign-in,
  which creates the user) is answered `204` and nothing is written. A user whom `AccessGate::peek()` grants (not
  `decide()`, which can take a seat) is answered `204` and nothing is written, so a granted user cannot file reports
  with a reason of their choosing. Otherwise it writes `ActionLogger::record($user, ActionChannel::App, 'no_access',
  [...])` and answers `204`. The value of `init_data` never reaches a log, the
  action log or Telescope (as the sign-in's, WP-40).
- The event catalogue (`backend/config/analytics.php`): `no_access` with `action` and `reason` as enums and `source`
  as a string of 64, and `no_access` joins `server_only`: `POST /events` accepts any catalogued name that is not
  server-only, so without it a signed-in user could write forged `no_access` rows, which `forward_to_posthog` would
  also send on. The retention registry has nothing new: the event lives in the action log under its rules.
- The contract: `composer openapi:export`, then `pnpm types:generate`; `docs/api/README.md` gains the method in its
  table (public, no ability). The `/api/v1` route list grows by one.

### Refresh by a tap on the active tab (row 58)

- `features/shell/TabBar.tsx`, on the active tab: in the radar-return mode of WP-30 the press ends that mode as built
  (a navigation, which reads the search again) and does not kick; legacy clears the mode and then refreshes, with
  the same result. Otherwise, when `window.scrollY < 2`, no layer covers the tab (the rule of
  `pullAllowedAt()` without its map and settings exclusions: a root tab, no sheet, overlay or sub-page), the search
  shows as a list and the tab is not «Настройки» under «Мои объявления», the tap asks the shell for a refresh
  (`kickRefresh()` of `lib/ui/shellState.ts`) and does not scroll. Otherwise it scrolls to the top as built.
- `usePullToRefresh` answers a kick as a released pull past the trigger: the indicator comes in from rest to the
  spinner, then the refresh runs as below. A kick while a refresh runs is ignored. The kick's listener is attached
  apart from the touch listeners, whenever a handler is registered for the current address; the touch listeners keep
  `pullAllowedAt()` (`usePullToRefresh.ts:37`, `:63-67`), so «Настройки» takes the kick but still no pull (legacy's
  `kickAlways`).
- «Настройки» registers a refresh handler (`features/settings/SettingsScreen.tsx`) that re-reads what the tab reads
  (`router.refresh()` of its server part and its client resources) and resolves at once, as legacy's version
  counter waits for nothing (`03` BR-APP-124): the spinner holds its minimum and the re-read lands while it turns.

### The pull's motion (row 59)

- Poses written on the indicator: pulled `px` — `translate(-50%, px - rest)`, `rotate(progress × 180°)`,
  `scale(0.6 + 0.4 × progress)`, opacity 1 past 4 px (progress = `min(px / PULL_TRIGGER_PX, 1)`).
- Released short of the trigger: back to rest in `PULL_SETTLE_MS = 340` on the spring curve
  `linear(0 0%, 0.021 4%, …, 1 100%)` (legacy's 27 stops), opacity in 204 ms; where `CSS.supports` refuses
  `linear()`, `var(--ease-out)`.
- Released past it (or kicked): the indicator settles to the spinner position in 340 ms from the arrow's current
  angle (`readRotation`), the spinner turns, and the refresh starts two animation frames later. The spinner holds at
  least `PULL_SETTLE_MS + PULL_MIN_SPIN_MS`: `PULL_MIN_SPIN_MS` becomes 450 (was 700), counted from the end of the
  settle, so 790 ms from the release or the kick; then it leaves in
  `PULL_EXIT_MS = 260` (transform and opacity, shrinking). `will-change: transform, opacity` on the indicator.
- Under `prefers-reduced-motion` the transitions are dropped as built (motion.css); in lite graphics the motion plays,
  as legacy has no lite rule here.
- The wait of the search feed and of «Сохранённые» / «Смотрели» (`FeedScreen.tsx`, `useSavedList.ts`) ends on the
  re-created list's first page or after `REFRESH_WAIT_MS = 6000`, whichever comes first; a later first page settles
  nothing more. The radar tab's wait stays as built.

### The radar card (row 60)

`features/nudges/FeedRadarCard.tsx`: for a custom search, «Включить радар» takes `useSavePhase()` of `@homi/ui`
(WP-39): busy at the tap, the button `disabled` outside `idle` and wrapped in `SaveState`; it awaits
`subscribe(filters, "feed", undefined, { confirm })`. `present()` of `subscribe.ts` calls `confirm` only after a
success with the success haptic (a new radar), so the card returns to `idle` whenever `confirm` did not run: `ok:
false` (an error, the chat-access flow declined) and `kind: existing` (`ok: true`, «…уже включён», no haptic). Legacy
keeps the button busy in that last case until the card unmounts (`03` BR-APP-126, inferred); HOMI returns it, since
the card hides only once the radar list holds the search. A second tap while busy does nothing; nothing touches the
phase after unmount. A non-custom search keeps opening the radar sheet, with no phase.

### The price check (row 61)

- `features/owner/form/rules.ts`: `priceIssue(price, currency)` → `"sum" | "sale" | "range" | null` with legacy's
  table — `USD`: ≥ 1 000 000 `sum`, ≥ 10 000 `sale`, < 10 `range`; `UZS`: ≥ 120 000 000 or 10 000 … 99 999 `sale`,
  < 10 000 `range`; the upper `range` bounds `USD` 50 000 and `UZS` 500 000 000 kept as legacy has them (never reached).
  `missingParts()` lists `price` when `priceIssue()` is not `null`.
- `features/owner/form/PriceSection.tsx`: the hint `own.priceSum` / `own.priceSale` / `own.priceRange` under the
  field, `role="alert"`, the field invalid, by legacy's focus rule — while the field has focus only `sum` and `sale`
  in dollars show; after it loses focus, or once «Дальше» has asked for the missing parts, any.
- The draft's autosave still sends any price (legacy's `PATCH`); only «Дальше» and publish are held. A published
  listing's live edit with an implausible price is refused by WP-84 (`422 validation_failed` naming `price`), which
  the form already shows as a highlighted field (WP-81).
- The thresholds are one exported table, so WP-84's server rule can be checked against the same numbers (its test
  copies them).

### Stale chunks (row 62)

- `next.config.ts`: Next reads `NEXT_DEPLOYMENT_ID` at build (`node_modules/next/dist/docs/app/api-reference/config/
  next-config-js/deploymentId.md` of Next 16.5); nothing to set in the config. A client of an older build then gets a
  full reload on its next navigation instead of a client-side one.
- `lib/errors/staleChunk.ts`: `isChunkLoadError(error)` for the failure shapes of a lazy chunk in Next 16.5 with
  Turbopack (read from `node_modules/next/dist` during the package and pinned by a unit test), `claimStaleReload(now,
  storage)` (allowed when 60 s have passed since the last one, stored in `sessionStorage` `homi-stale-reload` before
  the reload; with no storage, or when reading or writing it throws, it is refused — no reload, so a page can never
  loop). Installed where errors arrive: the window `error` and `unhandledrejection`
  handlers of `lib/errors/` and the error boundaries (`app/global-error.tsx`, `app/[locale]/error.tsx`, the map's
  render-error boundary of WP-37). A claimed failure calls `location.reload()` and is not reported; an unclaimed one
  goes on as built.

### PostHog (row 63)

`lib/analytics/posthog.ts` `beforeSend()`: after the `null` check, a `$exception` whose message
(`$exception_list[0].value`, else `$exception_message`) matches `/ResizeObserver loop/` returns `null`.

## Files

New: `backend/app/Http/Controllers/Api/V1/NoAccessController.php`, `backend/app/Http/Requests/Api/V1/
StoreNoAccessRequest.php`, `backend/tests/Feature/Api/V1/NoAccessTest.php`; `frontend/app/features/gates/
noAccessReport.ts`, `frontend/app/app/bff/no-access/route.ts`, `frontend/app/lib/errors/staleChunk.ts` and their tests
(`tests/gates/noAccessReport.test.ts`, `tests/bff/no-access.test.ts`, `tests/errors/staleChunk.test.ts`).

Changed: `backend/routes/api.php`, `backend/config/analytics.php`, `backend/config/rate_limits.php`,
`backend/app/Services/Access/RateLimits.php` (the two defaults; `tests/Feature/Api/V1/RateLimitTest.php` pins them),
`tests/Feature/Http/ApiRoutesTest.php` and `tests/Feature/Http/OpenApiDocumentTest.php` (the pinned `/api/v1` pairs),
`backend/app/Providers/AppServiceProvider.php` (the limiter), `docs/api/openapi.json`, `docs/api/README.md`,
`frontend/packages/types` (generated); under `frontend/app/`: `features/gates/{accessReason.ts,NoAccessScreen.tsx}`,
`lib/api/bffAllowList.ts`, `features/shell/{TabBar.tsx,usePullToRefresh.ts,PullToRefresh.tsx}`,
`lib/ui/shellState.ts`, `features/feed/FeedScreen.tsx`, `features/saved/useSavedList.ts`,
`features/settings/SettingsScreen.tsx`, `features/nudges/FeedRadarCard.tsx`,
`features/owner/form/{rules.ts,PriceSection.tsx,Questionnaire.tsx}`, `lib/errors/` (the handlers),
`app/global-error.tsx`, `app/[locale]/error.tsx`, `lib/analytics/posthog.ts`, their tests, and the
`e2e/` specs named under "Tests".

In `docs/migration/wave-1/baseline.md`, built code behind the pin: rows 56 – 63 are marked closed (row 61 for the
client; its server half stays with WP-84).

## Steps

1. The API method with its request, limiter, catalogue entry and feature tests; the contract and the types.
2. The BFF write and the client's report; the button order; component tests.
3. The kick and the new pull motion; the settings refresh handler; the 6 s cap; tests.
4. The radar card's phases; the price check; tests.
5. The stale-chunk guard and the PostHog filter; tests.
6. The end-to-end cases; the acceptance checklist on staging; rows 56 – 63 ticked in `baseline.md`.

## Behaviour to reproduce

### No-access (BR-APP-122; rows 56, 57)

`$KVADRO_ROOT/demo/app/src/features/onboarding/NoAccessScreen.jsx` and `src/lib/api/noaccess.js` at r47; legacy's
`docs/api.md` §11 «POST /api/noaccess». HOMI's method and event differ (DEV-068): a route of its own, `init_data` in
the body, the action log.

### Tab refresh and pull (BR-APP-123, BR-APP-124; rows 58, 59)

`src/app/App.jsx` (`REFRESH_WAIT_MS`, `refreshKick`, `waitFirstPage`, the early return of `switchTab`, `refresh`),
`src/components/PullToRefresh.jsx` (the poses, the curves, `spin`), `src/features/feed/ListingFeed.jsx` and
`useInfiniteFeed.js` (`onFirstPage`), `src/features/settings/SettingsScreen.jsx` (`version`),
`src/styles/pull-to-refresh.css` — all at r47; legacy's `docs/api.md` §1 «Предзагрузка и повторяемость».

### Radar card and price (BR-APP-125, BR-APP-126; rows 60, 61)

`src/features/feed/Nudges.jsx` (`FeedRadarCard`), `src/app/App.jsx` (`enableRadar`), `src/app/subscriptionActions.js`
and `src/features/owner/OwnerForm.jsx` (`PRICE_ISSUE_KEYS`, `PRICE_RANGE`, `priceIssue`, `priceFocused`,
`shownPriceProblem`) at r47; legacy's `docs/api.md` §16 «Проверка цены».

### Stale chunks and PostHog (BR-APP-127, BR-APP-128; rows 62, 63)

`src/lib/staleChunks.js`, `src/main.jsx` and `src/lib/analytics.js` at r47; legacy's `docs/api.md` §12.

## Tests

Feature (Pest, `backend/tests/Feature/Api/V1/NoAccessTest.php`):

- A valid `init_data` of an existing user writes one `no_access` row with `action`, `reason` and `source` and answers
  `204`; each of the five actions and six reasons; `source: null`.
- No token is needed; a bearer token is ignored. A user that does not exist: `204`, nothing written, no user created.
- A bad signature → `401 invalid_init_data`; an expired value → `401 auth_expired`; an unknown action or reason
  or a bad source → `422`; the limiter's `429`.
- The value of `init_data` appears in no log line, no action-log row and no recorded response (as WP-40's redaction
  test does for the sign-in).
- The sign-in's exchange counter is not moved.
- A user whom the gate grants: `204`, nothing written. A body sent as a query string or a form is refused as the
  sign-in's is. `no_access` posted to `POST /events` by a signed-in user is answered `204` and not stored
  (`server_only`).

Unit and component (Vitest + Testing Library):

- `noAccessView()`: the order main → post → support for each reason; `reportNoAccess()`: the body, `keepalive`,
  nothing outside Telegram, a failure swallowed; `NoAccessScreen`: `shown` once per mount and only once denied, none for a re-check's new reason, then one call per button
  with the raw source for `blocked` and `paused`.
- The BFF route forwards the body and answers `204` on every API answer.
- `TabBar`: a tap on the active tab kicks at the top with nothing over it, scrolls otherwise (scrolled, the map, a
  sheet, «Мои объявления»); `usePullToRefresh`: the poses for 0, half and full progress, the settle and exit
  timings, the curve's fallback, a kick ignored while refreshing, the minimum of 790 ms (fake timers).
- `FeedScreen` / `useSavedList`: the wait ends on the first page or at 6 s.
- `FeedRadarCard`: busy → done for a new radar, back to idle on `ok: false` and on `kind: existing`, one subscribe on
  a double tap.
- `priceIssue()`: every row of the table and the plausible bounds; `PriceSection`: the focus rule; `missingParts()`
  lists `price` for an implausible rent.
- `isChunkLoadError()` on the pinned shapes; `claimStaleReload()` at 0 s, 59 s, 60 s, and refused with no storage or
  a throwing one.
- `beforeSend()`: «ResizeObserver loop» dropped from both message fields; other exceptions kept.

End-to-end (Playwright with the fake Telegram, on stubs): `e2e/gates.spec.ts` gains the button order and the
`POST /bff/no-access` bodies of `shown` and of each button (the request read in the browser, as the analytics run
reads `/bff/events`); `e2e/shell.spec.ts` gains the tap on the active tab at the top →
the indicator turns into the spinner and page one is read again, and scrolled → only the scroll.

## Acceptance checklist

Run in ru, uz and en, light and dark, in Telegram on staging.

- [ ] The no-access screen shows «Перейти в бота» / «Вернуться в бот» first, then the post, then support; the action
      log holds `no_access` rows for the show and for each button, with the raw source for `blocked` and `paused`.
- [ ] A tap on the active tab at the top refreshes the search list, «Сохранённые», «Смотрели», «Радар» and
      «Настройки» with the spinner; scrolled, on the map, under a sheet or under «Мои объявления» it only scrolls.
- [ ] The pull: the arrow turns and grows, springs back short of the trigger, settles into the spinner past it, holds
      at least 0.8 s and shrinks out; the feed's spinner never waits more than 6 s.
- [ ] «Включить радар» on the feed's card goes spinner → tick for a new radar, back to rest on an error or a declined
      chat access; a double tap sends one request.
- [ ] The owner form: 1 500 000 in dollars says «нажмите „сум“», 50 000 dollars «цена продажи», 5 dollars «опечатка»
      once the field loses focus; «Дальше» lists the price as missing; 800 dollars passes.
- [ ] After a deploy, a Mini App left open on the old build reloads once when it next navigates or loads a lazy part,
      and not again within a minute.
- [ ] No «ResizeObserver loop» exception reaches PostHog.
- [ ] `composer ci:check`, `pnpm -r lint`, `pnpm -r typecheck`, `pnpm -r build`, the unit, component and end-to-end
      suites are green; `composer openapi:check` and `pnpm types:check` pass.
- [ ] Rows 56 – 63 of `baseline.md` (built code behind the pin) are marked closed (row 61 for the client).
- [ ] Deployed to staging and production and checked inside Telegram on iOS, Android, Desktop and Web.

## As built

The package is built as designed, in five commits (the API method, the screen's report, the tab refresh and the
pull, the radar card and the price check, the stale chunks and the PostHog filter). Points decided in the code
(rule 6):

- **The BFF's body cap is 5 KB, not 2 KB.** The API takes an `init_data` of up to 4 096 bytes, so `boot-error`'s 2 KB
  would refuse a valid launch. `app/bff/no-access/route.ts` caps the body at 5 KB, `init_data` at 4 096 bytes, and
  forwards only a body of the API's shape (the five actions, the six reasons, `source` `^[a-z0-9_-]{1,64}$` or
  `null`); anything else is answered `204` and not forwarded. An API error or an unreachable API is one log line,
  `{"event":"no_access_report_failed","status":N}` (0 when unreachable).
- **The API method.** `POST /api/v1/no-access` (`NoAccessController`, `StoreNoAccessRequest`) reads the JSON body
  only (`validationData()`), verifies `init_data` with `TelegramInitDataVerifier` (`401 invalid_init_data` /
  `auth_expired`, not described in the OpenAPI document, as with the sign-in), and answers `204` for an unknown user,
  for a user over `rate_limits.no_access.per_user` (10 a minute, not the 30 of the design: below the address's 20, so
  one address cannot write more for one user than the user's own limit; review) and for a user `AccessGate::peek()` grants (so a
  report of a user who has access writes nothing and takes no seat); otherwise one `no_access` row of the action log
  with the client's `action`, `reason` and `source`. The route limit is `v1-no-access`, `no_access.per_address` (20 a
  minute) by address. `no_access` is `server_only` in `config/analytics.php`, so `POST /events` drops it. The
  per-user bucket `no-access:user:<id>` is cleared by an erasure (`ErasureService::forgetCache()`, WP-47).
- **«Настройки» re-reads without `router.refresh()`.** `SettingsServer` only seeds the client resources, which keep
  what they hold on a later server render, so a refresh of the server part would show nothing new. The handler calls
  `refetch()` of the settings and hidden resources and `invalidateOwner()` (the owner reads and `/me`), and resolves
  at once.
- **The kick.** `kickRefresh()` / `onRefreshKick()` of `lib/ui/shellState.ts`; `TabBar` kicks on the active tab when
  `window.scrollY < 2`, no layer is open (`layerOpen()`: the body classes `locked`, `sheet-open`, `listing-open`) and
  `kickAllowedAt()` holds (a root tab, not the map, no parent address — so not under «Мои объявления» or a settings
  sub-page); a radar feed's tab still returns to the search. The indicator comes in from under the top bar (40 px,
  scale 0.5, transparent) and settles like a released pull.
- **The wait cap.** `cappedWait()` with `REFRESH_WAIT_MS = 6000` in `lib/ui/shellState.ts`, used by `FeedScreen` and
  `useSavedList`; the radar tab's wait is unchanged.
- **The radar card.** The phase is tracked against the card's mount; a rejected flow is reported as `subscribe`
  (`kind: error`) and returns the button to rest. `FeedScreen` keys the card by `filtersHash`, so another search
  starts it from rest (review).
- **A handler outlives its effect.** `usePullToRefresh` keeps «a handler runs» in a ref, so when the address changes
  under a running refresh (the effect re-runs and puts the indicator away) no pull or kick starts a second handler
  beside it; a kick cut short in its two frames calls none (review).
- **The price check.** `PRICE_RULES`, `priceIssue()` and `shownPriceIssue()` in `features/owner/form/rules.ts`;
  `PriceSection` takes `asked` (`needs.length > 0` of `Questionnaire`) and sets `aria-invalid` on the field with the
  hint.
- **Stale chunks.** Turbopack's runtime in Next 16.5 throws `Error("Failed to load chunk <path> from module …")`
  named `ChunkLoadError` (read from the built runtime chunk; Next's own client code does not handle it).
  `isChunkLoadError()` knows that name or that message prefix. Offline (`navigator.onLine === false`) a chunk failure
  is the network's and reloads nothing (the WebView would show its own error page), and once a reload was asked for,
  later chunk failures before the unload are swallowed too, so no false `app_error` goes out (review).
  `reloadOnStaleChunk()` is called by the window handlers
  of `lib/errors/global.ts`, by `useRenderReport` (so both `app/global-error.tsx` and `app/[locale]/error.tsx`
  through `CrashScreen`) and by `MapViewBoundary`. A claimed failure reloads and reports nothing; within the minute
  the crash screen shows and reports as built.
- **Not run locally:** the end-to-end specs. The local API answers `500 relation "access_grants" does not exist`
  because the developer's database still waits for the WP-46 and WP-47 migrations, so every launch that reaches
  `/me` stays `booting`; they run in CI.

## Handoff

1. **The production track, with the deploy that carries this package:**
   - One new public route, `POST /api/v1/no-access`; no migration and no new environment key of the API (the two
     limits have defaults in `config/rate_limits.php`).
   - `NEXT_DEPLOYMENT_ID`, one value per deploy (the git SHA): `homi-deploy` writes it before every build of the Mini App
     (`write_app_env` of `infra/production/bin/homi-deploy`), nothing is set by hand. A client of the old
     build does a full reload on its next navigation. The stale-chunk reload covers a lazy part loaded without one.
   - The manual checks of the acceptance checklist inside Telegram on staging.
2. **WP-84** builds the server's price check with the numbers of `PRICE_RULES` (DEC-119; its test copies them).
3. **The developer:** the local `php artisan migrate` of `homi_db` (WP-46, WP-47), without which the local
   end-to-end run cannot sign in.

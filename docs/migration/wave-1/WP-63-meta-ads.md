# WP-63 — Meta ads: the `/go/` link, click records and the Conversions API

| Field | Value |
| ----- | ----- |
| Stage | E (the landing's host and the API, with one bot payload and one privacy section) |
| Status | WAITING (#276; the production track's three needs below; WP-70 owes the tests and the security review) |
| Depends on | WP-52 (the bot's `/start` payloads and `user_attributions`), WP-61 (the landing's privacy page), WP-47 (the retention and erasure registries), WP-45 (`RadarService`), WP-56 (the bot's privacy text). The queue's place: after WP-52 and WP-61, before WP-70 (DEC-123) |
| Size | about 900 changed lines with tests, M (the integrator's estimate: the redirect and the click table about 250, the payload and the two triggers about 150, the Conversions API client and job about 250, the switch, the reference field and the privacy section about 150, registries and tests the rest) |
| Behaviour reference | `03b` LND-003 (the privacy section «Реклама в Instagram и Facebook» of legacy landing release `1f7feec3b575`), URL-067, Q-LND-015; `09` F-LANDING-014; `24` §8.1 DEC-122, DEC-123; `decisions/2026-12-03-landing-answers.md`. Legacy's backend is not in the checkout: its privacy text is the only source (`$KVADRO_ROOT/demo/landing/site/privacy.html:47-48`, the uz and en sections further down) |
| Needs from the production track | 1. nginx of `homi.uz` and `staging.homi.uz` passes `/go/` to the API's PHP (the pattern of WP-43's `/call/` location) and writes its access log without the query string and no request line of `/go/` into `error_log`, so no `fbclid` reaches a log. 2. Server env per environment: `META_ADS_ENABLED` (false), `META_PIXEL_ID`, `META_CAPI_ACCESS_TOKEN` (a secret), `META_GRAPH_VERSION`, `META_TEST_EVENT_CODE` (staging only), `META_ADS_CAMPAIGNS` (blank = none). 3. The switch stays off until the product owner has Meta's keys and the lawyer has approved the privacy texts (WP-70) |

## Goal

HOMI can run ads in Instagram and Facebook that lead straight into its bot, and Meta learns which ads bring people
who start the bot and save a radar, as legacy landing release `1f7feec3b575` describes in its privacy text: the ad
link goes through `/go/<code>` into the bot with no page and no cookie; the click's `fbclid`, IP address and browser
are kept 7 days; at the first bot start through such a link and at the first radar the server tells Meta's
Conversions API only that tag, IP and browser — no Telegram id, name, phone or search. Everything is off until the
switch is on (DEC-122, DEC-123).

## Scope

In:

- `GET /go/{code}` on the landing's host: a click record and a `302` into the bot.
- The table `ad_clicks`, its 7-day purge and its erasure.
- The bot payload `go_<code>[--c<click>]` (WP-52's parser) and the first-start trigger.
- The first-radar trigger after `RadarService`'s create (WP-45).
- The Conversions API client, its queued job and its configuration.
- The switch `META_ADS_ENABLED`, the field `meta_ads` of `GET /reference` and the privacy section of the landing
  (WP-61) and of the bot's privacy text (WP-56), both shown only while the switch is on.

Out:

- A Meta pixel or any ad counter on the landing's pages: legacy has none («на страницах сайта рекламных счётчиков
  нет», `03b` LND-003), and the landing's CSP stays as WP-61 sets it.
- Creating campaigns, Meta Business settings, the ad texts — the product owner.
- The final legal wording of both privacy sections — WP-70.

## Decisions that bind this package

| # | Decision | Consequence here |
| - | -------- | ---------------- |
| 1 | DEC-122 | HOMI builds what legacy's privacy text describes; the facts it states (7 days, `fbclid`, IP, browser, the two events, nothing else sent) are the requirements |
| 2 | DEC-123 | After WP-52 and WP-61; `META_ADS_ENABLED` off by default, as `OWNER_CABINET_ENABLED` (DEC-81); off means no record and no call to Meta; the privacy sections stay while a click row recorded before is held (at most 7 days and an hour) |
| 3 | DEC-40, `25` §2 rule 5 | HOMI's own campaign codes, host and bot; nothing of legacy's `kvadro.app/go/…` links is kept (URL-067, `must_keep: false`) |
| 4 | DEC-49 | No new package: the Conversions API is called with Laravel's HTTP client |
| 5 | DEC-114 (the at-most-once rule of radar sends) | Not applied, on the condition step 1 confirms it: a Conversions API event carries an `event_id`, and Meta is documented to drop a server event that repeats an `event_id` of the same event name within its deduplication window, so a retried event does not count twice. If step 1 finds that the window or the rule does not cover server-only events, the job sends at most once (no retry after a timeout). **Confirmed on 2026-12-24** from Meta's page "Using the API": «if we receive the same event_id and event_name more than once, we keep only the first copy. That makes batch retries safe». No window is stated for two server events (48 hours for a browser and a server event); the retries end after 36 minutes. Not tried against the live API |

## Design

The details below are the integrator's reading of legacy's privacy text (Q-LND-015: legacy's code format, payload and
event names are unknown). Meta's API facts — the endpoint, the `fbc` format, the shape and length of `fbclid`,
`action_source`, the standard event names, deduplication by `event_id` and the test events — are written from Meta's
public documentation as the integrator knows it and are **confirmed against Meta's current documentation at step 1**;
a difference is fixed in this specification before code.

### The link `/go/{code}`

- Route `GET /go/{code}`, name `ads.go`, in its own file `routes/ads.php`, registered in `bootstrap/app.php` next to
  `routes/pages.php` but **without** the group `public-pages` (whose only middleware is the call page's limiter with
  its own `429` page, WP-43): no session, no cookie, no CSRF, no middleware limiter. The controller counts
  `RateLimiter::attempt('ads-go:'.$ip, 120, …, 60)` itself, so an address over 120 a minute still gets its `302`, only
  without a record. nginx of the landing's host passes `/go/` to the API's PHP; the landing app has no route there.
- The route constraint is `[A-Za-z0-9_-]{1,64}`; anything else is the framework's `404`. Inside it:

| `code` | Switch | `fbclid` | Answer | Recorded |
| ------ | ------ | -------- | ------ | -------- |
| not `[a-z0-9_]{1,32}`, or not in `campaigns` | any | any | `302` to `https://t.me/<bot>` (no payload) | nothing |
| listed | off, or a key missing | any | `302` to `https://t.me/<bot>?start=go_<code>` | nothing |
| listed | on | missing, or not `[A-Za-z0-9_-]{1,500}` | `302` to `…?start=go_<code>` | nothing |
| listed | on | valid, address over the limit | `302` to `…?start=go_<code>` | nothing |
| listed | on | valid | `302` to `…?start=go_<code>--c<click>` | one `ad_clicks` row |

- While the bot's name is not configured (`Brand::botUsername()` is null) the link answers an empty `503` with the
  same two headers: there is no target to send a person to (*added as built*). The limiter counts only a request
  that would be recorded (a listed code, the switch on, a valid `fbclid`).
- `campaigns` comes from `META_ADS_CAMPAIGNS` (comma-separated codes; blank = none, so every code takes the first row).
  `<click>` is the row's `token`, 16 characters of `[a-z0-9]` from a CSPRNG; the payload is at most 3 + 32 + 3 + 16 =
  54 characters of Telegram's `[A-Za-z0-9_-]`. The target host is fixed (`t.me` and the configured bot), so the link
  is no open redirect.
- Every answer has `Cache-Control: no-store`, `Referrer-Policy: no-referrer` and no body beyond the redirect.

### Table `ad_clicks`

| Column | Type | Note |
| ------ | ---- | ---- |
| `id` | `bigint` identity | |
| `token` | `char(16)` unique | the click part of the payload |
| `event_key` | `char(16)` | random, the base of the events' `event_id`; never leaves the row except as that id |
| `campaign` | `varchar(32)` | the code |
| `fbclid` | `varchar(500)` | |
| `ip` | `inet` (PostgreSQL), `varchar(45)` on SQLite | the client address behind the trusted proxies |
| `user_agent` | `varchar(512)` | cut to 512 |
| `clicked_at` | `timestamptz`, index | |
| `user_id` | `bigint null`, index | set when the click's link starts the bot |
| `start_sent_at`, `radar_sent_at` | `timestamptz null` | when each event was queued |

- Retention: `AdClick` is `MassPrunable` with `prunable()` = `clicked_at` older than 7 days, and `routes/console.php`
  runs `model:prune --model="App\Models\AdClick"` **hourly** (the operational purge `privacy:purge-operational` runs
  once a day at 04:30 and would let a row live up to 8 days, against the text «через 7 дней эти данные у нас
  удаляются»). `config/retention.php` gets the rule with `executor` `model:prune`, so WP-47's policy test checks
  that it is scheduled. The purge runs whatever the switch says.
- Erasure (`config/erasure.php` of WP-47): `delete` by `user_id`. The bot's `/privacy` erasure (WP-56) therefore
  removes a linked click at once; an unlinked click holds no user and leaves within its 7 days and an hour.
- What never keeps the click: Telescope drops every request whose path starts with `/go`, as it drops `/call`
  (`TelescopeServiceProvider`, the same filter); the job's log lines name the click id and the status only; the
  exception reporter drops the query bindings of `ad_clicks` statements; nginx writes neither the access log's query
  string nor the request line into `error_log` for `/go/`.

### The bot start (WP-52)

- WP-52's parser gains a step for the `go_` prefix: after its steps 2 and 3, one trailing `--c[a-z0-9]{16}` is split
  off as `clickToken`; the rest `go_<code>` with `<code>` `[a-z0-9_]{1,32}` is kind `Ad` (WP-52, row 12).
  `user_attributions` stores `kind` `ad` and `raw_payload` = `go_<code>` **without** the click part, so nothing that
  outlives the 7 days ties the user to the click or to an event sent to Meta. The welcome is the ordinary one.
- As built: the click part is lower-case only, as the visit suffix is; a `go_` payload that does not fit and still
  holds `--c` with 16 letters or digits (a `--v` or `--l` suffix beside it, a wrong character in the code) is
  `Unknown` and **not stored**, so a token never reaches `raw_payload`; a code with nine digits in a row once its
  underscores are removed keeps its kind and its click but writes no `user_attributions` row (WP-52's phone-number
  rule) — campaign codes avoid such a run.
- With a click token, the switch on and both keys set, and a row with that token, younger than 1 day
  (`meta_ads.link_days`; 7 days until 2026-12-24, "Decided on 2026-12-24") and with
  `user_id` null: the row gets the user's id. If no other `ad_clicks` row of the user has `start_sent_at` set, the
  event `CompleteRegistration` is queued and `start_sent_at` set — the first start of the bot through such a link that
  HOMI can still see (legacy: «когда вы впервые запускаете бота по такой ссылке»). A user may be known before (a Mini
  App sign-in, an earlier bot update): what counts is the start through the link, not the creation of the user. A
  second click of the same user after the user's rows have been purged counts again; keeping a lasting per-user marker
  would outlive the 7 days the privacy text promises (the integrator's reading, Q-LND-015).
- A second start with the same token, a token of another user's row, an expired row, or the switch off → no change
  and no event.

### The first radar (WP-45)

After the commit of `RadarService`'s create, only when its outcome is `RadarMutationKind::Created` (not `Existing`,
not `Reactivated`) and the user then has exactly one row in `radars`: if the switch is on and a click row linked to
the user, younger than 7 days, has `radar_sent_at` null, the event `Lead` is queued and `radar_sent_at` set. Deleted
radars leave no row; since WP-70's review the event is not sent again while HOMI holds a click of the user that has it, so
a user who deletes the radar and clicks again sends no second one (*changed*). It counts again once
the click row is gone, 7 days later. While radars are off (DEC-51) no radar is created, so this event starts with WP-57.

### The Conversions API

- `App\Services\Ads\MetaConversions` with `queue(AdClick $click, MetaEvent $event)`; the job
  `App\Jobs\Ads\SendMetaConversion` on the `default` queue carries only the click id and the event name. When it
  runs it re-reads the row and stops when the row is gone (purged or erased) **or** `MetaAds::enabled()` is false, so
  turning the switch off stops pending sends.
- One `POST https://graph.facebook.com/<META_GRAPH_VERSION>/<META_PIXEL_ID>/events`, a 5 s timeout, form-encoded as
  in Meta's example, with the token as the body field `access_token` (never in the address) and `data` as a JSON
  string: `data: [{ event_name, event_time: <the moment of the start or the save, in seconds>, event_id:
  "<event_key>-start" | "<event_key>-radar", action_source: "chat", user_data: { fbc: "fb.1.<clicked_at in
  ms>.<fbclid>", client_ip_address, client_user_agent } }]`, plus the body field `test_event_code` when set
  (*corrected at step 1, 2026-12-24: the body's encoding, the token's place and the units; `chat` needs neither a
  page address nor a browser; Meta refuses a whole request with an event older than 7 days, so the job also stops
  for a row past its 7 days*). Nothing else: no Telegram id, no hashed
  identifiers, no custom data. `event_id` is a technical deduplication key of the row, gone with it; the privacy
  text's «передаём только эту метку, IP-адрес и тип браузера» counts the data about the person, and WP-70 confirms
  the wording.
- A `2xx` ends the job; a `4xx` is logged (status and Meta's error code, no body) and not retried; a timeout or a
  `5xx` is retried three times with back-off (1, 5, 30 minutes), then logged once (decision 5 keeps the retry). A
  redirect is never followed and counts as a `4xx`. Meta's temporary error codes that arrive with a `4xx` are not
  retried either, unless its body names a temporary code of Meta ("Decided on 2026-12-24", 3).
- `MetaAds::enabled()` is the switch and both keys set; with the switch on and a key missing the service logs one
  warning per hour and behaves as off.

### The switch, the reference field, the privacy sections

- `config/meta_ads.php` (`enabled`, `pixel_id`, `access_token`, `graph_version`, `test_event_code`, `campaigns`,
  `retention_days` = 7).
- `GET /reference` gains `meta_ads: boolean` = `MetaAds::disclosed()`: true while `enabled()` is, and after the switch
  is turned off for as long as an `ad_clicks` row exists (at most 7 days and an hour), so the privacy texts describe
  the data as long as HOMI holds it. `composer openapi:export` and `pnpm types:generate`.
- The landing's privacy page (WP-61) renders the section «Реклама в Instagram и Facebook» in ru, uz and en while
  `meta_ads` is true, from `privacy.ads.*` keys of `messages/privacy`: legacy's text with HOMI's host, bot, the 7
  days, the two events and the `/privacy` command; the date line of the page moves with it. The bot's privacy text
  (WP-56) gets the same paragraph under the same condition. Both are marked "pending legal review" until WP-70.

## Files

- `backend/routes/ads.php` (the route), `backend/bootstrap/app.php` (registers it without middleware),
  `backend/routes/console.php` (the hourly prune)
- `backend/app/Http/Controllers/Pages/AdGoController.php`
- `backend/app/Models/AdClick.php` (`MassPrunable`), its factory; the migration `create_ad_clicks_table`
- `backend/app/Services/Ads/{MetaAds,MetaConversions,MetaEvent}.php`, `backend/app/Jobs/Ads/SendMetaConversion.php`
- `backend/config/meta_ads.php`; entries in `config/retention.php`, `config/erasure.php`
- `backend/app/Providers/TelescopeServiceProvider.php` (`/go` never kept)
- WP-52's `StartPayloadParser` and start handler; WP-45's `RadarService` (one call after the create's commit)
- `ReferenceController` / its resource; `docs/api/openapi.json`; `frontend/packages/types`
- `frontend/landing/components/landing/AdsSection.tsx` (the page's parts live there), `lib/landing-data.ts` and
  `lib/cached-landing-data.ts` (`getReferenceSwitches`: both switches from one read);
  `packages/i18n/messages/privacy/{ru,uz,en}.json` (`privacy.ads.*`)
- as built also: `backend/app/Services/Ads/AdAttribution.php` (the two triggers),
  `backend/app/Listeners/Radar/ReportFirstRadarToAds.php` (on `RadarSaved`, kind `created`; `RadarService` is
  unchanged), `PersonalWrites::TABLES` (the existing hook that strips query bindings from a report and keeps the
  table's queries out of Telescope), `config/pulse.php` (the limiter's key names an address), `backend/phpunit.xml`
  (the switch off in the suites)
- the bot's privacy text of WP-56
- tests below; the env PR (`backend/.env.example`, `docs/infrastructure/environments.md`) and the nginx request

## Steps

1. Read Meta's current Conversions API documentation (endpoint, `fbc`, `fbclid`, `action_source`, event names,
   deduplication of server events, test events) and fix this specification where it differs; read WP-43's `/call/`
   route, its Telescope filter and its nginx notes, WP-47's registries, WP-52's parser.
2. The migration, the model and its prune schedule, the configuration, the switch and `GET /reference`'s field;
   registry entries and tests.
3. `/go/{code}` with its in-controller limiter and the redactions; tests.
4. The payload kind, the first-start trigger, the first-radar trigger; tests.
5. The Conversions API client and job against `Http::fake()`; tests.
6. The two privacy sections behind `meta_ads`; the landing and bot tests.
7. Pint, PHPStan, `make ci-backend`, `make ci-frontend`; the security-reviewer agent reads the diff; the env PR and
   the nginx request.

## Tests

| # | Test | Cases |
| - | ---- | ----- |
| 1 | `AdGoTest` | each row of the case table; a code outside the route constraint → `404`; `no-store`, no cookie, no session on every answer; the 121st request of an address in a minute → `302` without a row |
| 2 | `AdStartTest` | a start with a token links the row and queues one `CompleteRegistration`, for a new user and for a user known from the Mini App alike; `user_attributions.raw_payload` is `go_<code>`; a second click of the same user, itself younger than a day, links without a second event; a second start, a row of a day or older, another user's row, switch off → nothing |
| 3 | `AdFirstRadarTest` | `Created` as the user's only radar with a linked row queues one `Lead`; `Reactivated` and `Existing` of an older radar, a second radar, no row, an expired row, switch off → nothing |
| 4 | `SendMetaConversionTest` | the exact body (no Telegram id; `fbc` format; `event_id` from `event_key`; `test_event_code` when set); `4xx` not retried, but for a temporary code of Meta; `5xx` retried; a purged row or the switch turned off ends the job without a call |
| 5 | WP-47's registry and policy tests; `AdClickPruneTest` | `ad_clicks` has a rule with executor `model:prune` scheduled hourly and an erasure entry; a row of 7 days and a minute is pruned, one of 6 days 23 hours is kept |
| 6 | `ReferenceContractTest` | `meta_ads` follows the switch and the keys, and stays true after the switch is off while a row exists |
| 7 | Landing (Vitest, Playwright) and bot | the section only with `meta_ads: true`, in three languages |
| 8 | Log redaction | no `fbclid`, address or token in a log line; no Telescope entry for `/go/` at all |

## Acceptance checklist

- [ ] With the switch off: `/go/<code>` opens the bot with `go_<code>`, no row is written, nothing is sent to Meta,
      and once no click row is left neither privacy text has the ads section.
- [ ] On staging with the switch on and a test event code: a click with `fbclid` from a new Telegram account opens the
      bot, and Meta's test events show one `CompleteRegistration`; the first radar (once radars are on) shows one
      `Lead`; neither event carries a Telegram id.
- [ ] A click row is gone 7 days later, and at once after `/privacy` erasure.
- [ ] nginx logs `/go/` without the query string.
- [ ] The privacy texts are approved by WP-70 before the switch is on in production.

## Open points

1. Closed on 2026-12-24 (below, 1): `Subscribe` is Meta's start of a **paid** subscription, so it is not sent.
2. Closed on 2026-12-24 (below, 2): a **failed** Telegram update kept the click token for 14 days.
3. Closed on 2026-12-24 (below, 3): Meta's temporary error codes are retried.
4. Meta counts test events for targeting and measurement: `META_TEST_EVENT_CODE` stays blank on production, and
   staging uses a dataset of its own.
5. The landing's backups paragraph says deleted data can stay in database backups for about three weeks, the new
   section says a click is deleted after 7 days. Closed: the ads section says itself how long a click stays in the
   backups, and the head of HOMITECH approved the Russian text (DEC-141).

## Decided on 2026-12-24

By the lead on the developer's word. Merged in #286 on 2026-12-25 with the tests of all four (`tests/Feature/Ads`,
`UpdateLedgerPrivacyTest`).

1. **The first radar is `Lead`** (`MetaEvent::Radar`). A saved radar is a person asking HOMI to write when something
   fits, which is free; the first start stays `CompleteRegistration`. The `event_id` keeps its suffix `-radar`. The
   name was chosen from the known list of standard events, without a new look at Meta's documentation; whoever sets up
   the pixel picks `Lead` as the optimisation event.
2. **A failed update keeps no click token.** `ProcessTelegramUpdateJob::failed()` takes the part `--c<token>` out of
   every string of the payload (`UpdateRedactor::withoutAdClick()`) in the write that marks a row of the main bot
   `failed`. The rest of the text stays encrypted for 14 days as before. Rows that failed before this change keep
   theirs until the prune. An update that still waits for a retry keeps its token, which the retry needs.
3. **Temporary codes are retried.** 1, 2, 4, 17, 341 and 368 follow the back-off of a `5xx` whatever the status is; after
   the fourth attempt the refusal is logged once with its code. A `429` without such a code is still final.
4. **A click is linked to an account for 1 day** (`meta_ads.link_days`, no env key, never more than the retention). The
   row is still kept 7 days, and a click linked in time still counts a first radar saved within those 7 days.

## Handoff

- Built on 2026-12-24 by three implementers on disjoint files over one fixed PHP contract (`MetaAds`, `MetaEvent`,
  `MetaConversions`, `AdAttribution`); the env keys are #275. Step 1 was done against Meta's documentation as read
  that day; its corrections are marked in "Design" and in decision 5. The default Graph version is `v27.0`.
- **The tests 1 – 8 of "Tests" were written with WP-70** (`backend/tests/Feature/Ads/`, `ReferenceContractTest`, the
  landing's `pages.test.tsx`); the package itself was merged without them on the developer's word of 2026-12-24.
  Existing lists had been extended so that existing tests stay true: the erasure receipt and
  `ErasureFixtures::fullUser()` (a linked click), `ContractShapes` (`meta_ads`), the parser's row for `go_`, the bot's
  transcript, key and translation-status fixtures.
- The security review ran on 2026-12-24: no blocker; its results are in `docs/security/checklist.md` ("Security review"). It added
  the limit of 300 clicks a minute together and the /64 network of IPv6. Open point 6 of that list (how long a click can be
  linked) was the product owner's: 1 day, decided on 2026-12-24.
- What the tests found or fixed in writing: a `HEAD` request of the link, which link checkers and previews send, was
  recorded as a click and is not any more; blanks and line breaks around `fbclid` are trimmed by the framework before
  the check, so such a tag is recorded; the header is `no-store, private`.
- Run once by the lead on the local stack, through the HTTP kernel: every row of the case table (a listed and an
  unlisted code, the switch off and on, no `fbclid`, a bad one, a valid one) answered its `302` with `no-store` and no
  cookie, and only the last wrote a row; the parser gave kind `ad`, `raw` without the click part and the row's token;
  `AdAttribution::botStarted()` linked the row and queued one job, a second call queued none; `GET /reference`
  carries `meta_ads`. Nothing was sent to Meta. Not run: the job itself, the first-radar listener, PostgreSQL's
  behaviour under concurrent starts, the landing's page with the section.
- The bot's paragraph is `bot.privacy.ads`, appended by `PrivacyText` while `MetaAds::disclosed()`; it leaves out
  legacy's sentence about Meta's policy. The landing's section links Meta's privacy policy as legacy does; the ad
  settings are named without a link, as in legacy.
- `ErasureFixtures::fullUser()` now creates a click, so `disclosed()` is true in every test that uses it.
- The page's date is 24 December 2026 while the section is shown and 19 December otherwise (`adsUpdated` in
  `PrivacyPage.tsx`).
- Next: the production track's three needs of the header row; WP-70 for the legal wording.

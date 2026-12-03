# WP-63 — Meta ads: the `/go/` link, click records and the Conversions API

| Field | Value |
| ----- | ----- |
| Stage | E (the landing's host and the API, with one bot payload and one privacy section) |
| Status | TODO |
| Depends on | WP-52 (the bot's `/start` payloads and `user_attributions`), WP-61 (the landing's privacy page), WP-47 (the retention and erasure registries), WP-45 (`RadarService`), WP-56 (the bot's privacy text). The queue's place: after WP-52 and WP-61, before WP-70 (DEC-123) |
| Size | about 900 changed lines with tests, M (the integrator's estimate: the redirect and the click table about 250, the payload and the two triggers about 150, the Conversions API client and job about 250, the switch, the reference field and the privacy section about 150, registries and tests the rest) |
| Behaviour reference | `03b` LND-003 (the privacy section «Реклама в Instagram и Facebook» of legacy landing release `1f7feec3b575`), URL-067, Q-LND-015; `09` F-LANDING-014; `24` §8.1 DEC-122, DEC-123; `decisions/2026-12-03-landing-answers.md`. Legacy's backend is not in the checkout: its privacy text is the only source (`$KVADRO_ROOT/demo/landing/site/privacy.html:47-48`, the uz and en sections further down) |
| Needs from the production track | 1. nginx of `homi.uz` and `staging.homi.uz` passes `/go/` to the API's PHP (the pattern of WP-43's `/call/` location) and writes its access log without the query string, so no `fbclid` reaches a log. 2. Server env per environment: `META_ADS_ENABLED` (false), `META_PIXEL_ID`, `META_CAPI_ACCESS_TOKEN` (a secret), `META_GRAPH_VERSION`, `META_TEST_EVENT_CODE` (staging only), `META_ADS_CAMPAIGNS` (blank = none). 3. The switch stays off until the product owner has Meta's keys and the lawyer has approved the privacy texts (WP-70) |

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
| 2 | DEC-123 | After WP-52 and WP-61; `META_ADS_ENABLED` off by default, as `OWNER_CABINET_ENABLED` (DEC-81); off means no record, no call to Meta and no privacy section |
| 3 | DEC-40, `25` §2 rule 5 | HOMI's own campaign codes, host and bot; nothing of legacy's `kvadro.app/go/…` links is kept (URL-067, `must_keep: false`) |
| 4 | DEC-49 | No new package: the Conversions API is called with Laravel's HTTP client |
| 5 | DEC-114 (the at-most-once rule of radar sends) | Not applied: a Conversions API event carries an `event_id`, and Meta drops a duplicate with the same id, so a retried event cannot count twice |

## Design

The details below are the integrator's reading of legacy's privacy text (Q-LND-015: legacy's code format, payload and
event names are unknown). Meta's API facts (endpoint, `fbc` format, `action_source`, standard event names) are written
from Meta's public documentation as the integrator knows it and are **confirmed against Meta's current documentation
at step 1**; a difference is fixed in this specification before code.

### The link `/go/{code}`

- Route `GET /go/{code}`, name `ads.go`, in the middleware group `public-pages` of WP-43 (no session, no cookie, no
  CSRF), with its own limiter `ads-go` (120 a minute per address). nginx of the landing's host passes `/go/` to the
  API's PHP; the landing app has no route there.
- `code` is a campaign code `[a-z0-9_]{1,32}` listed in `config/meta_ads.php` → `campaigns` (from
  `META_ADS_CAMPAIGNS`, a comma-separated list). An unknown or malformed code, the switch off, an over-limit address,
  or a request without `fbclid` → `302` to `https://t.me/<bot>?start=go_<code>` (an unknown code: to
  `https://t.me/<bot>` with no payload), and nothing is recorded.
- With the switch on, a known code and `fbclid` (`[A-Za-z0-9_-]{1,500}`, else treated as missing): one row in
  `ad_clicks` and `302` to `https://t.me/<bot>?start=go_<code>--c<click>`; `<click>` is the row's `token`, 16
  characters of `[a-z0-9]` from a CSPRNG. The payload is at most 3 + 32 + 3 + 16 = 54 characters of Telegram's
  `[A-Za-z0-9_-]`.
- The answer has `Cache-Control: no-store`, `Referrer-Policy: no-referrer` and no body beyond the redirect.

### Table `ad_clicks`

| Column | Type | Note |
| ------ | ---- | ---- |
| `id` | `bigint` identity | |
| `token` | `char(16)` unique | the click part of the payload |
| `campaign` | `varchar(32)` | the code |
| `fbclid` | `varchar(500)` | |
| `ip` | `inet` (PostgreSQL), `varchar(45)` on SQLite | the client address behind the trusted proxies |
| `user_agent` | `varchar(512)` | cut to 512 |
| `clicked_at` | `timestamptz` | |
| `user_id` | `bigint null`, index | set at the first start through the link |
| `start_sent_at`, `radar_sent_at` | `timestamptz null` | when each event was queued |

- Retention (`config/retention.php` of WP-47): `delete` where `clicked_at` is older than 7 days, purged hourly;
  the policy test of WP-47 then covers the table.
- Erasure (`config/erasure.php` of WP-47): `delete` by `user_id`. The bot's `/privacy` erasure (WP-56) therefore
  removes a linked click at once; an unlinked click holds no user and leaves after its 7 days.
- Telescope, the logs and error reports redact `fbclid`, `ip`, `user_agent` and the `access_token`.

### The bot start (WP-52)

- `StartPayloadParser` recognises `go_<code>` and `go_<code>--c<click>` as kind `Ad`; `user_attributions` stores
  `kind` `ad` and the raw payload, as for the other kinds. The welcome is the ordinary one.
- With a click part, the switch on, and a row with that token, younger than 7 days and with `user_id` null: the row
  gets the user's id. If the start created the user (his first start of the bot), the event `CompleteRegistration`
  is queued and `start_sent_at` set (legacy: «когда вы впервые запускаете бота по такой ссылке»; a user who had
  started the bot before gets the link but no start event — the integrator's reading of «впервые», Q-LND-015).
- A second start with the same token, or a token of another user's row, changes nothing.

### The first radar (WP-45)

After the commit of `RadarService`'s create, when the user has no other row in `radars` (the first radar he saves;
deleted radars leave no row, so a user who deleted all of them counts again — accepted, the row of his click is
gone after 7 days anyway) and a click row linked to him, younger than 7 days, with `radar_sent_at` null: the event
`Subscribe` is queued and `radar_sent_at` set. While radars are off (DEC-51) no radar is created, so this event
starts with WP-57.

### The Conversions API

- `App\Services\Ads\MetaConversions` with `queue(AdClick $click, MetaEvent $event)`; the job
  `App\Jobs\Ads\SendMetaConversion` on the `default` queue carries only the click id and the event name, reads the
  row when it runs and stops when the row is gone (purged or erased).
- One `POST https://graph.facebook.com/<META_GRAPH_VERSION>/<META_PIXEL_ID>/events` with the token, a 5 s timeout:
  `data: [{ event_name, event_time: <the moment of the start or the save>, event_id: "<token>-start" | "<token>-radar",
  action_source: "chat", user_data: { fbc: "fb.1.<clicked_at in ms>.<fbclid>", client_ip_address,
  client_user_agent } }]`, plus `test_event_code` when set. Nothing else: no Telegram id, no hashed identifiers, no
  custom data.
- A `2xx` ends the job; a `4xx` is logged (status and Meta's error code, no body) and not retried; a timeout or a
  `5xx` is retried three times with back-off (1, 5, 30 minutes), then logged once.
- `MetaAds::enabled()` is the switch and both keys set; with the switch on and a key missing the service logs one
  warning per hour and behaves as off.

### The switch, the reference field, the privacy sections

- `config/meta_ads.php` (`enabled`, `pixel_id`, `access_token`, `graph_version`, `test_event_code`, `campaigns`,
  `retention_days` = 7).
- `GET /reference` gains `meta_ads: boolean` (= `MetaAds::enabled()`); `composer openapi:export` and
  `pnpm types:generate`.
- The landing's privacy page (WP-61) renders the section «Реклама в Instagram и Facebook» in ru, uz and en while
  `meta_ads` is true, from `privacy.ads.*` keys of `messages/privacy`: legacy's text with HOMI's host, bot, the 7
  days, the two events and the `/privacy` command; the date line of the page moves with it. The bot's privacy text
  (WP-56) gets the same paragraph under the same condition. Both are marked "pending legal review" until WP-70.

## Files

- `backend/routes/pages.php` (the route), `backend/bootstrap/app.php` (the limiter)
- `backend/app/Http/Controllers/Pages/AdGoController.php`
- `backend/app/Models/AdClick.php`, its factory; the migration `create_ad_clicks_table`
- `backend/app/Services/Ads/{MetaAds,MetaConversions,MetaEvent}.php`, `backend/app/Jobs/Ads/SendMetaConversion.php`
- `backend/config/meta_ads.php`; entries in `config/retention.php`, `config/erasure.php`
- WP-52's `StartPayloadParser` and start handler; WP-45's `RadarService` (one call after the create's commit)
- `ReferenceController` / its resource; `docs/api/openapi.json`; `frontend/packages/types`
- `frontend/landing/components/privacy/AdsSection.tsx`; `packages/i18n/messages/privacy/{ru,uz,en}.json`
- the bot's privacy text of WP-56
- tests below; the env PR (`backend/.env.example`, `docs/infrastructure/environments.md`) and the nginx request

## Steps

1. Read Meta's current Conversions API documentation (endpoint, `fbc`, `action_source`, event names, deduplication,
   test events) and fix this specification where it differs; read WP-43's `/call/` route and nginx notes, WP-47's
   registries, WP-52's parser.
2. The migration, the model, the configuration, the switch and `GET /reference`'s field; registry entries and tests.
3. `/go/{code}` with its limiter and redactions; tests.
4. The payload kind, the first-start trigger, the first-radar trigger; tests.
5. The Conversions API client and job against `Http::fake()`; tests.
6. The two privacy sections behind `meta_ads`; the landing and bot tests.
7. Pint, PHPStan, `make ci-backend`, `make ci-frontend`; the security-reviewer agent reads the diff; the env PR and
   the nginx request.

## Tests

| # | Test | Cases |
| - | ---- | ----- |
| 1 | `AdGoTest` | switch off → `302` to `start=go_<code>`, no row; unknown code → plain bot link; no `fbclid` → no row; a bad `fbclid` → no row; on + known + `fbclid` → one row, `302` with `--c<token>`, `no-store`, no cookie, no session; the limiter's excess → `302` without a row |
| 2 | `AdStartTest` | a new user's start with a token links the row and queues one `CompleteRegistration`; an existing user's start links without an event; a second start, an expired row, another user's row → nothing; switch off → nothing |
| 3 | `AdFirstRadarTest` | the first radar with a linked row queues one `Subscribe`; a second radar, no row, an expired row → nothing |
| 4 | `SendMetaConversionTest` | the exact body (no Telegram id; `fbc` format; `event_id`; `test_event_code` when set); `4xx` not retried; `5xx` retried; a purged row ends the job |
| 5 | WP-47's registry and policy tests | `ad_clicks` has a rule and an erasure entry; a row of 7 days and a minute is purged |
| 6 | `ReferenceContractTest` | `meta_ads` follows the switch and the keys |
| 7 | Landing (Vitest, Playwright) and bot | the section only with `meta_ads: true`, in three languages |
| 8 | Log redaction | no `fbclid`, address or token in a log line or a Telescope entry of `/go/` and the job |

## Acceptance checklist

- [ ] With the switch off: `/go/<code>` opens the bot with `go_<code>`, no row is written, nothing is sent to Meta,
      neither privacy text has the ads section.
- [ ] On staging with the switch on and a test event code: a click with `fbclid` from a new Telegram account opens the
      bot, and Meta's test events show one `CompleteRegistration`; the first radar (once radars are on) shows one
      `Subscribe`; neither event carries a Telegram id.
- [ ] A click row is gone 7 days later, and at once after `/privacy` erasure.
- [ ] nginx logs `/go/` without the query string.
- [ ] The privacy texts are approved by WP-70 before the switch is on in production.

## Handoff

Empty — nobody has started this package.

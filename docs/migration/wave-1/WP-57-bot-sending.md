# WP-57 — Sending: pacing, outbox, quiet hours, digest, withdrawn cards, broadcasts

| Field | Value |
| ----- | ----- |
| Stage | D |
| Status | WAITING: part A merged (#215); part B (steps 8–12, the native card sample, the Mini App link reader; `rich` moved to WP-66 by B1) in its PR; production track: the four additive migrations of part B, the switch-on of part A, the staging checks of "As built (part B)" |
| Depends on | WP-53, WP-46 |
| Size | about 3 000 changed lines, L, plus about 150 for the launch link `?radar=<id>` in the Mini App (DEC-61, added by the intake of `index-CIa0Ldj2.js`). If it grows: two PRs. Part A = steps 1–7 (pacer, the sender for cards and digests, the changes in the outbox job). Part B = steps 8–12 (withdrawn edits, recheck, broadcasts). Production works after either part |
| Behaviour reference | `04` §2 (rows BOT-062, BOT-081 … BOT-084), §5, §4.2 (TXT-BOT-047, TXT-BOT-086 … TXT-BOT-088), §8 (BR-BOT-007, BR-BOT-073 … BR-BOT-080, BR-BOT-092, BR-BOT-100, BR-BOT-101); `11b` §2.3 row 9; `16` (SEC-REQ-029, SEC-REQ-040, SEC-REQ-046, SEC-REQ-047); `25` §5 row "Matching and delivery planning", §14 item 5; task files KV-TG-050 … KV-TG-055; the specification of WP-46 ("Outbox — the seam for the bot") |
| Needs from the production track | (1) Approval of two additive migrations: tables `broadcasts`, `broadcast_recipients`; column `listing_marks.taken_down_at`. (2) Review of the shared-file PR that gives the queue `notifications` its own `supervisor-delivery` in `backend/config/horizon.php`; a Horizon restart after its deploy. (3) The scheduler must run every minute on staging and production (asked by WP-46 and WP-50); two entries arrive with this package. (4) In the server env: `TELEGRAM_SEND_RATE_GLOBAL` (default 25), `TELEGRAM_SEND_RATE_PER_CHAT` (default 1), `TELEGRAM_BROADCAST_ENABLED` (default `false`); after part A of this package is deployed, switch radars on (DEC-51): set `RADAR_CREATION_ENABLED=true` and `RADAR_MATCHING_ENABLED=true` together and restart Horizon — on staging first, and on production after the staging checks of "Switching radars on" have passed (both keys were left off until a sender exists); confirm that `RADAR_STARTER_ENABLED` and `RADAR_REQUIRE_CHAT` are `true` (WP-54). (5) Before the deploy of part A: run `php artisan radar:status` and note the number of pending outbox rows — rows older than 36 hours are expired by the first run, not sent. (6) Alerts on the metrics named in "Metrics" (request detailed in WP-70). (7) For each real broadcast on production: `TELEGRAM_BROADCAST_ENABLED=true` for that run, with the first developer's approval |

## Goal

Everything the bot writes on its own reaches the user inside Telegram's limits and exactly once: a new listing that
matches a radar is pushed as a card, held during quiet hours and released as one morning digest, or collected into
the digest of the user's digest times; a card whose listing was withdrawn is edited to «Объявление снято»; the team
can send service news to users who did not opt out. WP-46 decides what is due and keeps the outbox; this package is
the sender behind it.

## Scope

In:

- `TelegramRadarSender`, the implementation of the `RadarSender` contract of WP-46: instant cards and digests.
- The send pacer: global and per-chat rate, `retry_after`, circuit breaker, an incident pause switch.
- Use of the deferral that WP-46 built into its outbox job for pacing (listed in "Design").
- Finding out that a delivered listing was withdrawn, and the edit of every delivered copy.
- Service-news broadcasts with dry run, confirmation, pacing, resume and opt-out.
- *Added by the intake of legacy release `index-BnFvC-Ft.js`:* the native body of `POST /settings/card-sample`
  (API-036, BOT-085), which replaces its stub: the sample card of WP-53 in the user's saved `card_style`, sent through
  `CardSender` and the pacer like any card; `sent: false` when the chat cannot be written or the pacer refuses. A
  per-user limit follows Q-API-067. Pushes and digests use the recipient's `card_style` too.
- The radar launch link `?radar=<id>`, end to end (DEC-61; legacy since `index-CIa0Ldj2.js`): the bot's button and
  the Mini App's reading of the link, about 150 changed lines of the Mini App on top of the size above ("Radar
  launch link" in "Design").

Out:

- Polling, matching, the delivered set, planning (instant, quiet hold, digest slot), eligibility, the outbox table,
  the claim, the release command `radar:release`, the job `DeliverRadarItems`, dropping rows when a radar is paused
  or deleted or a chat becomes unreachable — WP-46.
- The listing card, `CardSender`, the delivered-card log `bot_listing_messages`, the card buttons — WP-53.
- The starter list — WP-54 (it does not go through the outbox).
- The settings rows for quiet hours, digest times and service news — WP-56. Radar mode buttons — WP-55.
- Cut-over tools of the earlier plan (`telegram:intake …`, `delivery:cap …`, the re-send dry-run against a migrated
  log): not built; HOMI's bot has no predecessor.
- An operator screen for broadcasts and takedowns: the admin panel is not in Wave 1 (DEC-43); artisan commands
  stand in.
- The owner cabinet's request messages and the operators' notice — WP-89. They are not outbox items of WP-46 (its
  outbox is unique per user and listing and groups digests): they leave as paced jobs on `notifications` through
  this package's `TelegramPacer` and `PaceTelegramSends`, with a ledger of their own (`bot_notices`), and stop with
  `delivery:pause` like every paced send (*added by the owner-cabinet plan*).

## Decisions that bind this package

| # | Decision | Consequence here |
| - | -------- | ---------------- |
| 1 | DEC-43 — radars with delivery are in Wave 1 | All five outbound handlers are built. None was ever observed in legacy (`04` §5), so each format is closed by specification with its question cited, and can change when someone captures the legacy message |
| 2 | `25` §5 — the matcher polls the listing source | A match appears when the poll of WP-46 finds the listing (every five minutes per filter set), not when it was published. `delivery_lag_seconds` is measured from publication and includes the poll interval |
| 3 | DEC-51, WP-45, WP-46, WP-48 — radar creation and matching stay off until this package is deployed | No radar can exist on staging or production before the switch, so the outbox is empty at the first run. This package switches both on, together, after its part A is deployed (section "Switching radars on"), and from then on the Mini App and the bot offer radars. The age guard still exists for rows planned while the sender was missing, paused or failing: an item older than `delivery.max_age_hours` (36) is failed as `expired`, never sent |
| 4 | `25` §4.5 — `source_unavailable` | A send that needs the listing source and cannot get it fails as transient; the outbox retries after 1, 5 and 15 minutes and gives up at the fifth attempt (WP-46) |
| 5 | `25` §4.4, RK-27 — demo marker | A push or digest built from stub data carries the marker through the renderer of WP-53. Matching itself is off while the feed is on the stub driver (WP-46) |
| 6 | DEC-33 | Tests and local runs use the fake Bot API and the stub source |
| 7 | DEC-20 (open: cap on instant cards per radar per hour) | Off (`delivery.instant_cap_per_radar_per_hour` of WP-46 is `null`). The pacer does not know radars |
| 8 | DEC-22 (open: operator roles) | Until roles exist a broadcast needs a one-time token and, on production, the env switch set by the production track |
| 9 | `25` §14 item 5 | The wave is done only when an instant card, a digest and a quiet-hours release were each observed on production; the checklist has a line for each |
| 10 | DEC-45, DEC-46 | Checked inside Telegram on staging and production |
| 11 | DEC-61 — the launch link `?radar=<id>` is built with the bot | This package builds both halves: the `web_app` button that carries the link and the Mini App's reading of it. Whether the legacy bot sends such links, and from which message, is open (`04` Q-BOT-050) |

### Decided by the lead before the build (2026-12-13)

WP-46, WP-53, WP-55, WP-56 and WP-88 were merged after this specification was written. A read of the code as built
(Codex, research role) found the differences below. These decisions reconcile them and win over older lines.

- **A0. Split.**
  - **Part A** is this PR: steps 1 and 3–7. It covers the pacer, `DeliveryPause`, `PaceTelegramSends`, the sender
    for cards and digests, `DigestComposer` with the bot half of the launch link (`digest.more` →
    `MiniAppUrl::radar()` / `home()`), the binding, `delivery:reconcile` and `RadarSwitchOnTest`.
  - **Part B** is a second PR: steps 8–12, plus `card_style` in rendering, the native `POST /settings/card-sample`
    and the Mini App's reader of `?radar=<id>`.
  - Step 2 is the shared-file PRs #213 (`supervisor-delivery`) and #214 (the three env keys).
  - Pushes and digests of part A render the card as WP-53 does today. `card_style` is not applied anywhere yet, and
    applying it is part B.
- **A1. Send at most once** (WP-46, DEC-114, "after a rare crash a card may not arrive, but none arrives twice"). The
  Goal's "exactly once" means at most once.
  - An outcome that is not a definite refusal is not a `SendFailed`: it propagates as any other exception, and WP-46
    records `unknown_outcome`, keeps the ledger row and never re-sends. That covers a timeout, a `5xx`, and a
    connection dropped after the request was written.
  - Such an outcome still counts one breaker failure in the pacer before it propagates.
  - The outcome table's row "`5xx`, transport error → `SendFailed('telegram_unavailable', false)`" is replaced by
    this rule.
  - The client's `ServerError` and `TransportError` do not say whether the request reached Telegram, so both are
    ambiguous. No transport failure is turned into a `SendFailed`.
- **A2. One attempt per paced send; `CardSender` is not changed.**
  - A paced send calls the Bot API without the client's own retries, so no paced send sleeps.
  - `TelegramRadarSender` builds its own `CardSender` over `new TelegramBot($client->withoutRetries())`, using the
    seam of WP-50 that `ShareService` already uses. Its digest goes through the same bot. `CardSender.php` and the
    container binding of `TelegramBot` stay as they are.
  - `CardSender::send()` catches only `ChatUnreachable`: a `TooManyRequests`, a `ServerError` and a `TransportError`
    reach the sender.
  - A `429` goes to the pacer: `tg:pause_until`, then `SendDeferred(retry_after)`.
  - `CardSender`'s own second calls are taken as they are: a `file_id` refused with `400` sent again from the address,
    and a cover refused with `400` sent as text. Each follows a definite refusal, so nothing is delivered twice. A
    refused call delivers no message, so the per-chat rule still holds.
- **A3. `CardSender` returns `CardSendResult`, and the sender adapts it:**

  | `CardSendResult` | Signal |
  |---|---|
  | `sent` with a message id | `SentMessage(chatId, messageId)` |
  | `sent` without a message id | an exception that is not a `SendFailed` (A1: the outcome is unknown) |
  | `blocked` | `SendFailed('chat_unreachable', true)`; `CardSender` already logged the copy as failed and raised `ChatUnreachable`, so the sender does not raise it again |
  | `not_found` | `SendFailed('listing_gone', true)` |
  | `source_unavailable` | `SendFailed('source_unavailable', false)` |

  `source_unavailable` and `not_found` come only from the card lookup, before any Bot API call, so retrying them never
  sends twice.
- **A4. Digest size.** WP-46 already claims at most `delivery.digest_max_items` (50) items per digest send and sends
  the rest in the next run; that is unchanged.
  - `DigestComposer` shows at most `delivery.digest_max_rows` (30) rows that fit within 4 096 characters.
  - The claimed items it does not show count as delivered: they are in the ledger, and the Mini App's radar feed
    shows them. A `digest.more` line «ещё N — в приложении» with the `web_app` button says so.
  - Only the shown rows get a `bot_listing_messages` row.
  - Test 7 ("45 items → 30 rows, 45 outbox rows sent") stands.
- **A5. Metrics.** `MetricLabels` allows only `method`, `result`, `status` and `type`.
  - Add the labels `cause` and `reason` to its allow-list, each with a fixed list of values. No user id, chat id or
    listing id is ever a label.
  - `delivery_lag_seconds` and `delivery_release_lag_seconds` are gauges (last value), because `BotMetrics` has no
    histogram (as WP-88); write this into Handoff.
- **A6. `RadarSwitchOnTest`.**
  - `radar:poll` and `PollFilterSet` refuse the stub and `legacy.fake` feeds (WP-46), so the test does not poll. It
    plans the item through WP-46's planner (`DeliveryPlanner` or the outbox it fills) for a radar created through
    `POST /radars`, and delivers it through the real `DeliverRadarItems`.
  - With both switches off it checks the rest of the row: `POST /radars` → `403 radars_disabled`, `radar:poll` and
    `radar:release` dispatch nothing, nothing is sent, and `GET /reference` reports `radars_enabled`.
- **A7. Switching off.** "writes are refused again" excludes `DELETE /api/v1/radars/{id}`, which the switch does not
  guard (WP-55). The text of "Switching radars on" is read with that exception.
- **A8. Age guard.** WP-46 has no 36-hour guard, so the sender's guard 1 adds it with `delivery.max_age_hours` (36).
  For a digest the age is the oldest item's.
- **A9. Quiet hours.** WP-46's claim already turns an instant item that falls inside quiet hours into `quiet_hold`. The
  sender's guard 3 stays as a defence. It must never defer the morning digest, whose `release_at` is the end of the
  window.
- **A10. Names.**
  - `ChatReachability::markBlocked(User, string $reason)` lives in `App\Services\Radar`.
  - `ChatUnreachable(int $userId)` already drops the outbox (WP-46's listener).
  - `ListingSource::previews(array $numbers, SourceContext $context)` returns summaries keyed by number; unknown
    numbers are absent.
  - The number buttons of a digest use WP-53's `OpenListingByNumber` callback with the number in base 36, as that
    handler reads it.
- **A11. Config.** `config/telegram.php` gains `pacing` (`global_per_second` from `TELEGRAM_SEND_RATE_GLOBAL`, blank =
  25; `per_chat_per_second` from `TELEGRAM_SEND_RATE_PER_CHAT`, blank = 1; and the breaker and release keys) and
  `broadcast_enabled` (`TELEGRAM_BROADCAST_ENABLED`, false, read by part B). `config/delivery.php` gains part A's
  keys: `max_age_hours`, `show_radar_title` and `digest_max_rows`.
- **A13. The digest's copies.**
  - `sendDigest` sends one `sendMessage` and never a second part. `DigestComposer` measures the text in all three
    locales the way `Html::TEXT_LIMIT` (4 096) is measured, and stops adding rows before it.
  - The sender writes one `bot_listing_messages` row per shown row: origin `digest`, the digest's `message_id`,
    `is_photo` false. `CardSender` writes the rows of cards only.
- **A14. Pacer keys stay out of Telescope.**
  - The pacer's keys (`tg:pace:*`, `tg:pause_until`, the breaker's keys) carry a chat id, so they join the
    `SENSITIVE_KEYS` of `TelescopeServiceProvider` for the cache and Redis watchers, with a test.
  - No log line, metric label or job tag carries a chat id or user id.
- **A12. Part B decides later:**
  - the wording of `delivery:withdraw` against WP-56's public promise ("a request is passed to the service the
    listing comes from");
  - the owner-listing bridge (`OwnerListingWithdrawn` also fires for a pause);
  - the digest re-render for withdrawals: `bot_listing_messages` has no row order or content snapshot.

## Design

### What WP-46 provides, as written there

| Piece | Name | Used here for |
| ----- | ---- | ------------- |
| Outbox contract | `App\Services\Delivery\Contracts\RadarOutbox`: `dueUsers`, `dueFor`, `claim`, `markSent`, `markFailed` | not called here; the job of WP-46 calls `defer` when this sender defers |
| Sender contract | `App\Services\Delivery\Contracts\RadarSender`: `sendCard(User, OutboxItem): SentMessage`, `sendDigest(User, list<OutboxItem>): SentMessage` | implemented here; the binding replaces `NullRadarSender` |
| Item and result | `OutboxItem` (`id`, `userId`, `radarId`, `listing`, `kind`, `matchedAt`, `releaseAt`), `SentMessage` (`chatId`, `messageId`) | |
| Failure signal | `App\Exceptions\Delivery\SendFailed` (`reason`, `permanent`) | thrown by the sender |
| Delivery job | `App\Jobs\Radar\DeliverRadarItems`, unique per user until processing starts (`ShouldBeUniqueUntilProcessing`, WP-46): claims each due item, calls the sender, marks the result; groups `quiet_hold` and `digest` items of one `release_at` into one digest | unchanged; its deferral path is described below |
| Release | `radar:release` every minute; the listener on `DeliveryDue` | unchanged |
| Chat lost | `App\Events\Telegram\ChatUnreachable` and its listener | the sender raises the event through `ChatReachability` of WP-52 |
| Ledger | `DeliveryLedger` with table `radar_deliveries` | read by `delivery:reconcile` |

The claim (with eligibility and the ledger insert) happens in WP-46 before the sender is called, so a retry, a
duplicate `DeliveryDue` or a crash after Telegram accepted a message cannot produce a second card: the ledger row
stays, and a second claim is refused as `duplicate`.

### What WP-46 already provides for pacing

| # | Already in WP-46 | Why |
| - | ---------------- | --- |
| 1 | `RadarOutbox::defer(OutboxItem $item, int $seconds): void` and its implementation in `DatabaseRadarOutbox`: clears the claim and the ledger claim as a transient failure does, sets `release_at = now + seconds`, counts **no** attempt | Waiting for a free slot of the pacer is not a failure. With `markFailed` a large fan-out would use up the five attempts and drop deliveries |
| 2 | `DeliverRadarItems` catches `App\Exceptions\Delivery\SendDeferred` (a subclass of `SendFailed` with `retryIn`): it defers the item (for a digest, every item of the group), stops the loop for this user and dispatches itself again with that delay | One job, one message; the rest of the user's items follow at the per-chat rate |
| 3 | `DeliverRadarItems` runs on the queue `notifications`, not on `telegram` | `telegram` processes users' updates. A fan-out of thousands of delivery jobs in front of them would make the bot slow to answer |

The queue `notifications` exists today inside `supervisor-default`. The shared-file PR gives it `supervisor-delivery`
(connection `redis`, two processes locally and on staging, four on production, `tries` 1, `timeout` 60).

### Sender

`App\Services\Delivery\TelegramRadarSender implements RadarSender`. Before any Bot API call it runs the guards in
this order; each stops the send by throwing:

| # | Guard | Throws |
| - | ----- | ------ |
| 1 | `matchedAt` older than `delivery.max_age_hours` (36) | `SendFailed('expired', permanent: true)` |
| 2 | `DeliveryPause::isOn()` (the incident switch) | `SendDeferred(60)` |
| 3 | now is inside the user's quiet window (`QuietWindow` of WP-40) | `SendDeferred(seconds until the window ends)` — the planner normally prevents this; the guard covers a window switched on after planning |
| 4 | `TelegramPacer::reserve($chatId)` is not `allowed` | `SendDeferred($retryIn)` |

`sendCard()`: `CardSender::send($user, $number, CardOrigin::Instant, $radar, heading: null)` of WP-53, which renders
the card, sends it and writes the row of `bot_listing_messages`; returns `SentMessage`.

`sendDigest()`: `DigestComposer` builds the message from `ListingSource::previews()` of the items' numbers; one
`sendMessage`; then one row of `bot_listing_messages` per listed listing with origin `Digest` and the digest's
`message_id`; returns `SentMessage`.

How outcomes become signals for the outbox:

| Outcome | Signal |
| ------- | ------ |
| sent | `SentMessage` |
| `429` with `retry_after` | the pacer stores `tg:pause_until`; `SendDeferred(retry_after)` |
| `403` (bot blocked, user deactivated) | `ChatReachability::markBlocked()` of WP-52 and the event `ChatUnreachable`; `SendFailed('chat_unreachable', true)` |
| another `400` | `SendFailed('bad_request', true)` |
| `5xx`, transport error | one breaker failure; `SendFailed('telegram_unavailable', false)` |
| card lookup: source unavailable | `SendFailed('source_unavailable', false)` |
| card lookup: listing withdrawn or unknown | `SendFailed('listing_gone', true)`; for a digest the row is left out, and a digest with no row left is `SendFailed('empty', true)` |
| the user no longer exists | `SendFailed('user_gone', true)` |

A permanent failure releases the ledger claim (WP-46), so nothing counts as delivered that never reached the chat.

`DigestComposer` (`App\Services\Delivery\DigestComposer`):

| Part | Content |
| ---- | ------- |
| Header | `digest.header` — «📬 Подборка: N новых»; `digest.header_morning` when the group holds a `quiet_hold` item (TXT-BOT-087, never observed; Q-BOT-003, closed by specification; the product owner approves the wording) |
| Groups | when the items belong to several radars, rows under each radar's title (`RadarTitle` of WP-55) |
| Rows | the row format of the starter list (TXT-BOT-035, WP-54): `<n>. 2-комн. квартира · Юнусабад · $700 · @<канал> · 30.10 17:00`, newest first, price in the user's currency, every value escaped |
| Buttons | numbers five per row, data `k1:ln:<n>:n` — `OpenListingByNumber` of WP-53 sends the card as a new message with origin `Number` |
| Cap | `delivery.digest_max_rows` = 30 and never more than fits 4 096 characters; then the line `digest.more` with a `web_app` button to the Mini App: `MiniAppUrl::radar(<radar id>)` when the digest belongs to one radar, else `MiniAppUrl::home()` (DEC-61). Items beyond the cap were claimed by the outbox and count as delivered, so they do not flood the next digest |

One digest per user and slot across all radars (the grouping of WP-46); a single held item still arrives as a digest
of one; an empty digest is never sent (Q-BOT-003, closed by specification). Pushes are sent with sound. A heading
with the radar title is added to a push only when `config('delivery.show_radar_title')` is true (default false;
Q-BOT-002).

### Radar launch link (DEC-61)

Legacy reads the page query `?radar=<id>` since `index-CIa0Ldj2.js` and opens the search with that radar's filters
(`03` BR-APP-107; its defects: LB-APP-079, LB-APP-080). HOMI builds the link and its reader together, here.

- **Bot.** The `web_app` button of the digest's `digest.more` line opens `MiniAppUrl::radar(<radar id>)` of WP-52
  when the digest belongs to one radar, and `MiniAppUrl::home()` otherwise. A radar push gets such a button only if
  the operator's answer says that legacy has one (`04` Q-BOT-050). HOMI's radar ids are ULIDs.
- **Mini App.** `lib/deeplinks/parse.ts` reads `radar` (a ULID; anything else is ignored). `lib/deeplinks/launch.ts`
  and `features/shell/LaunchRedirector.tsx` replace the address by the radar's feed (`radarFeedHref` without
  `from=radar`, so there is no return state) when the launch names no listing, radars are on and `GET /radars` holds
  the id. A miss, an error and a launch that names a listing change nothing: the listing link wins.
- This closes row 36 of `wave-1/baseline.md` ("Built code behind the pin").

### Pacer

- `App\Services\Delivery\TelegramPacer::reserve(int $chatId): PaceDecision` — `allowed`, or `retryIn(seconds)`.
  Laravel's `RateLimiter` and `Cache` on the default cache store — Redis on the servers, `array` in tests; no raw
  Redis command, because CI starts no Redis service. Keys: `tg:pace:global:{bot_id}` (per second),
  `tg:pace:chat:{bot_id}:{chat_id}` (per second), `tg:pause_until:{bot_id}` (set after a `429`),
  `tg:breaker:{bot_id}`, `tg:pace:waiting:{bot_id}` (a counter of deferred sends).
- `retryIn` when the global rate is used up is `ceil(waiting / global_per_second)`, at least 1 and at most
  `max_release_seconds`, so a large fan-out spreads out instead of every job retrying in the same second.
- Config `telegram.pacing`: `global_per_second` (`TELEGRAM_SEND_RATE_GLOBAL`, 25 — the rest of Telegram's about 30
  per second stays for replies to user actions, which do not pass the pacer), `per_chat_per_second`
  (`TELEGRAM_SEND_RATE_PER_CHAT`, 1), `breaker_threshold` (20 failures of kind `429` or `5xx` in 60 seconds),
  `breaker_open_seconds` (60), `max_release_seconds` (60).
- Breaker open: `reserve()` answers `retryIn(breaker_open_seconds)`; one log line and one metric per opening; after
  the open time one probe send goes through and closes it on success.
- `App\Services\Delivery\DeliveryPause` with `php artisan delivery:pause on|off|status` (`on` and `off` need `--by=` and
  `--reason=` since 2026-12-25 and write an `operator_actions` row; cache key `delivery:paused`). While on, nothing paced is sent and items stay due. It is an incident switch (WP-71 uses it),
  not a rate cap.
- `App\Jobs\Middleware\PaceTelegramSends` applies the same pacer to the jobs of this package that are not outbox
  items (`EditCardWithdrawn`, `SendBroadcastBatch`): not allowed → `$job->release($seconds)`; `429` → release for
  `retry_after`; `403` → `ChatUnreachable`, no retry; another `400` → failed, no retry; `5xx` → release after 5, 15,
  60 seconds. These jobs: queue `notifications`, `tries` 5, `retryUntil` 6 hours.
- No job ever sleeps (architecture test over `app/Jobs`).

### Switching radars on (DEC-51)

Until here `config('radar.creation_enabled')` (WP-11) and `config('radar.matching_enabled')` (WP-46) are off on
staging and production: the radar methods refuse writes (WP-13, WP-45), the Mini App shows "soon" (WP-30) and the
bot answers `bot.radar.soon` (WP-51). Once part A is deployed and the sender is bound, per environment, staging
first:

1. `php artisan radar:status` — no pending rows are expected; note the number.
2. The production track sets `RADAR_CREATION_ENABLED=true` and `RADAR_MATCHING_ENABLED=true` in the server env and
   restarts Horizon. php-fpm reads the env on every request, so the API follows at once; the Horizon workers,
   which run the bot's handlers and the poll jobs, read it only at start (`docs/infrastructure/deployment.md`).
3. Check: `GET /api/v1/reference` reports `radars_enabled: true`; `/new` opens the wizard; the Mini App shows the
   radar tab instead of "soon" once its cached reference data has expired (about ten minutes, WP-22).
4. Run the passes inside Telegram that waited for this switch: the radar lines of the Mini App (WP-30 — the
   follow nudge, the return banner and the radar card in the search list among them, rows 26 … 31, 40, 46 and 47
   of WP-33 — with the lines of WP-45 and of WP-48 part D that point here), the wizard (WP-54), the radar screens and free text
   (WP-55), and the step «Уточним радар» of WP-65 with its 14 scenarios in WP-33 (*added by the intake of
   `index-BUU2_cHg.js`*). Then the delivery lines of this package's checklist.
5. Production: steps 1 – 4 again, after staging passed.

Going back is the same two keys unset and a Horizon restart: writes are refused again, the lists answer empty
(the radars stay stored and come back with the next switch-on) and no new match is planned. If cards are going
out wrongly, `delivery:pause on --by= --reason=` comes first. `RADAR_STARTER_ENABLED` and `RADAR_REQUIRE_CHAT` are not touched
here: WP-54 switched them on.

### Withdrawn listings

How HOMI learns of a withdrawal in Wave 1 — legacy sends no events:

1. Event `App\Events\Listings\ListingWithdrawn(int $number, string $cause)` with `cause` ∈ `source`, `takedown`.
   No earlier package defines it; this package creates it.
2. `App\Jobs\Delivery\RecheckDeliveredListings`, command `delivery:recheck-delivered`, scheduled every 15 minutes:
   takes listing numbers that have `sent` rows in `bot_listing_messages` younger than `delivery.recheck_days` (14)
   and were not checked for `delivery.recheck_interval_hours` (6), asks `ListingSource::previews()` in batches of
   50, at most `delivery.recheck_max_batches` (10) per run, in `SourceContext::system()` so the calls take the
   background share of the legacy budget (WP-41). A listing that is withdrawn, or that the source no longer knows
   (it is marked gone in `listing_refs`, WP-42), dispatches `ListingWithdrawn($number, 'source')`. The time of the
   last check is kept per number as the cache key `delivery:rechecked:{number}` with a TTL of
   `recheck_interval_hours` (a number is skipped while its key exists; no Redis sorted set, see "Pacer"). When the
   legacy breaker is open the run ends at once.
3. `php artisan delivery:withdraw {number} --cause=takedown --by= --reason=` for an author's request made to HOMI (a number of
   an owner listing is refused since 2026-12-25; `owner:hold` and `owner:withdraw` are for those): dispatches the
   event and marks the listing so that HOMI stops showing it. WP-44 has no mark kinds: `listing_marks` holds
   `listing_number` and `rented_at` only. This PR adds the nullable column `listing_marks.taken_down_at` (additive
   migration) and makes `EloquentOverlayData::rentedByVotes()` of WP-44 return such numbers too, also while the
   rented detector is off. Until the admin panel exists this is the operator's tool (SEC-REQ-040).
4. The status changes of a HOMI owner listing (WP-84) raise the same event through WP-89's listener: `source` when it
   is removed, let or held (by the operators or by votes), `takedown` when the operators withdraw it (votes only hold
   it), nothing when it is paused. So its sent cards become «Объявление снято» as any other listing's
   (*added by the owner-cabinet plan*).

Editing:

- `App\Listeners\Delivery\FanOutWithdrawnEdits` (queued on `notifications`) walks the `sent` rows of the number in
  chunks of 500 and dispatches one `App\Jobs\Delivery\EditCardWithdrawn` per message (paced by the middleware). It
  also deletes the unsent outbox rows of that listing number.
- `App\Services\Delivery\CardEditor`: a card message is edited to the withdrawn variant of WP-53 — the title row
  plus `card.withdrawn` «🚫 Объявление снято» (TXT-BOT-047, never observed; Q-BOT-031, closed by specification) and
  no keyboard: `editMessageCaption` for a photo card, `editMessageText` for a text card.
- Cause `takedown`: a photo card is edited with `editMessageMedia` to the neutral placeholder of the asset registry
  (WP-51); the original text, the photo and any phone do not remain in the message (BR-BOT-092).
- A digest message is re-rendered from its log rows with the withdrawn row replaced by `<n>. digest.row_withdrawn`
  and its number button removed; several withdrawals of one digest within a minute are one edit.
- Result per row: state `edited_withdrawn` with `edited_at`; `400 message is not modified` the same; `message can't
  be edited` or `message to edit not found` → `edit_failed`, no retry; `403` → `ChatUnreachable`. The two states are
  added to `CardMessageState` of WP-53.
- A second event for the same number finds no `sent` row and does nothing. A listing that becomes active again does
  not revert edited cards.

### Broadcasts

- Tables: `broadcasts` (`id` ULID, `audience` string 32, `texts` json with `ru`, `uz`, `en`, `created_by` string
  64, `dry_run_count`, `confirm_token_hash`, `confirmed_at`, `status` string 16: `draft`, `counted`, `running`,
  `paused`, `done`, timestamps) and `broadcast_recipients` (`broadcast_id`, `user_id`, `status` string 16:
  `pending`, `sent`, `blocked`, `failed`, `skipped`, `message_id`, `attempted_at`; unique `broadcast_id` +
  `user_id`). Models with factories. `broadcast_recipients` is added to `config/erasure.php` of WP-47 (strategy
  `delete`), and both tables to `config/retention.php` (`kept`: "audit of what was sent, no text of a user";
  `RetentionRegistryTest` of WP-47 fails without the entries).
- `App\Services\Delivery\BroadcastService`: `draft()` (texts in all three languages, Telegram HTML allow-list only,
  `https` links to allow-listed hosts only, at most 4 096 characters), `dryRun()` (stores the count, returns a
  one-time token), `confirm($token)`, `start()` (materialises recipients in chunks, dispatches
  `App\Jobs\Delivery\SendBroadcastBatch` of at most 100 recipients, paced), `pause()`, `resume()`.
- Audience `service_news`: users with `service_news = true` (WP-56), `bot_chat_state` active (WP-52), not refused
  by the access gate. A new audience is added only in code.
- `SendBroadcastBatch` checks the opt-out and reachability again per recipient at send time (`skipped`), sends the
  text of the recipient's language, records the result; a restarted batch skips rows that are not `pending`.
- Commands: `telegram:broadcast draft --audience= --ru= --uz= --en=`, `dry-run {id}`, `confirm {id} --token=
  --i-understand`, `status {id}`, `pause {id}`, `resume {id}`. On `APP_ENV=production` `confirm` refuses unless
  `config('telegram.broadcast_enabled')` (`TELEGRAM_BROADCAST_ENABLED`, default `false`; the key WP-71 checks) is
  true.
- The message body is never logged; logs and metrics carry counts. The content of a broadcast (TXT-BOT-088) is
  written by the team for each sending and is not a catalogue text.

### Metrics, schedule, configuration

Metrics through `BotMetrics` of WP-50, no user or chat id as a label: `telegram_send_total{method, result}`,
`telegram_breaker_open_total`, `telegram_send_deferred_total{cause}`, `delivery_lag_seconds` (publication → send),
`delivery_release_lag_seconds` (now − `releaseAt`), `delivery_failed_total{reason}`, `delivery_unlogged_claims`,
`card_edit_total{result}`, `broadcast_recipients_total{status}`.

`php artisan delivery:reconcile`, every ten minutes: counts rows of `radar_deliveries` with origin `instant` or
`digest`, without a message id, older than ten minutes — a claim whose send never reported back. It sets the metric
`delivery_unlogged_claims` and writes one log line with the number. It never re-sends.

`backend/routes/console.php`: `delivery:reconcile` every ten minutes; `delivery:recheck-delivered` every fifteen
minutes.

`backend/config/delivery.php` (file of WP-46), added keys: `max_age_hours` (36), `show_radar_title` (false),
`digest_max_rows` (30), `recheck_days` (14), `recheck_interval_hours` (6), `recheck_max_batches` (10).

New catalogue keys (ru, uz, en): `digest.row_withdrawn`, `card.withdrawn_toast`. `digest.header`,
`digest.header_morning`, `digest.row`, `digest.more` and `card.withdrawn` are keyed by WP-51 as drafts; this package
finalises their wording.

## Files

All paths under `backend/`.

- `app/Services/Delivery/{TelegramRadarSender,TelegramPacer,PaceDecision,DeliveryPause,DigestComposer,CardEditor,BroadcastService}.php`
- `app/Jobs/Middleware/PaceTelegramSends.php` (`app/Exceptions/Delivery/SendDeferred.php` is not new: WP-46
  creates it next to `SendFailed.php`)
- `app/Jobs/Delivery/{RecheckDeliveredListings,EditCardWithdrawn,SendBroadcastBatch}.php`
- `app/Listeners/Delivery/FanOutWithdrawnEdits.php`, `app/Events/Listings/ListingWithdrawn.php`
- `app/Console/Commands/Delivery/{PauseCommand,ReconcileDeliveries,RecheckDeliveredCommand,WithdrawCommand}.php`,
  `app/Console/Commands/Telegram/BroadcastCommand.php`
- `app/Models/{Broadcast,BroadcastRecipient}.php`, their factories,
  `database/migrations/<date>_create_broadcasts_tables.php`
- Code of WP-46, not changed: `RadarOutbox::defer`, the deferral path and the queue `notifications` of
  `app/Jobs/Radar/DeliverRadarItems.php` exist since WP-46 ("What WP-46 already provides for pacing");
  `app/Models/ListingMark.php` and `app/Services/Personal/EloquentOverlayData.php` of WP-44 are changed
  (`taken_down_at`), with `database/migrations/<date>_add_taken_down_at_to_listing_marks_table.php`
- `app/Enums/Delivery/CardMessageState.php` (two states added), `app/Providers/AppServiceProvider.php` (binding
  `RadarSender` → `TelegramRadarSender`)
- `config/telegram.php` (`pacing`), `config/delivery.php`, `config/erasure.php`, `config/retention.php`,
  `routes/console.php`,
  `lang/{ru,uz,en}/bot.php`
- Shared files, each in its own small PR: `config/horizon.php` (`supervisor-delivery`), `.env.example` (three keys)
- `tests/Unit/Telegram/PaceDecisionTest.php`, `tests/Unit/Delivery/DigestComposerTest.php`,
  `tests/Arch/NoSleepInJobsTest.php`
- `tests/Feature/Delivery/{TelegramPacerTest,TelegramRadarSenderTest,InstantDeliveryTest,QuietHoursDeliveryTest,DigestDeliveryTest,OutboxDeferTest,DeliveryReconcileTest,RecheckDeliveredTest,WithdrawnCardEditTest,BroadcastTest,RadarSwitchOnTest}.php`
- `tests/Fixtures/Bot/transcripts/{push,digest,digest-morning,card-withdrawn}.json`
- `docs/infrastructure/telegram-webhook.md` (section "Outbound sending": limits, switches, commands)
- Mini App, for the radar launch link (paths under `frontend/app/`): `lib/deeplinks/{parse,launch}.ts`,
  `features/shell/LaunchRedirector.tsx`, `tests/deeplinks/*`, one case in `e2e/launch.spec.ts`

## Steps

Generators always with `--no-interaction`; tests first inside each step; Pint after every PHP edit.

Part A.

1. Read the specification and the code of WP-46 (the outbox contracts, `DeliverRadarItems`, its tests) and of WP-53
   (`CardSender`); read `.ai/agents/telegram-bot-engineer.md` rule 8 and the skills `laravel-queues` and
   `configuring-horizon`. Write into "Handoff" anything that differs from "What WP-46 provides".
2. The shared-file PRs: `supervisor-delivery`; the three env keys.
3. `TelegramPacer`, `PaceDecision`, `DeliveryPause`, `delivery:pause`, `PaceTelegramSends`; `TelegramPacerTest`,
   `NoSleepInJobsTest`.
4. Confirm in the code of WP-46 that `SendDeferred`, `RadarOutbox::defer` and the deferral path of
   `DeliverRadarItems` on the queue `notifications` exist as its specification says; add only what is missing and
   say so in the PR; `OutboxDeferTest`. The tests of WP-46 stay green.
5. `TelegramRadarSender::sendCard` with the guards and the outcome table; `TelegramRadarSenderTest`,
   `InstantDeliveryTest` (through the real job of WP-46), transcript `push.json`.
6. `DigestComposer`, `TelegramRadarSender::sendDigest`; `DigestComposerTest`, `DigestDeliveryTest`,
   `QuietHoursDeliveryTest` on a frozen clock in Asia/Tashkent; transcripts.
7. Bind the sender; `delivery:reconcile`; `RadarSwitchOnTest`; `make ci-backend`; PR A; deploy. Then the procedure
   of "Switching radars on", on staging and after it on production: the two env keys, the passes that waited for
   the switch, and the delivery checks — a radar that matches fresh listings shows one instant card; the same
   radar in digest mode shows a digest at the next slot; with quiet hours covering the current hour nothing
   arrives until the window ends, then one morning digest.

Part B.

8. `ListingWithdrawn`, `RecheckDeliveredListings` with its schedule entry; `RecheckDeliveredTest`.
9. `CardEditor`, `FanOutWithdrawnEdits`, `EditCardWithdrawn`, the two states, the press on a withdrawn copy
   (`card.withdrawn_toast` in the card handler of WP-53); `WithdrawnCardEditTest`, transcript.
10. `delivery:withdraw` with the mark of WP-44.
11. The broadcasts migration, models, `BroadcastService`, `SendBroadcastBatch`, `telegram:broadcast`, the erasure
    entry; `BroadcastTest`.
12. The outbound section of `docs/infrastructure/telegram-webhook.md`; `make ci-backend`; review by the
    `security-reviewer` agent (pacing, broadcast safety, logs); PR B; deploy; a broadcast to the developers' own
    accounts on staging.

## Behaviour to reproduce

Owned: handlers BOT-062, BOT-081 … BOT-084; texts TXT-BOT-047, TXT-BOT-086 … TXT-BOT-088. No buttons. The card and
its buttons (TXT-BOT-044) belong to WP-53.

| # | Scenario | What the user sees | Rules, questions |
| - | -------- | ------------------ | ---------------- |
| 1 | A new listing matches an active radar in instant mode, outside quiet hours (BOT-081) | One card per listing, as a new message with sound, the same card a number button opens (TXT-BOT-086 = the card). No radar name | BR-BOT-100, BR-BOT-101; Q-BOT-002 |
| 2 | The same listing matches two radars of the user, or the due signal arrives twice | One card | the outbox and the ledger are unique per user and listing |
| 3 | The match falls into the user's quiet hours (BOT-083) | Nothing during the window. Within about a minute after its end one message «📬 Подборка…» in the morning variant with everything held, newest first | BR-BOT-077; Q-BOT-003 |
| 4 | The radar is in digest mode (BOT-082) | At the user's digest hours (Asia/Tashkent) one digest for all digest radars: header, rows, number buttons; a number opens the card as a new message and the digest does not change | BR-BOT-074, BR-BOT-078; Q-BOT-003 |
| 5 | Nothing new for a slot | No message | closed by specification |
| 6 | More than 30 new listings for a slot | 30 rows and the line `digest.more` with a button to the Mini App; the rest counts as delivered | closed by specification |
| 7 | A delivered listing is withdrawn at the source (BOT-062) | Every copy in the chat — push, opened by number, from `/fav`, by deep link — becomes the title row and «🚫 Объявление снято» (TXT-BOT-047) without buttons, within the recheck interval. A digest row becomes «снято» and loses its number button | BR-BOT-092; Q-BOT-031 |
| 8 | A listing is taken down at the author's request | As row 7, and the photo is replaced by a neutral image; the original text and phone are gone from the message | BR-BOT-092, SEC-REQ-040 |
| 9 | A button is pressed on a copy that could not be edited | Toast `card.withdrawn_toast`, the keyboard is removed | closed by specification |
| 10 | The team sends service news (BOT-084) | Users with «Новости сервиса: Присылать» get the text in their language (TXT-BOT-088); users with «Не присылать» get nothing, also when they switched it after the sending started | BR-BOT-080; Q-BOT-004 |
| 11 | The user blocked the bot | Nothing is sent again; the user's pending items are dropped by WP-46; radars stay as they are (Q-BOT-012, closed by specification) | BR-BOT-007 |

Edge cases and limits:

- The bot writes on its own only for pushes, digests, news and the poll of WP-55 (BR-BOT-007). Pacing never adds a
  message.
- Never more than `global_per_second` paced sends in a second and never two paced messages to one chat within a
  second. After a `429`, no paced call before `retry_after` has passed (SEC-REQ-029).
- A listing × thousands of users: the jobs are deferred in waves by the pacer; no item is failed for waiting.
- A radar switched from digest to instant keeps its pending digest rows for the next slot; no burst of cards.
- A paused or deleted radar: its unsent rows are deleted by WP-46; one that slips through fails the claim.
- The scheduler was down over a slot: the next `radar:release` run sends the overdue group once; a group older than
  36 hours is expired instead.
- Price changes and re-posts do not trigger a delivery in Wave 1: only listings new to the poll do (WP-46;
  Q-BOT-033).
- Favourite notifications (price drop, removal) do not exist in legacy and are not built (`04` §5).
- Messages too old for Telegram to edit end as `edit_failed`; they are counted, never retried in a loop.
- All times are Asia/Tashkent wall-clock, stored in UTC; there is no per-user time zone.

No legacy defect of `04` §9 concerns this package, and it has no `DEV` flag.

## Tests

Bot API through `FakeBotApi` of WP-50; clock frozen with `travelTo` in Asia/Tashkent; outbox rows created through
the planner of WP-46 and delivered through its real job; the listing source on the stub driver.

| # | Test | Cases |
| - | ---- | ----- |
| 1 | `TelegramPacerTest` | 30 reservations for 30 chats in one second at 25 per second → 25 allowed, 5 with `retryIn` ≥ 1; three for one chat → one per second; after a `429` with `retry_after=3` nothing is allowed for three seconds; 21 failures in a minute → breaker open, one log line; a minute later one probe closes it; `retryIn` grows with the waiting counter and stops at the maximum; pause on → nothing allowed |
| 2 | `OutboxDeferTest` | `defer` clears the claim and the ledger claim, moves `release_at`, leaves `attempts` unchanged; the job stops after a `SendDeferred`, re-dispatches itself with the delay and sends the item on the next run; ten deferrals do not fail an item; the job runs on `notifications` |
| 3 | `TelegramRadarSenderTest` | each row of the guard table and of the outcome table: the exception class, `reason`, `permanent`, and for `403` one `ChatUnreachable`; an item matched 37 hours ago → `expired`, no Bot API call; inside a quiet window switched on after planning → deferred to its end |
| 4 | `InstantDeliveryTest` | one due item → one `sendPhoto`, the outbox row sent, the ledger row with chat and message id, a log row with origin `Instant`; `DeliveryDue` twice → one send; one listing, two radars → one send; `403` → the ledger claim released, `ChatUnreachable`; an exception after the fake accepted the send → the retry sends nothing; user erased → nothing; source unavailable → retried by the outbox, permanent at the fifth attempt; stub data → the card carries the demo marker; three due cards for one chat → one per second |
| 5 | `QuietHoursDeliveryTest` | quiet 23–8, match at 23:30 → nothing at 23:31, 03:00, 07:59; one morning digest at 08:00; three held matches → one digest of three; quiet 0–9, match at 23:59 → sent at once; quiet 22–8, matches at 21:59 and 22:00 → sent and held; a property test with random matches never calls the Bot API inside a window |
| 6 | `DigestComposerTest` (unit) | header with N; morning header; two radar groups; row format; 5-per-row grid; 30-row cap with the overflow line; stops before 4 096 characters; escaping; `uz` with soʻm; the overflow button opens `radar=<id>` for a digest of one radar and the plain address for several (DEC-61) |
| 7 | `DigestDeliveryTest` | digest hour 19, three items → one message at 19:00, three log rows with one `message_id`; press `2` → card as a new message, digest unchanged; 45 items → 30 rows, 45 outbox rows sent; the job run twice → one message; `429` → sent once after the wait; `403` → claims released; every listing withdrawn before the send → no message |
| 8 | `DeliveryReconcileTest` | a ledger row older than ten minutes without a message id is counted; nothing is sent |
| 9 | `RecheckDeliveredTest` | a delivered number the source reports withdrawn → one event; unknown number → one event; active → none; a number checked an hour ago is skipped; at most ten batches per run; breaker open → no call |
| 10 | `WithdrawnCardEditTest` | photo card → `editMessageCaption`, text card → `editMessageText`, both with the withdrawn text and no keyboard; the same event again → no call; a digest row replaced and its button removed; two rows of one digest → one edit; takedown → `editMessageMedia` to the placeholder and no original text in the payload; `can't be edited` → `edit_failed`; `403` → `ChatUnreachable`; 1 000 rows → every row final, one edit per message; unsent outbox rows of the number are gone; a press on a failed copy → toast and keyboard removed |
| 11 | `BroadcastTest` | five users (three opted in, one opted out, one blocked) → count three, three sends; start without confirm → refused; wrong token → refused; opt-out while queued → `skipped`; one `403` → `blocked`, others continue; a batch killed after 40 of 100 → 60 more, no duplicate; a text with a script tag or an `http` link → draft refused; a `uz` user gets the `uz` text; production without the switch → refused; 10 000 recipients stay under the rate |
| 12 | `NoSleepInJobsTest` (arch) | no class under `app/Jobs` calls `sleep` or `usleep` |
| 13 | `RadarSwitchOnTest` | with `radar.creation_enabled` and `radar.matching_enabled` on and the feed on the fixture-backed legacy driver: a radar created through `POST /radars` gets its filter set, a poll that finds a new listing plans one item, and the sender delivers one card; with both off: `POST /radars` → `403 radars_disabled`, `radar:poll` dispatches nothing, nothing is sent; `GET /reference` reports `radars_enabled` accordingly |
| 14 | Mini App: `tests/deeplinks/*` (Vitest) and one Playwright case | `radar=<ULID>` is parsed and anything else ignored; a launch with the id of the user's radar replaces the address by that radar's feed; an unknown id, a failed `GET /radars`, radars switched off and a launch that also names a listing leave the launch as it was (DEC-61) |

## Acceptance checklist

Run on the staging bot and on the production bot with a real radar; ru, uz and en for the texts of the digest and
the withdrawn card. Attach screenshots to the PR.

- [ ] Before the switch on each environment `radar:status` was run and its pending count noted (expected 0: no
      radar could exist); any row older than 36 hours was expired by the first run, not sent.
- [ ] `RADAR_CREATION_ENABLED=true` and `RADAR_MATCHING_ENABLED=true` were set together, with a Horizon restart,
      on staging and then on production; there `GET /reference` answers `radars_enabled: true`, the «Радар» tab of
      the Mini App offers radars instead of "soon", and `/new` opens the wizard.
- [ ] The passes inside Telegram that waited for the switch were run on staging and then on production, with
      their screenshots: the radar lines of WP-30 (and the lines of WP-45 and WP-48 that point here), the checklist
      of WP-54 and the checklist of WP-55 (its free-text lines once the team has configured a provider).
- [ ] An instant card arrives for a new matching listing, once, with the full card and its buttons.
- [ ] A listing that matches two radars arrives once.
- [ ] With quiet hours covering the current time no card arrives; after the window ends one morning digest arrives
      with the held listings.
- [ ] A radar in digest mode produces one digest at the next digest hour; a number opens the card; the digest does
      not change.
- [ ] No digest arrives when there is nothing new.
- [ ] The button under a digest of one radar that overflowed opens the Mini App on that radar's search; a launch
      with an unknown radar id opens the default search; a launch that names a listing opens the listing (DEC-61).
      Row 36 of `wave-1/baseline.md` is marked closed.
- [ ] A listing shown in a starter list, a push or a digest is not delivered a second time.
- [ ] The bot keeps answering commands without delay while a large test fan-out is being sent.
- [ ] A withdrawn listing: its delivered copies show «Объявление снято» without buttons; its digest row shows
      «снято».
- [ ] `delivery:withdraw` on staging replaces the photo of a delivered card and removes the original text.
- [ ] A broadcast on staging reaches the opted-in test accounts in their languages and skips the opted-out one;
      without the token nothing is sent.
- [ ] `delivery:pause on` stops pushes; `off` lets the waiting ones out, once each.
- [ ] After blocking the bot from a test account nothing more is attempted for it.
- [ ] On production: an instant card, a digest and a quiet-hours release were each observed (`25` §14 item 5); the
      date and the radar are noted in the PR.
- [ ] The metrics of this package are visible to the production track and the alerts of WP-70 can be bound to them.
- [ ] Tests of this package and of WP-46 are green; `make ci-backend` is green; the security review is recorded in
      the PR.

## Fix round decided by the lead (2026-12-13)

The external build (commit `2462abc8`) was written in a copy of the repository whose specification did not yet
contain A0–A14. Two Claude reviews checked it: a security review and a spec review. Neither found a path that sends
twice. These decisions bind the fix round and win over the build where they differ.

- **F1. Digest size (A4 restored).**
  - `delivery.digest_max_items` (50) and WP-46's cap in `DeliverRadarItems::sends()` come back exactly as on
    `main`, including the WP-46 tests the build deleted or rewrote.
  - A slot with more than 50 items leaves as a second digest in the next run. This is accepted; Handoff says so.
  - The digest header's N is the number of items in this send (shown plus overflow). «ещё N» is the items not shown.
- **F2. `CardSender`'s follow-up calls (A2).**
  - Within one send, the hook allows up to three calls while nothing has been accepted. A follow-up is only reachable
    after a definite `BadRequest`.
  - A follow-up counts against the global rate, the pause and the breaker, but not against the per-chat slot: a
    refused call delivered nothing.
  - A cached `file_id` refused with `400` is sent again from the address. A cover refused with `400` is sent as text.
    Each is delivered once.
- **F3. A `429` under lock contention** pauses for `retry_after`, never longer.
  - With the lock taken by another worker, the pause is written without it: read, then write only a later value.
  - The race this leaves can only shorten one pause by the difference of two concurrent `retry_after`s, and the next
    `429` pauses again. The `:contention` hour and its key are removed.
- **F4. Failures before the request; refusals after it.**
  - A flag is set in the hook right after an allowed reservation, before the HTTP request.
  - **Before the request:**
    - `TelegramException::notConfigured` → `SendDeferred(300, 'not_configured')`, which counts no attempt.
    - Any other throwable (a cache or database failure, a lookup error) → `SendFailed('internal', false)`.
  - **After the request:**
    - `ChatUnreachable` (the exception class) → `SendFailed('chat_unreachable', true)` and one `ChatUnreachable`
      event.
    - Any other `400` → `SendFailed('bad_request', true)`.
    - Any other `4xx`, including a `401`, a `404` and a `403` that is not `ChatUnreachable` (a proxy page) →
      `SendDeferred(60)`, with one breaker failure.
    - `5xx`, a transport error, or a missing message id → unknown (A1).
- **F5. Only the `ChatUnreachable` class marks a chat blocked**, in the sender and in `PaceTelegramSends`. A
  generic `403` never raises the event.
- **F6. Cheap guard first.** `TelegramPacer::blocked(): ?PaceDecision` reads the pause and the breaker. The sender
  calls it before the card lookup, so a paused or broken Telegram costs no claim reads.
- **F7. Reconcile window.** `delivery:reconcile` counts only claims inside the window where `message_id` still
  exists, using the cut-off that `radar:prune` uses.
- **F8. A busy legacy source defers longer.** `LegacyBusy` → `SendDeferred` of 10 s plus up to 5 s of jitter, not
  1 s. The `noWait` mode of WP-42 and its use by `DeliveryEligibility::fileAuthor` are accepted, with a test.
- **F9. Config.**
  - `pacing.global_per_second` is a whole number clamped to 1–28; blank or invalid gives 25.
  - `pacing.per_chat_per_second` is always 1. The env key is read, but any value other than blank or 1 is ignored,
    and the config comment says why.
  - `telegram.broadcast_enabled` comes from `TELEGRAM_BROADCAST_ENABLED`, default false (A11).
- **F10. Earlier packages' log lines.** The log contexts of `ChatReachability`, `DeliveryEligibility` and the
  `ClaimBlocked` warning of `DeliverRadarItems` are restored as on `main`, with their tests. A14 applies to new
  code only. The `QueryException` rewrap stays, and its message names the SQLSTATE code.
- **F11. A breaker probe** that gets a definite non-`429` answer counts as a success.
- **F12. `PaceTelegramSends`** releases through `retryUntil`, so a deferral uses no attempt. It is built in
  `middleware()` from the user id, so no chat id is stored in a job payload.
- **F13. A digest item without a preview** (gone, or a merged number) fails as `listing_gone`. It is not marked
  sent.
- **F14. Pacer keys** use the internal user id, not the chat id (security L5).
- **F15. Metric labels.** `MetricLabels` keeps a fixed allow-list of values for `cause` and `reason` (A5).
- **F16. `DeliveryPause` stays a cache key.** Handoff and the runbook note say that `cache:clear` lifts it.
- **F17. Tests.**
  - The eight red tests and the phpstan error are fixed at their cause.
  - "Accepted, then the copy log fails" is tested by making the insert really fail, for example by dropping
    `bot_listing_messages` before the send.
  - The `source_unavailable` path is tested with a source that answers unavailable, not one that throws a
    `LogicException`.
  - The expiry test leaves quiet hours.
  - `RadarSwitchOnTest` compares the right keys, and its "off" case also runs `radar:release`.
  - New tests:
    - for F2, F3, F4 and F5, and for F7 with an old row;
    - "sent without a message id";
    - newest first in the morning digest;
    - three cards for one chat paced at one per second;
    - the 4 096 cut forced in the `DigestComposer` unit test.

## As built (part A, 2026-12-13)

**How it was built.**
1. The lead wrote decisions A0–A14 into this file before the build.
2. Codex (`gpt-6.2-sol`, through `scripts/ai/run.py`) built part A. Two incidents during that run:
   - It was started with the main checkout's dispatcher, so it wrote into the main checkout and worked from a copy
     of this file without A0–A14. The lead moved its changes into the branch unchanged as one patch (`2462abc8`)
     and restored the main checkout.
   - An unquoted `>` in one of its shell commands emptied `config/radar.php`. The lead restored it in `2ac0795d`.
3. Two Claude reviews followed: a security review and a spec review. Neither found a path that sends twice.
4. The lead wrote decisions F1–F17 (`f4c2029c`). Codex built the fix round from the branch's own dispatcher
   (`c0e3ec44`).

**The lead's changes on top of Codex:**
- `StickerRegistryTest` reverted to `main`: Codex had moved its scratch file into `tests/Fixtures` to suit its
  sandbox.
- `tests/Pgsql/DeliveryRaceTest.php` reverted to `main`: it expects WP-46's `ClaimBlocked` warning again (F10).
  Codex cannot run PostgreSQL.

**Changes to earlier packages, accepted:**
- **WP-50 `TelegramClient`:** `forPacedSend()`, a hook before each call, after acceptance and after a definite `400`.
  `TelegramException::notConfigured()` now carries `configurationMissing`.
- **WP-42 legacy client:** `noWait`, opt-in and default off: `LegacyCall`, `SourceContext`, `LegacyClient`,
  `LegacyListingSource`, `LegacyReferenceSource` and `RadarTitle`.
- **WP-53:** `ListingCardDataFactory`'s `deliverableOnly`; `StarterListRenderer::row()` / `publication()`, shared
  with `DigestComposer`.
- **WP-46:**
  - `RadarOutbox::markFailed()` and `markUnknownOutcome()` answer whether they changed the row;
    `OutboxItem::$claimedAt`;
  - `DeliveryEligibility::fileAuthor()` reads with `noWait`;
  - `DeliverRadarItems` adds the per-item age check, `delivery_failed_total` and the `QueryException` rewrap with
    its SQLSTATE;
  - `MetricLabels` allows `cause` and `reason` from fixed lists.

**Checks of the lead on the final tree** (worktree, `backend/`):
- `APP_KEY=… php artisan test --compact` → `{"result":"passed","tests":9163,"passed":9016,"skipped":147}`.
- PostgreSQL suite: `DB_CONNECTION=pgsql DB_DATABASE=homi_test … php artisan test --compact --testsuite=Pgsql
  --fail-on-skipped` → `{"result":"passed","tests":113,"passed":113}`.
- `vendor/bin/phpstan analyse --memory-limit=2G` → `{"result":"passed","errors":0}`.
- `vendor/bin/pint --test` → passed. `npm run check` → no warnings or lint errors.
- `composer openapi:check` on a migrated scratch SQLite with `APP_NAME=HOMI` → `docs/api/openapi.json` unchanged;
  `npm run types:check` → exit 0.
- Read by the lead against `main`:
  - every new path of `TelegramClient` is gated on the paced hooks, so unpaced callers are unchanged;
  - `DatabaseRadarOutbox` skips a row already failed, so a digest item failed as `listing_gone` stays failed
    whatever the job does next;
  - every metric value in use is in the allow-lists.

**The lead's mutations.** Each was applied alone and the named tests run; all nine are caught.

| # | Mutation | Result |
|---|---|---|
| M1 | follow-up calls take the per-chat slot (F2) | 2 failed |
| M2 | any `403` marks the chat blocked (F5) | 1 failed |
| M3 | a failure before the request is treated as one after it (F4) | 3 errors |
| M4 | an accepted send whose copy log fails is not treated as unknown (A1) | 1 failed |
| M5 | the digest slot is uncapped (F1) | 5 failed |
| M6 | reconcile without its window (F7) | 1 failed |
| M7 | the pacer keys leave Telescope's filter (A14) | 8 failed |
| M8 | the per-chat slot is ignored | 2 failed |
| M9 | a digest item without a preview is kept (F13) | 2 failed |
| M10 | a `5xx` or transport error retried as a transient `SendFailed` (A1, never twice) | 4 failed |
| M11 | the pacer ignores `tg:pause_until` | 2 failed |
| M12 | the pacer ignores `DeliveryPause` | 6 failed |
| M13 | a `429` under lock contention writes no pause (F3) | 1 failed |
| M14 | a `429` under lock contention pauses an hour (F3) | 2 failed |

**Waiting for the production track** (part A changes nothing on the servers until the switches are on):
1. Deploy with #213 and #214. Restart Horizon for `supervisor-delivery`. Set the three keys; blank or `false` is
   right.
2. Follow "Switching radars on" on staging, then on production. Turn on `RADAR_CREATION_ENABLED` and
   `RADAR_MATCHING_ENABLED` together, after `radar:status` and with the real feed. Then do the delivery checks of
   step 7.
3. Alerts as in the security review:
   - `delivery_failed_total{reason=unknown_outcome}` above its baseline;
   - the rate of `bot.chat.state` lines with `reason=send_403`;
   - how long `tg:pause_until:*` stays set;
   - `delivery_unlogged_claims` above 0.

**Staging checks** (the tests run on the `array` cache):
- the pacer's lock and counters on real Redis;
- `reserve()` keeps a non-blocking lock: a contended reservation defers for one second and takes no attempt. The
  security review's `block(1)` was not taken, so that no paced send waits.

**Follow-up shared-file PR.** `.env.example` and `environments.md` (#214) still describe `TELEGRAM_SEND_RATE_PER_CHAT`
as a tunable rate. F9 fixes it at 1 and clamps the global rate to 1–28.

**For the product owner:**
- The `digest.*` texts are drafts in ru, uz and en: the header «📬 Подборка: N», the morning header and «И ещё N — в
  приложении».
- A slot with more than 50 items leaves as more than one digest (F1).

## Part B: decided by the lead before the build (2026-12-13)

A Codex research run read the code as built (part A merged as #215). The decisions below bind part B and replace any
earlier line of this specification that says otherwise; they close A12.

- **B0. Shape.** Part B is one branch and one PR, built in four runs with a commit after each: (1) withdrawn
  listings, the digest snapshot and the takedown (steps 8–10); (2) broadcasts (step 11); (3) the native card sample;
  (4) the Mini App's reader of `?radar=`. Step 12's documentation goes with run 4. Migrations, all additive:
  `listing_marks.taken_down_at`, `bot_digest_snapshots`, `broadcasts`, `broadcast_recipients`.
- **B1. `rich` moves to WP-66.** The Bot API has no message that carries swipeable photos and an inline keyboard
  except `sendPaidMedia` (paid), and `sendRichMessage` (Bot API 10.1, 2026-06-11) is new enough that Q-BOT-046
  (version floor, what an older client receives) cannot be answered from here. A guessed layout would change the
  one-message-per-copy log that every edit of this package relies on. So part B does not touch `card_style`: every
  card stays `classic`, including the sample. WP-66 «Rich card style» (new, Wave 1, after WP-57) builds `rich` once
  Q-BOT-046 is answered; DEC-57 (both styles in Wave 1) stands.
- **B2. A withdrawal needs a positive signal.** `RecheckDeliveredListings` raises `ListingWithdrawn($n, 'source')`
  only when, in a batch that `ListingSource::previews()` answered without an exception:
  - the number's preview is present and its `statusText` is not null; or
  - the number is absent and `listing_refs.gone_at` is set for it (the legacy driver's confirmed 404).
  Nothing else is a withdrawal: an absent number without `gone_at`, a merged number (`merged_into` set — the listing
  lives on under another number), a batch that throws, an open legacy breaker (the run ends), stubs forbidden.
  Native numbers (`ListingNumber::isNative()`) are never rechecked: their status changes reach this package only
  through WP-89's bridge, which skips a pause. A run raises at most `delivery.recheck_max_withdrawals` (200) events;
  at the cap it stops, logs a warning with the count, and the next run continues.
- **B3. Card states.** `CardMessageState` gains `edited_withdrawn`, `edited_takedown`, `edit_failed` and
  `withdraw_pending` (a digest row waiting for its re-render). Every reader of the state stays correct: `radar:prune`
  deletes old `failed` rows only, as before. `card.withdrawn` becomes «🚫 Объявление снято» in ru (and the
  catalogue's uz/en with the same emoji); new keys `card.withdrawn_toast` and `digest.row_withdrawn` in ru/uz/en.
- **B4. Fan-out and card edits.** `FanOutWithdrawnEdits` takes the number's copy rows in chunks of 500 and dispatches
  one `EditCardWithdrawn` (a `PacedTelegramJob`, internal user id from the row) per card row; for cause `source` it
  takes `sent` rows; for cause `takedown` it takes `sent` and `edited_withdrawn` rows, so a caption already edited for
  the source is upgraded to the placeholder. It deletes the number's unsent outbox rows of WP-46. Outcomes:
  `MessageNotModified` → done; `MessageCantBeEdited` / `MessageNotFound` → `edit_failed`, no retry;
  `ChatUnreachable` → the WP-52 event; an ambiguous outcome is retried by the middleware (an edit is repeatable).
- **B5. Takedown photo.** A neutral placeholder JPEG (plain, no text) is committed as a Telegram photo asset
  (`config('telegram.assets')`, kind `photo`); its `file_id` is cached per bot and name as the sticker registry does,
  uploaded on a miss, re-uploaded once when Telegram refuses a cached id. `editMessageMedia` puts it in place with
  the withdrawn caption and no keyboard: the original text, photo and any phone are gone (BR-BOT-092).
- **B6. Digest snapshot.** New table `bot_digest_snapshots` (`id`; `user_id` FK cascade; `chat_id`; `message_id`;
  `locale`; `body` json: header, rows `[{number, html}]` in shown order, footer, keyboard with each number button
  tagged by its listing number; timestamps; unique `chat_id` + `message_id`). Part A's `sendDigest` writes it in the
  same transaction as the copy rows. A digest withdrawal sets the row `withdraw_pending` and dispatches
  `EditDigestWithdrawn(chatId, messageId)`, `ShouldBeUniqueUntilProcessing` on that pair, delayed 60 s; the job
  re-renders the whole message from the snapshot and the current row states (`withdraw_pending`, `edited_withdrawn`
  and `edited_takedown` rows become `<n>. digest.row_withdrawn`, their number buttons are removed), edits once, and
  then moves its `withdraw_pending` rows to `edited_withdrawn` (or `edit_failed`). Racing withdrawals cannot lose a
  row. A digest without a snapshot (sent before part B) gets no Telegram call: its rows become `edit_failed`.
  Registries: erasure `delete` by `user_id`; retention the same rule and window as `bot_listing_messages`.
- **B7. The press on a dead copy.** `CardCallback` looks up the pressed message's copy row before the source lookup:
  `edit_failed`, `edited_withdrawn` or `edited_takedown` → toast `card.withdrawn_toast`, the keyboard removed
  (`editMessageReplyMarkup`), nothing else runs. WP-53's other behaviour stays.
- **B8. Takedown reach.** `delivery:withdraw {number} --cause=takedown --by=<operator>` sets
  `listing_marks.taken_down_at` and raises the event; `--restore` clears the mark (edited cards stay edited). One
  choke point: a `ListingSource` decorator in `SourceManager`, around `OwnerListingMerge`, that omits taken-down
  numbers from `previews()` and answers not found for `details()`, `preview()`, the contact and the translation. The
  overlay's `rentedByVotes()` returns taken-down numbers whatever the detector, for the lists, the map and matching.
  One test per surface: feed, map, `GET /listings/{number}`, contact, translation, share, favourites and history,
  radar matching, the bot's card by number and by deep link. Counts (`/listings/count`, `new`, `flow`) may still
  count it until the source drops it: recorded, not fixed. WP-56's privacy text stays: support still forwards the
  author's request to the source; the takedown is HOMI's own, faster part. `PrivacyPromisesTest` row 8 becomes a
  real test.
- **B9. Broadcasts are at most once.** `broadcast_recipients.status`: `pending`, `sending` (claimed), `sent`,
  `blocked`, `failed`, `skipped`, `unknown`. One paced job per recipient (`SendBroadcastMessage`); it claims
  `pending` → `sending` atomically, re-checks opt-out, reachability and the access gate (`skipped`), sends, records.
  An ambiguous outcome is `unknown`, never re-sent; a row left in `sending` is never re-sent; `resume` touches
  `pending` rows only. `SendBroadcastBatch` only dispatches: at most 100 recipient jobs, then itself again, delayed
  by `ceil(100 / delivery.broadcast_rate)` seconds, while the broadcast is `running`.
- **B10. Broadcasts leave room for radars.** Besides the global and per-chat slots, a broadcast send takes a slot of
  its own share `delivery.broadcast_rate` (10 a second, clamped 1–20; config only, no env key), so radar cards keep
  at least 15 a second of the global 25, and the queue holds at most about 100 broadcast jobs. No Horizon change.
- **B11. Broadcast safety.** Texts pass a Telegram-HTML allow-list (`b`, `strong`, `i`, `em`, `u`, `s`, `code`,
  `pre`, `blockquote`, `tg-spoiler`, `a` with an `href` that `Html::allowed()` accepts); anything else refuses the
  draft with the reason (no silent stripping); each language at most 4 096 characters as Telegram counts.
  `dry-run` prints the count and a one-time token (32 random bytes; only its hash stored; valid 30 minutes, one use);
  `confirm` needs `--token`, `--i-understand`, and on `APP_ENV=production` `TELEGRAM_BROADCAST_ENABLED`; `start`
  counts the audience again and prints both numbers. `--by=` names the operator (`created_by`). No log line or
  metric carries a text. Registries: `broadcast_recipients` erasure `delete`; both tables retention `kept`.
- **B12. Card sample.** `POST /settings/card-sample` becomes native; `NativeStubs` keeps its stub body, including the
  scenario `card_sample_unsent`, so the stub runs and `CardSampleContractTest` stay as they are. The listing: page one
  of the user's feed in the saved city with default filters, through the card source; the first of the first 20
  with a photo, else the first; none → `sent: false`. The card is sent synchronously through `CardSender` on the paced
  client with one reservation; a refusal of the pacer, a pause, an unreachable chat or an ambiguous outcome answer
  `sent: false` at once (no waiting, no retry). The copy row has origin `sample` (new `CardOrigin` case). Limit
  (Q-API-067 has no number): one per 30 seconds and 10 a day per user, `429` as other limits; recorded in Handoff.
- **B13. Mini App.** `radarFeedHref` gains an option to leave `from=radar` out. The launch keeps `radar` from the
  start through the gates; after the session and the gate are ready, and only when the launch names no listing and
  radars are on, `fetchRadarList()` is read once; a hit replaces the address by the radar's feed, a miss or an error
  changes nothing. Unit tests for parse, precedence, hit, miss, error, radars off; one Playwright spec on stubs.

## Part B fix round decided by the lead (2026-12-13)

Two Claude reviews of each run (security and specification) and the lead's full run of the suite on the merged tree
(9 255 tests, 22 failed: guard tests of earlier packages that the runs did not execute) give these decisions. They
bind the fix round and override B0–B13 where they differ.

Withdrawn listings and the takedown:

- **G1. Every message about a listing can be reached.** The phone reply of «Показать контакт» and each message of a
  photo album are logged in `bot_listing_messages` with new origins `phone` and `album`. A takedown edits them: the
  phone reply to `card.withdrawn` (`editMessageText`), each album photo to the placeholder without a caption
  (`editMessageMedia`). A `source` withdrawal leaves them alone (it edits cards only, as before).
- **G2. A takedown edit falls back.** It tries the cached placeholder `file_id` first. On any plain `BadRequest` (not
  `MessageNotModified`, `MessageCantBeEdited` or `MessageNotFound`), it forgets the id and uploads once. If that is
  refused too, it edits the caption to the notice, which removes the text and the phone; the row becomes
  `edit_failed`, and a warning `takedown_media_refused` is logged with the exception class only. The pacing
  middleware allows an edit job at most two follow-up calls, each after a definite refusal. A job that is not an
  edit keeps exactly one call. Tests pin both rules.
- **G3. Failures of a `source` edit.** Only `MessageCantBeEdited` and `MessageNotFound` are final without a log line.
  Any other `BadRequest` also ends `edit_failed`, with a warning that carries the class.
- **G4. The mark decides the edit.**
  - `EditCardWithdrawn` and `EditDigestWithdrawn` read `listing_marks.taken_down_at` themselves.
  - A takedown fans out over `sent`, `edited_withdrawn` and `edit_failed` rows, and once more five minutes later.
  - `finish()` updates under the state it read.
  - A `source` event never touches an `edited_takedown` row.
- **G5. Merged numbers.** `delivery:withdraw` marks the number it is given, that number's survivor (`merged_into`)
  and every number merged into the survivor, and fans out for each.
- **G6. Operator audit.**
  - A new append-only table `operator_actions` holds: `id` ULID, `action` string 32, `subject` string 64, `operator`
    string 64, `reason` string 255 nullable, `created_at`. It holds no user id. Retention: `kept`, as the operator
    audit.
  - `delivery:withdraw` requires `--by` and `--reason`. `--restore` of a number that is not marked fails.
  - `telegram:broadcast` requires `--by` on every action that changes state, and writes one row each.
- **G7. Recheck safety.**
  - No run while `DeliveryPause` is on.
  - The per-run cap compares with `>=` (0 means no event).
  - A daily cap `delivery.recheck_max_withdrawals_per_day` of 1 000, counted per Tashkent day.
  - A batch of 10 numbers or more with more than half withdrawn stops the run with a warning `recheck_anomaly` and
    raises nothing from that batch.
  - The recheck also dispatches `EditDigestWithdrawn` again for messages whose `withdraw_pending` rows are older than
    10 minutes.
- **G8. Digest.**
  - The withdrawn set of a re-render includes `edit_failed` rows.
  - The re-render writes its new body back to the snapshot, so a withdrawn row's text is gone from the database too.
  - The snapshot is written in its own step after the copy-row transaction. If that step fails, a warning is logged
    without the body, and the message is simply never edited.
- **G9. Dead-copy press.** Only the card origins are matched (not `digest`).
- **G10. Stub mode.** While `sources.native_stubs` is on, no takedown read queries `listing_marks`, as
  `ListingOverlay` already does.
- **G11. Eligibility reason.** A taken-down listing is refused as `listing_taken_down` (its own reason and metric
  label), not as `listing_rented`.
- **G12. Remaining reach.**
  - `ContactRequestService` answers not found for a taken-down native listing.
  - An architecture test proves that every listing driver resolved through `SourceManager` is wrapped.
  - `landing` is stub-only and recorded.

Broadcasts:

- **G13. Each recipient job gets its own delay** of `i / effective rate` seconds within its window, so a window never
  floods the queue.
- **G14. The effective broadcast share** is `min(delivery.broadcast_rate, max(1, global rate − 15))`.
- **G15. `TELEGRAM_BROADCAST_ENABLED` is an off switch.**
  - It is read by `confirm`, `start`, `resume` and at the top of both jobs.
  - A job that finds it off sets the broadcast `paused`, leaves its rows `pending` and logs
    `broadcast_switched_off`.
  - The gate holds in every environment except `local` and `testing`.
- **G16. Token from a prompt.** Without `--token`, `confirm` asks for the token with a hidden prompt.
- **G17. Stalls pause.**
  - A batch waits at most 60 times for its window. It then sets the broadcast `paused` with a warning
    `broadcast_stalled`.
  - A batch job that fails sets the broadcast `paused`.
  - A bot-wide `401` or `404` (`Unauthorized`) puts the recipient back to `pending` and pauses the broadcast.
- **G18. Recipient retention.** `broadcast_recipients` rows are deleted 90 days after `created_at`, through the
  existing operational purge (data minimisation, ЗРУ-547). `broadcasts` stays `kept`.
- **G19. Links inside quotes.** `BroadcastHtml` allows the inline tags (`a`, `b`, `strong`, `i`, `em`, `u`, `s`,
  `code`, `tg-spoiler`) inside `blockquote`.

The card sample:

- **G20. Erasure clears the sample limiter.** Its buckets (`…|short` and `…|daily`) are cleared explicitly, and the
  test reads both keys.
- **G21. Ambiguous outcome.** An ambiguous outcome, or an answer without a valid `message_id`, writes a `failed` copy
  row with a null `message_id`, as `CardSender` does.
- **G22. Stub answers are not limited.** The limiter answers `Limit::none()` while `sources.native_stubs` is on, so
  the e2e taps on stubs are not counted. `CardSampleContractTest` keeps only its `native_stubs` setup; `travel(30)`
  goes.
- **G23. Accepted as built.** A `SourceUnavailable` of the feed answers `503`, which the contract already documents.

The Mini App:

- **G24. A radar link that misses falls through.** A miss or an error goes on to the `news` or owner target of the
  same launch, as if `radar` were absent. A found radar wins over them.
- **G25. A test proves that the radar path waits for the first-launch pickers.**

The recheck, added by the lead after the gate on the merged tree:

- **G26. An operator can accept a recheck anomaly.** G7's anomaly guard stops the run at a batch and leaves that
  batch uncached, so the next run reads the same batch first. A real backlog would stop every later run for good: the
  oldest `sent` copies are mostly withdrawn after a long `delivery:pause`, or when part A sends for days before part B
  is deployed. `delivery:recheck-delivered --accept-anomaly --by= --reason=` runs one recheck with the anomaly guard
  off. The run cap and the daily cap still hold, and the pause and the breaker still stop it. The command refuses the
  flag without a valid `--by` and `--reason`, and writes one `operator_actions` row (`delivery.recheck_accept_anomaly`)
  before the run. An accepted anomalous batch logs `delivery.recheck.anomaly_accepted` with its counts. The operator
  checks a few of the batch's numbers at the source first (runbook). The scheduled run is unchanged. The
  production track alerts on `delivery.recheck_anomaly`.

Tests of earlier packages changed by the specification (allowed; each named in the PR):

- `SourceHonestyTest`: the sample is native.
- `StubIsolationTest`: the controller no longer names a stub class; the scan's sample moves to another file.
- `ApiRoutesTest`: the sample's limiter.
- `PersonalSchemaTest`: `taken_down_at`.
- `RadarConfigTest`: the new delivery keys.
- `RuCatalogueTest` and `UzEnCatalogueTest`: the new texts.
- `ErasureServiceTest`: fixture rows for `bot_digest_snapshots` and `broadcast_recipients`.

Step 12's documentation, the outbound section of `docs/infrastructure/telegram-webhook.md`, is written by the lead
after the fix round.

## As built (part B, 2026-12-13)

### How it was built

- **Codex research.** A Codex research run produced decisions B0–B13. Codex then made four build runs. Run 4 (the Mini
  App) ran alongside runs 2 and 3 in their own worktrees, and the lead merged them.
- **Reviews.** Claude agents reviewed each run, a security review and a spec review per run. From those reviews and
  from the lead's full suite on the merged tree, the lead wrote the fix-round decisions G1–G25.
- **Fix round.** Codex's quota ran out at 07:47. By then it had finished the Mini App part (G24, G25). Two `executor`
  agents built the backend part in parallel: G1–G12 with the operator audit, and G13–G23.
- **Lead additions:** the append-only trigger on `operator_actions` with its Pgsql test, the transcript fixture's
  formatting, the documentation for step 12, and G26 (`delivery:recheck-delivered --accept-anomaly`, with three tests),
  added after the gate showed that a backlog would stop every recheck.
- **Mutation tests.** The lead ran 29 mutations. Six of the first 19 survived; a `mechanic` agent added a test for
  each, and the lead re-ran all six: each is now caught. The other ten target G26 and the fixes of the High findings;
  three of them are caught by a test error rather than a failed assertion (rows 21, 27 and the first form of row 28,
  which broke the syntax and was replaced).

### Mutations (all caught)

| # | Mutation | Caught by |
| - | -------- | --------- |
| 1 | An absent number without `gone_at` counts as withdrawn | `RecheckDeliveredTest` (2) |
| 2 | The anomaly guard is off | `RecheckDeliveredTest` |
| 3 | The run cap compares with `===` | `RecheckDeliveredTest` (cap 0) |
| 4 | `requireVisible()` does nothing | `TakedownTest` (7) |
| 5 | The merge survivor's mark is ignored | `TakedownTest` (alias of a taken-down survivor) |
| 6 | A source withdrawal edits the phone reply and the album | `WithdrawnCardEditTest` |
| 7 | A takedown skips `edit_failed` rows | `WithdrawnCardEditTest` |
| 8 | The digest's withdrawn set leaves out `edit_failed` | `DigestWithdrawnTest` |
| 9 | The dead-copy press matches any origin | `DeadCopyPressTest` |
| 10 | A job that is not an edit may follow up | `PaceTelegramSendsTest` |
| 11 | The broadcast claim is not atomic | `BroadcastTest` |
| 12 | An ambiguous broadcast send goes back to `pending` | `BroadcastTest` (3) |
| 13 | The broadcast switch is ignored | `BroadcastTest` (7) |
| 14 | The broadcast share is not tied to the global rate | `BroadcastTest` (4) |
| 15 | `<a>` accepts any attribute | `BroadcastTest` (2) |
| 16 | The sample may make a second Bot API call | `CardSampleTest` |
| 17 | Erasure keeps the sample limiter's buckets | `ErasureServiceTest` |
| 18 | The sample limiter is keyed for everyone | `CardSampleTest` |
| 19 | An accepted anomaly is still refused (G26) | `RecheckDeliveredTest` |
| 20 | `--accept-anomaly` without `--by` and `--reason` runs (G26) | `RecheckDeliveredTest` |
| 21 | A takedown skips the phone reply and the album (G1) | `TakedownReachTest` (error) |
| 22 | The card edit job trusts the event's cause, not the mark (G4) | `WithdrawnCardEditTest` |
| 23 | The card edit job edits after a restore (G4) | `WithdrawnCardEditTest` |
| 24 | The digest's takedown set ignores the mark (G4) | `DigestWithdrawnTest` |
| 25 | The daily cap is off (G7) | `RecheckDeliveredTest` |
| 26 | The recheck ignores `delivery:pause` (G7) | `RecheckDeliveredTest` (2) |
| 27 | `delivery:withdraw` runs without `--by` (G6) | `TakedownTest` (error: the audit refuses the row and the transaction rolls back) |
| 28 | No repeat fan-out after five minutes (G4) | `TakedownTest`, `TakedownReachTest` |

### Checks on the final tree

The commands and their results are in the PR. In short:
- the full backend suite;
- Pgsql;
- phpstan;
- Pint;
- `npm run check`;
- `openapi:check` (no change to the contract);
- the Mini App's Vitest, lint and typecheck.

Playwright, including the new `radar-launch.spec.ts`, runs in CI.

### Migrations

All four are additive. The production track approves them at deploy:
- `2026_12_13_015558_create_bot_digest_snapshots_table`
- `2026_12_13_015559_add_taken_down_at_to_listing_marks_table`
- `2026_12_13_022024_create_broadcasts_and_broadcast_recipients_tables`
- `2026_12_13_024547_create_operator_actions_table` (append-only trigger on PostgreSQL)

### Recorded, not fixed

- **What a takedown cannot reach.** These are listed in `docs/infrastructure/telegram-webhook.md`
  (`delivery:withdraw`):
  - messages older than the copy log's 30 days;
  - digests sent before part B;
  - the «На карте» venue reply and the launch hand-off;
  - copies a user forwarded;
  - photos at their source address;
  - listing counts.
- **The landing.** It is stub-only and not wrapped by the takedown decorator; the native landing package wraps it.
- **Sample answers.** A `SourceUnavailable` of the feed answers the documented `503` (G23).
- **Limits in stub mode.** With native stubs on and stubs forbidden, the real sample is not limited. This combination
  occurs only on local and testing.
- **Broadcast stalls.** A delivery pause or an open breaker that lasts longer than 60 waits (about 10 minutes) pauses a
  broadcast as stalled; an operator resumes it.
- **Sweep index.** The `withdraw_pending` sweep has no index on `(state, origin)`. The copy log is pruned to 30 days.
- **Q-API-067.** Card sample limit: 1 per 30 seconds and 10 a day per user, the lead's choice.

### Waiting

1. **Production track.**
   - The deploy: the four migrations, `systemctl restart` of Horizon (no Horizon change), and the scheduler already
     present (`delivery:recheck-delivered` every 15 minutes).
   - `TELEGRAM_BROADCAST_ENABLED` stays `false` until a broadcast is planned.
   - Step 12's staging check: a broadcast to the developers' own accounts. Set the switch on staging, then
     `telegram:broadcast draft … --by=<you>`, `dry-run`, `confirm --i-understand`, `status`, and set the switch off
     again.
   - A takedown rehearsal on staging, `delivery:withdraw <n> --by= --reason=`, on a listing sent to a developer's chat.
   - An alert on the warning `delivery.recheck_anomaly`; the runbook's answer is `delivery:recheck-delivered
     --accept-anomaly --by= --reason=` after checking a few of the batch's numbers at the source (G26).
2. **Product owner.**
   - Texts `card.withdrawn_toast` and `digest.row_withdrawn`: drafts in ru, uz and en.
   - The uz and en drafts of `card.withdrawn`.
3. **WP-66.** The `rich` card style, waiting for Q-BOT-046.

## Handoff

### Part B, run 1

- B2 checks recent sent copies in 50-number batches. It requires a withdrawn preview of the same number or a
  confirmed `listing_refs.gone_at` for an absent number. The older test row 9 counts every unknown number as a
  withdrawal. B2 supersedes it. Native status changes stay with the WP-89 bridge, including its pause exclusion.
- B3–B5 add the four edit states and the localized withdrawal texts. A source edit uses the current title if the
  source can still give it. A confirmed 404 cannot supply the title and the original copy log holds only ids, so
  the edit uses a localized listing number in its title row. A takedown caption carries only the withdrawal notice,
  and a photo takes the neutral placeholder. The cached placeholder retry goes through the pacer again.
- B4 drops unsent rows through WP-46's claim-aware outbox deletion. A fresh claim keeps the protection of the
  outbox's at-most-once protocol. A second event skips finished copies, and a takedown can still upgrade a
  source-edited card.
- B6 replaces the older design's digest re-render from copy logs with the snapshot. The copy logs have neither
  the rendered body nor its order. Snapshots preserve per-radar headings alongside the ordered rows. A digest
  sent before this migration has no snapshot and receives no Telegram edit. The 30-day rule uses the same
  cutoff as the copy log and deletes the snapshot, including its rendered body. There is no use for the remaining
  body after the message ids expire. Both copies and snapshots are erased by user id.
- B7 handles a press on any terminal withdrawal edit state before the source read. The older behaviour row 9
  mentions only copies that could not be edited.
- B8 applies the mark at the common listing-source boundary and via the overlay for feed, map and radar
  matching. Native contacts and cached translations can bypass that source boundary, so they also check the
  mark. Restore clears only the takedown mark. Counts can continue to include the listing until the source drops
  it. The public privacy wording about forwarding the author's request remains in place.


Run 1 verification used SQLite in memory, an array cache and fake Telegram calls.

- `php artisan test --compact` on the delivery, Telegram unit, bot card, listing handoff, transcript, privacy
  promises and registries, listings, personal lists, sources and architecture suites passed with 2,461 tests,
  24,974 assertions and 11 skips.
- `vendor/bin/phpstan analyse --memory-limit=2G --debug` passed with zero errors. Pint in explicit-file mode
  passed for all 48 changed PHP files. Pint dirty mode and `git diff --stat` could not resolve the worktree's gitfile.
  The explicit file check found all 50 changed files nonempty.
- `php artisan event:list` found the queued listener. `php artisan schedule:list` showed the 15-minute entry.
- PostgreSQL, live Redis and the full backend CI gate were not run in the delegate sandbox. The CI gate also runs
  the OpenAPI export, which this run leaves to the lead.

### Part B, run 2

- B9 supersedes the earlier batch-as-sender design and adds `sending` and `unknown` to the recipient states.
  `SendBroadcastBatch` dispatches up to 100 individual jobs per window and waits for that window to drain before
  dispatching the next. The cursor and dispatch generation stop an old chain after pause and resume.
  `SendBroadcastMessage` claims one pending row, rechecks current eligibility and uses the paced client. A pacing
  deferral, missing bot configuration or a definite 429 returns the claim to pending. An ambiguous response
  becomes unknown. A worker lost after claiming leaves a sending row for the audit. After two minutes that claim
  no longer holds open the batch window, and resume only dispatches pending rows. A call in flight may finish
  during a pause.
- B10 uses `tg:pace:broadcast:<bot id>` inside the existing reservation lock and Telescope key filter. With defaults
  the rolling broadcast share is 10 of the 25 global slots. The batch delay uses the same clamped rate, with no
  environment or Horizon change.
- B11 requires a stored `service_news=true`, an active Telegram chat and a granted `AccessGate::peek()` decision.
  `BroadcastService` counts again at confirmation when it materialises recipients. `BroadcastCommand` prints both
  counts and requires the operator handle when drafting. The token is valid for 30 minutes and the hash is cleared
  when consumed. `BroadcastHtml` measures after decoding entities in UTF-16 because `Html::length()` gives a numeric
  entity one unit even when it represents a supplementary character. The HTML attributes are limited to the link's
  `href`. Telescope excludes the broadcast command options, queries and the Telegram request. Both tables are kept for
  audit, and user erasure deletes the recipient rows.
- B0 leaves the shared outbound documentation to run 4. This run adds the broadcast migration only.

Run 2 verification used in-memory SQLite, array cache and fake Telegram calls.

- `php artisan test --compact tests/Feature/Delivery tests/Unit/Delivery tests/Feature/Privacy/RetentionRegistryTest.php tests/Feature/Privacy/ErasureRegistryTest.php tests/Feature/Bot/BotTelescopeTest.php`
  passed with 650 tests and 2,658 assertions.
- `vendor/bin/phpstan analyse --memory-limit=2G --debug` passed with zero errors.
- `vendor/bin/pint --format agent <changed PHP files>` passed. `vendor/bin/pint --dirty --format agent` returned
  “The [--dirty] option is only available when using Git.” `git diff --stat` returned “gitfile does not point
  to a valid repository.” The explicit file check found all 21 run 2 files nonempty.
- PostgreSQL and live Redis were not run in the delegate sandbox. `make ci-backend` was not run because its
  OpenAPI step exports against the database and writes the OpenAPI file.

### Part B, run 3

- B1 supersedes the saved-style wording in Scope and API-036. The sample uses the classic renderer even when the
  user saved `rich`. B12 reads page one through `source.listings.card` using the saved city and the default
  long-term apartment filters, with the user's feed exclusions. It prefers the first photo among the first 20
  listings, then falls back to the first listing. A missing city or empty page answers `sent: false`.
- `CardSampleSender` calls `CardSender` synchronously with at most one reservation and one Bot API attempt. A pause,
  a pacing refusal, an unreachable chat or an ambiguous result answers `sent: false`. A confirmed send writes a
  `bot_listing_messages` copy with origin `sample`. The per-user `v1-card-sample` windows are one attempt per 30
  seconds and ten per day. Excess requests answer `429 rate_limited`.
- B12 keeps the stub body and its scenarios. The earlier contract test relied on the controller to serve stubs
  with stub mode off. It now enables `sources.native_stubs` and advances 30 seconds between the two scenario
  requests. Its assertions are unchanged. The stub registry test now includes the route.
- The former 503 for disabled stubs is gone. Actual feed-source errors and the reserved stub scenario still answer
  `503 source_unavailable`. The committed OpenAPI documents that 503. The controller's native actor check exposed
  the existing runtime 403 to Scramble inference, so the operation explicitly keeps its documented response set.
- The focused `php artisan test --compact` run passed 198 tests with 1,213 assertions. The broader API, source,
  sender, OpenAPI and Telegram architecture run passed 1,356 tests with 7,706 assertions using SQLite, an array cache,
  a throwaway application key and fake Telegram calls. Serial `vendor/bin/phpstan analyse --memory-limit=2G --debug`
  passed with zero errors after the parallel runner failed to bind its local socket.
- `APP_NAME=HOMI php artisan openapi:check` failed because `openapi:check` is a Composer script. `scramble:export`
  to a temporary file using migrated SQLite reported 19 warnings, and `cmp` matched the committed OpenAPI byte for
  byte. `git diff --stat` and Pint dirty mode were blocked by the unresolved worktree gitfile. Explicit-file Pint
  passed. PostgreSQL, Redis and `make ci-backend` were not run in the sandbox. The full gate also needs backend JS
  dependencies and working Git metadata.

### Part B, run 4

- `frontend/app/lib/deeplinks/{parse,launch}.ts` validates the page-query radar ID with the existing ULID rule and
  retains it through the gates. A listing from `start_param` or `?listing=` wins.
- `frontend/app/features/shell/LaunchRedirector.tsx` calls `fetchRadarList()` once after session, gate, and reference
  readiness when `useRadarsEnabled()` is true. A hit replaces the address with `radarFeedHref` using
  `{ fromRadar: false }` (`features/radars/radarReturn.ts`). A miss or failed read preserves the current route
  and filters while stripping the launch keys. `lib/reference/useReference.ts` exposes when the provider has
  supplied a result, so a failed reference read also allows the query cleanup.
- B13 specifies listing precedence. For a mixed link containing a valid radar and an owner or news key, the
  enabled radar lookup handles the launch. With radars off, the existing owner or news behavior applies.
- `frontend/app/tests/deeplinks/radar.test.tsx` covers parsing, listing precedence, gates, a single replace, miss,
  error and radars off. `frontend/app/e2e/radar-launch.spec.ts` uses the first radar from `radars/list.json`.
  Since 2026-12-24 it also launches with an unknown radar and, tagged `@radars-off`, with radars switched off.
  The default stub run has radars on. The separate `@radars-off` run selects tests tagged for radars or owner off.
- Verification from `frontend`: `pnpm --filter app exec vitest run --config ../vitest.config.mts --project app tests/deeplinks`
  → 5 files, 63 tests passed. The workspace config supplies the fetch guard and aliases.
  `pnpm --filter app lint` → exit 0. `pnpm --filter app exec tsc --noEmit --incremental false` → failed with
  TS2304 for `PageProps` in the two existing main pages and `LayoutProps` in the locale layout. The generated
  Next route types are absent. The dependency preflight warned about the inaccessible pnpm store. The installed
  Vitest and TypeScript binaries produced the same test and typecheck results when run directly.
- The brief names Next.js 16.4. This checkout pins 16.5.0, whose installed navigation guides were used. Playwright
  was not run because the stub API is unavailable. `make ci-frontend` was not run because its build loads env files
  and its generated API check requires Git metadata. `git diff --stat` → invalid worktree Git pointer. A direct
  `git diff --no-index --stat` comparison against the pre-edit copies and `test -s` verified all eight task files.

### Part B, fix round (withdrawn and takedown)

- G1: `CardOrigin` gains `phone` and `album`, and `CardOrigin::cards()` lists the five card origins. `ShowContact`
  logs the phone reply through `SendMessage::whenSent()` and `CardSender::logCompanion()`. This covers the number
  reply and the call-link reply. `CardSender::album()` logs each delivered photo as an `album` row. A takedown edits
  a phone reply with `editMessageText` to `card.withdrawn`. It replaces an album photo with the placeholder and no
  caption. A `source` withdrawal skips both.
- G2: `CardEditor::replacePhoto()` tries the cached id first. Any plain `BadRequest` makes it forget the id and upload
  the placeholder once. A refused upload makes it edit the caption to the notice and log
  `delivery.takedown_media_refused` with the class. The row then ends `edit_failed`. It stays `edit_failed` when a
  repeat finds that caption already set ("not modified"). `PaceTelegramSends` lets an edit
  job make two follow-up calls (`calls > 2`). A job that is not an edit keeps one call.
- G3: `MessageCantBeEdited` and `MessageNotFound` end `edit_failed` without a log line. Any other `BadRequest` ends
  `edit_failed` with `delivery.withdrawn_edit_refused`, which carries the class. The digest job follows the same rule.
- G4: Both edit jobs read `TakedownListingSource::isTakenDown()`. That method checks the number and its survivor.
  - A takedown job whose mark was cleared does nothing.
  - A source job that finds a mark does the takedown edit.
  - The takedown fan-out takes card rows in `sent`, `edited_withdrawn` and `edit_failed`, and digest rows in `sent` and
    `edit_failed`.
  - `delivery:withdraw` dispatches `RepeatTakedownFanOut` five minutes later. It dispatches after the commit.
  - `finish()` updates only while the row is still in the state the job read.
- G5: `delivery:withdraw` marks the given number, its survivor and every alias of the survivor. It raises one event
  and one repeat for each. `--restore` clears the same set.
- G6: The `operator_actions` table is append-only: the model refuses updates and deletes. Its retention is `kept`.
  `App\Services\Audit\OperatorAudit` writes the rows. `delivery:withdraw` requires `--by` and `--reason`, and a
  restore of an unmarked number fails. `telegram:broadcast` requires `--by` on `draft`, `dry-run`, `confirm`,
  `pause` and `resume`. `dry-run` counts as a state change because it stores the token. Each of these actions writes
  one row after it succeeds. `status` writes none. The audit replaces the earlier `delivery.withdraw` log line.
- G7: `RecheckDeliveredListings` does nothing while `DeliveryPause` is on.
  - It first re-dispatches `EditDigestWithdrawn` for digest rows that have been `withdraw_pending` for more than ten
    minutes. It releases the job's unique lock first, because a job that never started would hold that lock for a
    day. The fan-out stamps `edited_at` when it sets the pending state. This sweep also runs on stubs.
  - Both caps are checked with `>=` before each event: the run cap and `delivery.recheck_max_withdrawals_per_day`
    (1 000, a cache counter per Tashkent date).
  - A batch of at least ten numbers with more than half withdrawn logs `delivery.recheck_anomaly`, raises nothing and
    ends the run.
  - Only card and digest rows are rechecked.
- G8: The re-render counts `edit_failed` rows as withdrawn. `DigestComposer::withoutWithdrawn()` writes the body back
  before the edit, with withdrawn rows emptied and their buttons removed. The snapshot is written in its own step
  after the copy rows. A failed write logs `delivery.digest_snapshot_failed` with the user id and the class only.
- G9: `CardCallback` matches only `CardOrigin::cards()`.
- G10: `TakedownListingSource` queries `listing_marks` nowhere while `sources.native_stubs` is on.
- G11: `DeliveryEligibility` answers `listing_taken_down` before `listing_rented`. No metric is labelled by the
  eligibility reason, because the outbox fails every such row as `ineligible`. So no metric label was added.
- G12: `ContactRequestService::create()` answers not found for a taken-down listing.
  `SourceManager::resolve()` sends a listing feature through `listings()`, so it is wrapped too.
  `tests/Feature/Sources/ListingSourceWrapTest.php` checks every listing feature against every bound driver through
  both entry points. It lives under Feature because it needs the container. `landing` is stub-only and has no
  takedown read.
- B8 deep link: no `/start` payload sends a card. `--l<n>` sends the WP-52 hand-off preview, which writes no copy
  row. The deep-link test's positive control is therefore that hand-off, and after the takedown no hand-off is sent.
  The card positive control (a card is sent and one copy row is logged, then no card and no new row after the
  takedown) is in the by-number `ln` test.
- Earlier tests changed:
  - `NativeStubsTablesTest`: unchanged; G10 fixed the code.
  - `PersonalSchemaTest`: `taken_down_at` added.
  - `RadarConfigTest`: the `recheck_*` keys and `broadcast_rate` added.
  - `txt-keys.json` and `translation-status.json`: the two new keys added.
  - `ErasureServiceTest` (`:90` test only): a snapshot row and a recipient row, one of each expected.
  - `ShowContactTest`: the phone reply now writes one `phone` row, and the test checks that the row holds no digit run.
  - `BroadcastTest`: `--by` added to the state-changing calls. This file overlaps with the broadcast work.
  - `WithdrawnCardEditTest`: the upgrade case now sets the mark.
  - `RecheckDeliveredTest`: the 200-cap case is rewritten with a cap of 20 and sparse withdrawals, because an
    all-withdrawn batch is now an anomaly.
  - `TakedownTest`: the helper passes `--reason`, and the deep-link case is rewritten.
- New tests: `TakedownReachTest` covers G1–G12. `RecheckDeliveredTest` adds the G7 cases.
  `PaceTelegramSendsTest` adds the call-count rules, `CardMapPhotosTest` the album rows, and `ListingSourceWrapTest`
  the wrapping.
- Open:
  - Closed: `operator_actions` has a PostgreSQL trigger that refuses an update or a delete, as `owner_moderation_actions`
    (`tests/Pgsql/Delivery/OperatorAuditTest.php`).
  - An anomaly batch leaves its numbers uncached. The next run reads them first and stops again until the source
    settles, which follows from G7 as written.
  - The sweep filters on `state` and `origin`, and no index covers that (KI-89).
  - The venue reply of «На карте» and the hand-off message are not logged, so a takedown does not reach them. G1 names
    only the phone reply and the album (KI-87).
- Verification on SQLite in memory, array cache and fake Telegram calls:
  `APP_KEY=… php artisan test --compact` → 9 297 tests, 9 145 passed, 6 failed, 146 skipped, 87 141 assertions. The
  six failures belong to the card-sample and broadcast work of the other fix-round agent: `SourceHonestyTest` (2),
  `StubIsolationTest` (2), `ApiRoutesTest` (1) and `ErasureServiceTest` "names every per-user route limiter" (1).
  `vendor/bin/phpstan analyse --memory-limit=2G` → 0 errors. `vendor/bin/pint --test` → passed. PostgreSQL and
  Redis were not run.

### Part B, fix round (broadcasts and sample)

- G13: `SendBroadcastBatch` delays the `i`-th recipient job of a window by `floor(i / share)` seconds, where `i`
  counts the jobs it dispatches. The queue keeps whole seconds, so each second gets `share` jobs. The window still
  waits `ceil(100 / share)` seconds.
- G14: `TelegramPacer::broadcastRate()` returns `max(1, min(delivery.broadcast_rate, global − 15))`. It no longer
  clamps at 20. A global rate of 10 gives a share of 1.
- G15: `BroadcastService::switchedOff()` is true outside `local` and `testing` while `telegram.broadcast_enabled` is
  off.
  - `confirm` checks it before it consumes the token. `start` and `resume` check it too. The old production-only
    check is gone.
  - Both jobs check it first. The message job checks before it claims the row, so the row stays `pending`.
  - `BroadcastService::halt()` pauses only a `running` broadcast, through a conditional update. It logs the event with
    `broadcast_id` only, and only when the status changes.
- G16: without `--token`, `confirm` asks `Confirmation token` through `secret()`.
- G17:
  - `SendBroadcastBatch` has a fourth constructor argument, `waits`, and `MAX_WAITS = 60`. A wait at the limit pauses
    the broadcast and logs `broadcast_stalled`. A new window starts counting at 0 again.
  - `failed()` pauses the broadcast with `broadcast_batch_failed`, but only for its own `dispatch_generation`.
  - `SendBroadcastMessage` catches `Unauthorized` (`401` or `404`). The row goes back to `pending`, the job logs
    `broadcast_bot_unauthorized` and pauses the broadcast. It then rethrows, so the middleware's breaker still counts
    the failure.
- G18: the run 2 migration was edited in place. It adds `broadcast_recipients.created_at` (`useCurrent()`) and an
  index on `(created_at, id)`. `start()` sets the column. The model has `UPDATED_AT = null`. `config/retention.php`
  now gives the table a `delete` rule: `created_at`, 90 days, key `id`, run by `privacy:purge-operational`.
  `broadcasts` stays `kept`.
- G19: `BroadcastHtml` allows `a`, `b`, `strong`, `i`, `em`, `u`, `s`, `code` and `tg-spoiler` directly inside
  `blockquote`. A nested `blockquote` or a `pre` inside one is still refused.
- G20: `ErasureService::SUFFIXED_USER_LIMITERS` (`v1-card-sample` → `|short`, `|daily`) is cleared as
  `md5(name.'user:'.id.suffix)`, the key `ThrottleRequests` builds.
- G21: `CardSampleSender` writes a `failed` `sample` copy with a null `message_id` when a call was let through and the
  outcome is ambiguous. That covers no answer, a non-Bot-API or 2xx answer without a valid id, a `408` and a `5xx`.
  `is_photo` comes from the sampled listing's photo count. A definite refusal writes nothing, and neither does a `429`,
  a pause or a pacing refusal.
- G22: the `v1-card-sample` limiter answers `Limit::none()` while `sources.native_stubs` is on.
  `CardSampleContractTest` no longer calls `travel(30)`.
- G23: unchanged.
- Earlier tests changed:
  - `SourceHonestyTest`: the sample answers `native`, and with stubs forbidden it gives the native `200`.
  - `StubIsolationTest`: the controller is out of the allow-list and the expected map. The scan-honest sample is now
    `AnswerNativeStubs` naming `NativeStubs`.
  - `ApiRoutesTest`: `settings.card-sample` is under `v1-card-sample`.
  - `ErasureServiceTest`: the limiter-name case includes `SUFFIXED_USER_LIMITERS`. The bucket case posts to the
    route and reads both sample keys.
  - `BroadcastTest`: the share's clamp dataset changed, and `[30, 20]` is now 10. The production test became a
    switch test for production and staging, and the refusal now reads "switched off".
  - `CardSampleContractTest`: `travel(30)` removed.
- Built differently from the decisions as written:
  - G13 floors the delay to whole seconds.
  - G15 and G17 use two event names of their own besides the two the spec names: `broadcast_batch_failed` and
    `broadcast_bot_unauthorized`.
  - G21 writes the row for an answer without an id in `CardSampleSender`, not in `CardSender`, because `onAccepted`
    still throws. The row has no `source_channel` or `source_post_id`.
  - G22 also leaves the native body unlimited when `native_stubs` is on and `allow_stub` is off. Only `local` and
    `testing` boot with that combination.
- Verification:
  - SQLite, array cache, throwaway key: `php artisan test --compact` ran 9,287 tests. 9,125 passed, 146 were skipped
    and 16 failed. All 16 failures are in the other half's list: `NativeStubsTablesTest` (10), `PersonalSchemaTest`,
    `ErasureServiceTest:90`, `RadarConfigTest`, `RuCatalogueTest` and `UzEnCatalogueTest` (2).
  - `vendor/bin/phpstan analyse --memory-limit=2G`: 0 errors. `vendor/bin/pint --test`: passed.
- Open:
  - Merge points with the audit half (G6): `BroadcastCommand`, `BroadcastService`, `BroadcastTest`,
    `ErasureServiceTest` and `config/retention.php`. The older confirm, pause and resume cases of `BroadcastTest`
    pass no `--by`.
  - The run 2 migration changed in place. A database that already ran it must run it again before the OpenAPI export.
  - A `DeliveryPause` or an open breaker can outlast 60 waits, which is about 10 minutes at share 10. The batch then
    pauses the broadcast as stalled, and an operator has to resume it.
  - Not run: `tests/Pgsql` (no test there names the purge or the table) and `composer openapi:check` (no route,
    request or resource changed).

### Part A, step 1

| Assumed in this spec | Name or contract in the working copy |
| --- | --- |
| `DatabaseRadarOutbox`, `DeliveryLedger` alongside the job | They are in `App\Services\Delivery`. The job is `App\Jobs\Radar\DeliverRadarItems`. `radar:release` is `App\Console\Commands\Radar\ReleaseRadars`. |
| `dueUsers`, `dueFor`, `claim`, `markSent`, `markFailed`, `defer(item, seconds)` | The outbox also provides `claimSend()`, `markSending()` and `markUnknownOutcome()`. Its marks and `defer()` take the claim time. Failure and deferral accept a shared `now` for the group. |
| The send's ledger row is marked sent | `DatabaseRadarOutbox::markSent()` calls `DeliveryLedger::attachMessage()` on `radar_deliveries`. `BotListingMessage` holds the separately logged Telegram copy. |
| A raw listing number or kind in the item | `OutboxItem::listing` is a `ListingPointer` with `number`, `channel` and `postId`. Its kind is `OutboxKind::Instant`, `QuietHold` or `Digest`. The `RadarSender` and `SentMessage` signatures match. |
| `SendFailed(reason, permanent)` and `SendDeferred(retryIn)` | Those names match. `SendDeferred` also accepts a reason and inherits `permanent = false`. `ClaimBlocked` is a separate claim-time exception. |
| `CardSender::send()` yields the sent message | It takes optional `radar`, `replyTo`, `heading` and `locale`, and returns `CardSendResult` with `status`, nullable `messageId` and nullable `card`. Status constants are `SENT`, `BLOCKED`, `NOT_FOUND`, `SOURCE_UNAVAILABLE`. |
| Card and outbox origin share the same names | `bot_listing_messages` uses `CardOrigin` and `CardMessageState`. `radar_deliveries` uses `DeliveryOrigin`. A blocked card send writes its own `CardMessageState::Failed` copy and dispatches `ChatUnreachable` through WP-53. |
| Number button `k1:ln:<n>:n` | `NumberGridKeyboard::for(numbers, 'n', null)` encodes the listing number in base 36. `OpenListingByNumber` recognizes origin `n` as `CardOrigin::Number`. |
| `ListingSource::previews()`, quiet settings and title | `SourceManager::listings('source.listings.card', context)` picks the viewer's driver and the previews are keyed by requested number. `SettingsService::get()` exposes `quietHours`, `digestHours` and `currency`. `QuietWindow::endAfter()` also returns the next end outside the window, so the guard first calls `contains()`. WP-55 exposes `RadarTitle::of()` and `many()`. |
| Telegram API refusal and pacing metrics | `TooManyRequests::retryAfter()` supplies the bounded duration, with 30 seconds when Telegram omits it. `TelegramClient` already counts `telegram_send_total`. `BotMetrics` supplies counters and gauges, and `MetricLabels` controls allowed labels. |

### Part A after the fix round

- A0–A14 were already recorded in this working copy. They were missing from the copy used for the external build.
- WP-46 caps each digest at 50 outbox items. A slot with more than 50 items produces a second digest in the next
  run. Each message's header counts the items in that send, including its overflow. Only shown rows get copy logs.
  Each expired item fails individually. Missing, merged and withdrawn previews fail as `listing_gone`.
- WP-46's claim, deferral, queue, warning and tests are restored from the supplied baseline. `ChatReachability`
  and `DeliveryEligibility` retain the earlier log contexts. The author check uses the opt-in `noWait` context.
  Query failures reaching the job are reported with the SQLSTATE. A busy legacy source defers a send by 10–15 seconds.
- The local paced client reserves global capacity before every call. WP-53's fallbacks after a definite `400`
  reuse the same per-user slot. Ambiguous responses and failures recording a Telegram-accepted send retain the
  ledger claim as `unknown_outcome`. Reconciliation counts only claims inside the message-id retention window.
- `delivery_lag_seconds` and `delivery_release_lag_seconds` are gauges holding the latest observed values.
  `BotMetrics` has no histogram. Failure reasons and deferral causes use fixed metric label values.
- The incident pause is a shared cache key. `php artisan cache:clear` lifts it. If the incident is still active,
  run `delivery:pause on` again and confirm with `delivery:pause status`.
- `RadarSwitchOnTest` creates a radar through the API, verifies its filter set, plans the match through the WP-46
  planner and sends through the real outbox job. With both switches off it also runs `radar:release`.

### Open for the lead

- The lead owns PostgreSQL and Redis verification, backend CI, PR A, and the staging and production switch-on.
- Part B covers the Mini App link reader, `card_style`, the native sample endpoint and steps 8–12.

### Part A verification

- `php artisan test --compact tests/Feature/Delivery tests/Unit/Delivery tests/Unit/Telegram tests/Arch tests/Feature/Bot tests/Feature/Radar tests/Feature/Sources tests/Feature/Telegram`
  with a generated `APP_KEY` and temporary Laravel runtime storage passed with 3,978 tests, 57,470 assertions and
  34 skips.
- `vendor/bin/phpstan analyse --memory-limit=2G --debug` passed with zero errors. The parallel run could not open
  its loopback socket in the sandbox.
- `vendor/bin/pint --format agent <changed PHP files>` completed successfully.
- PostgreSQL and live Redis were unavailable in the delegate sandbox. Backend CI and Pint dirty mode require git.

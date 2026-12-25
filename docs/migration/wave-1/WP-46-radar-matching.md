# WP-46 — Radar matching and delivery planning

| Field | Value |
| ----- | ----- |
| Stage | C |
| Status | WAITING (merged in #142, Horizon #141, env keys #140; the four migrations on the servers pending; DEC-114, DEC-115) |
| Depends on | WP-45 |
| Size | about 2 600 changed lines, L |
| Behaviour reference | `25` §5 (matching and delivery planning), §4.5 (limits); `24` §8.3 (RK-25); `15` §3.5, §3.6 rows 6–9, §3.10 (time zones); `16` SEC-REQ-014, SEC-REQ-029; tasks `tasks/backend/KV-BE-108-radar-match-job.md` (exclusions, one delivery per user), `KV-BE-109-delivery-ledger.md` (claim and release), `KV-BE-110-delivery-planner.md` (quiet hours, digest slots), `KV-BE-111-radar-lifecycle-listeners.md` (what drops pending items). The SQL match predicate of `KV-BE-107` is not built in Wave 1; `backend/config/horizon.php` (queues) |
| Needs from the production track | 1. Review the small shared-file PR that adds `supervisor-radar` (queue `radar`) to `backend/config/horizon.php`; Horizon restarts with the deploy. 2. Confirm the Laravel scheduler runs every minute on staging and production. 3. Approve three migrations on production (`radar_filter_sets`, `radar_deliveries`, `radar_outbox`, new and empty). *Added while executing:* and a fourth, `2026_11_29_000335_add_activated_at_to_radars_table`, a nullable column on `radars` (see "Handoff"). 4. Server env: `RADAR_MATCHING_ENABLED=false` now; it becomes `true` with the bot's sending package (WP-57), when the feed feature is on a real source and a sender exists — together with `RADAR_CREATION_ENABLED` (WP-11), which stays unset until then, so no radar exists on the servers that could be matched (DEC-51). Leave `RADAR_POLL_INTERVAL` and `RADAR_POLL_BUDGET_PER_MINUTE` blank (defaults 300 and 60) unless the operator's limits say otherwise. *Added while executing:* 5. Watch the `unknown_outcome` counts of `radar:status` once matching is on; the staging test needs a real legacy key (AM-136) |

## Goal

New listings reach the outbox of every user whose active radar they match — exactly once per user and listing, at
the right time for the user's quiet hours and digest hours. HOMI finds new listings by polling the listing source
once per distinct filter set. The bot's sending package only has to implement one small interface to deliver what
the outbox holds.

## Scope

In: filter sets and their poller; the matcher's fan-out with per-user exclusions; the delivered set (ledger); the
delivery planner; the outbox table, its interface, the delivery job and the sender contract with a null
implementation; lifecycle listeners; scheduler entries; the `radar` queue; retention of the outbox.

Out: rendering and sending cards and digests, pacing towards Telegram, editing cards of withdrawn listings (WP-57,
which binds the sender); the bot's radar screens (WP-55); matching by SQL over HOMI's own listings (Wave 2).

## Decisions that bind this package

- Radars are matched and delivered by HOMI through the new bot (DEC-43).
- In Wave 1 the matcher polls the listing source per distinct filter set and compares with what it has seen
  (`25` §5); identical filters of many users cost one poll (RK-25).
- The matcher never runs on stub data: real users must not get demo listings in their chat (RK-27).
- Until the bot's sending package is live nobody can create a radar on staging or production (DEC-51, the switch
  of WP-11 and WP-45), so the matcher has nothing to do there; WP-57 switches creation and matching on together.
- A delivered listing is never delivered again to the same user, whatever radar matched (task `KV-BE-109`).
- Time rules are computed in Asia/Tashkent wall-clock through the zone name; storage is UTC (ADR-0006).
- Behaviour changes stay off (DEC-36): no cap on instant cards per radar (DEC-20 undecided → `null`).

## Design

### Filter sets and polling

Table `radar_filter_sets`: `hash` (char 64, primary key — the canonical hash that `radars.filters_hash` holds),
`filters` (`json`, the 25 keys with `posted_days` null), `city`, `deal`, `seen_numbers` (`json`, the newest 200
listing numbers seen), `baseline_at`, `last_polled_at`, `next_poll_at` (indexed), `failures` (small integer),
timestamps. `App\Services\Delivery\FilterSetRegistry` keeps one row per hash that has an active radar (listener on
`RadarSaved` and `RadarDeleted`); rows without one are removed by the daily `radar:prune`.

Command `radar:poll`, scheduled every minute with `onOneServer()` and `withoutOverlapping()`:

1. Stop when `config('radar.matching_enabled')` is false, when `source.listings.feed` resolves to `stub` for a system
   context, or when the legacy breaker is open.
2. Take the sets with `next_poll_at <= now` that have an active radar, oldest first, at most
   `config('radar.poll_budget_per_minute')` (60).
3. For each: set `next_poll_at = now + poll_interval (300 s) + up to 30 s of jitter` and dispatch
   `App\Jobs\Radar\PollFilterSet` (queue `radar`, unique per hash for 300 s, one try, timeout 60 s).

`PollFilterSet::handle()`:

1. `ListingSource::feed()` with the set's filters, `sort = new`, in `SourceContext::system()` — the legacy client
   treats it as a background call and gives it only its share of the outbound budget (WP-41). No new matcher comes
   with the owner cabinet: the system-context feed includes native listings once WP-86 is merged, and WP-86 adds the
   test that a listing published between two polls is delivered by the next (*added by the owner-cabinet plan*).
2. First poll (`baseline_at` null): remember the numbers of the page as seen, set the baseline, deliver nothing. The
   past belongs to the starter list of WP-45.
3. Later polls: new numbers are those not in `seen_numbers`. When every number of a page is new, read the next
   page, at most `config('radar.poll_max_pages')` (3). Put the new numbers at the head of the ring and cut it to 200.
4. For each new listing, oldest first: `RadarMatcher::fanOut($set, $summary)`.
5. Source unavailable: `failures + 1`, `next_poll_at = now + min(interval × 2^failures, 3 600 s)`, no exception;
   a success resets `failures`.

Only new listings trigger matching; a price change of an old listing does not (the legacy triggers are unknown,
Q-API-027).

### Fan-out (`App\Services\Delivery\RadarMatcher`)

`fanOut(RadarFilterSet $set, ListingSummary $listing): int` (number of planned deliveries). Active radars with that
hash are read in chunks of 500 with their users. Per chunk, with one query per rule, these users are dropped:

| Rule | Source |
| ---- | ------ |
| access blocked | `access_grants.state = 'blocked'` |
| chat not reachable (only when `radar.require_chat`) | `users.bot_chat_state <> 'active'` |
| listing hidden by the user | `hidden_listings` |
| author blocked by the user | `blocked_authors` against the listing's author key (`listing_refs`, or the key on the summary) |
| the radar's hide rule matches | `HideRuleSet::excludes()` of WP-45; adds 1 to `radars.hidden_count` |
| vote-marked as rented | `listing_marks` (WP-44) |
| already delivered | `radar_deliveries` |

Each remaining pair goes to `DeliveryPlanner::plan()`. A listing that matches two filter sets of one user is planned
once: the outbox is unique per user and listing, and an existing unreleased `digest` row is upgraded when the second
radar is `instant` (an instant radar wins, then the older one). A warning is logged when one listing reaches more
than `config('radar.fanout_warn')` (5 000) users.

### Delivered set (`App\Services\Delivery\DeliveryLedger`)

Table `radar_deliveries`: `id`, `user_id` (foreign key, cascade), `listing_number`, `source_channel`,
`source_post_id`, `first_radar_id` (ULID, nullable, not a foreign key), `origin` (`instant`, `digest`, `starter`),
`chat_id`, `message_id` (`bigInteger`, nullable), `delivered_at`. Unique (`user_id`, `listing_number`).

- `delivered(User, list<int>): list<int>` — implements `DeliveredSet` of WP-45 and replaces its null binding.
- `claim(User, ListingPointer, ?Radar, DeliveryOrigin): bool` — `insertOrIgnore`; true only for the caller that
  inserted.
- `attachMessage(User, int $number, int $chatId, int $messageId)`; `release(User, int $number)` — removes a claim
  when the send failed for good before any message existed, so a later match can deliver.

Rows are kept (numbers only) so a listing is never sent twice even months later.

### Planner (`App\Services\Delivery\DeliveryPlanner`)

`plan(User, Radar, ListingPointer, CarbonImmutable $now): ?RadarOutboxItem` computes one release time from the
user's settings (`QuietWindow`, `DigestSchedule` of WP-40):

| Radar mode | Now is | `kind` | `release_at` |
| ---------- | ------ | ------ | ------------ |
| `instant` | outside quiet hours | `instant` | now |
| `instant` | inside quiet hours | `quiet_hold` | the end of the quiet window («всё, что появилось за ночь, — одной подборкой утром») |
| `digest` | any | `digest` | the next digest hour at or after now; if that hour lies inside quiet hours, the end of the window |

A digest radar of a user without digest hours uses `config('delivery.default_digest_hours')` (`[9]`). The quiet
window is half-open `[start, end)`; a window of 24 hours counts as off. Starter listings are **not** planned here:
legacy sends them as one list message right after a radar is saved (BR-API-079, BOT-052), which is the wizard package
of the bot (WP-54). That package claims each starter listing in the delivered set with origin `starter`
(`DeliveryLedger::claim()`), so the matcher never sends it again. `replanForUser(User)` recomputes `release_at` of the user's unreleased `quiet_hold`
and `digest` rows; it runs on `SettingsChanged` when quiet or digest hours changed. After commit, a row with
`release_at <= now` raises `App\Events\Delivery\DeliveryDue` (user id).

### Outbox — the seam for the bot (WP-57)

Table `radar_outbox`: `id`, `user_id` (foreign key, cascade), `radar_id` (ULID, nullable), `listing_number`,
`source_channel`, `source_post_id`, `kind` (`instant`, `quiet_hold`, `digest`), `matched_at`,
`release_at`, `claimed_at`, `sent_at`, `failed_at` (`timestampTz`, nullable), `fail_reason` (string 32, nullable),
`attempts` (small integer). Unique (`user_id`, `listing_number`); index (`sent_at`, `failed_at`, `release_at`);
index (`user_id`, `release_at`).

```php
namespace App\Services\Delivery\Contracts;

interface RadarOutbox {
    /** @return LazyCollection<int, int> ids of users with something due, by the database clock */
    public function dueUsers(CarbonImmutable $now): LazyCollection;
    /** @return Collection<int, OutboxItem> unsent, unclaimed, release_at <= now, ordered by matched_at */
    public function dueFor(User $user, CarbonImmutable $now): Collection;
    public function claim(OutboxItem $item): bool;
    public function markSent(OutboxItem $item, int $chatId, int $messageId): void;
    public function markFailed(OutboxItem $item, string $reason, bool $permanent): void;
    /** Pacing: release the item again after $seconds; no attempt is counted. */
    public function defer(OutboxItem $item, int $seconds): void;
}

interface RadarSender {
    public function sendCard(User $user, OutboxItem $item): SentMessage;              // instant
    /** @param list<OutboxItem> $items */
    public function sendDigest(User $user, array $items): SentMessage;                // quiet_hold, digest of one slot
}
```

- `OutboxItem` (readonly): `id`, `userId`, `radarId`, `ListingPointer $listing`, `kind`, `matchedAt`, `releaseAt`.
  `SentMessage`: `chatId`, `messageId`. A sender signals failure with `App\Exceptions\Delivery\SendFailed`
  (`reason`, `permanent`), and "not now" with its subclass `App\Exceptions\Delivery\SendDeferred` (`retryIn`
  seconds): a send limit or a `retry_after` from Telegram. The job answers a deferral with `defer()` for the item
  (for a digest, every item of the group), stops the loop for this user and dispatches itself again with that
  delay, so pacing never uses up attempts. The limits themselves are WP-57.
- `claim()`, in one transaction: lock the row; refuse when it is sent, failed, or claimed less than
  `config('delivery.claim_timeout')` (300 s) ago; run `DeliveryEligibility::check()` — the radar still exists and is
  active, the user is not blocked, the chat is reachable (when required), the listing is not hidden, its author not
  blocked, no hide rule matches; then `DeliveryLedger::claim()`. Ineligible or already delivered → the row is marked
  failed with reason `ineligible` or `duplicate` and `false` is returned. This closes the gap between planning and
  sending (`15` §3.6 rows 6–8).
- `markSent()` sets `sent_at` and stores chat and message id on the ledger row. `markFailed()`: permanent → sets
  `failed_at` and releases the ledger claim; transient → clears the claim, releases the ledger claim, adds an
  attempt and moves `release_at` by 1, 5 or 15 minutes; the fifth attempt becomes permanent. `defer()` clears the
  claim and releases the ledger claim in the same way and adds no attempt. Without the release, the next `claim()`
  of the same row would find its own ledger row and fail the item as `duplicate`.
- The ledger origin passed by `claim()` follows the item's kind: `instant` → `instant`; `quiet_hold` and `digest` →
  `digest` (both leave as a digest message).
- `App\Services\Delivery\DatabaseRadarOutbox` implements `RadarOutbox`.

Job `App\Jobs\Radar\DeliverRadarItems` (queue `notifications` — outbound sending must not wait behind incoming
updates on `telegram`; unique per user id, one try): reads `dueFor()`, sends `instant` items one by one through
`sendCard()`, and groups `quiet_hold` and `digest` items that share
a `release_at` into one `sendDigest()` call — one digest per user and slot. Each item is claimed before sending and
marked after. The job is dispatched by a listener on `DeliveryDue` and by the command `radar:release` (scheduled
every minute, iterates `dueUsers()`). It carries the user id, not the model, and implements
`ShouldBeUniqueUntilProcessing`: with plain `ShouldBeUnique` the lock is held until `handle()` returns
(`Illuminate\Queue\CallQueuedHandler`), so the job's own re-dispatch after a deferral would be dropped silently. Two
runs for one user may then overlap; the claim per item makes that harmless.

This package binds `App\Services\Delivery\NullRadarSender`: with it the job returns without claiming anything, so
items wait untouched. WP-57 binds its sender and changes nothing else here.

### Lifecycle listeners (queue `radar`; as built `default`, see As built)

| Event | Effect |
| ----- | ------ |
| `RadarSaved` (any kind), `RadarDeleted` | `FilterSetRegistry::sync()` for the old and new hash |
| `RadarSaved` with kind `paused`, `RadarDeleted` | delete the radar's unsent outbox rows (a paused radar sends nothing, including what was held for the morning) |
| `SettingsChanged` with quiet or digest hours | `replanForUser()` |
| `App\Events\Telegram\ChatUnreachable` (raised by the bot later; the class is created here) | delete the user's unsent rows; radars stay as they are |

### Queue, schedule, retention

- `backend/config/horizon.php` (shared file, separate PR): `supervisor-radar` — connection `redis`, queue `radar`,
  `balance` `simple`, one process (two in production), `tries` 1, `timeout` 120, `memory` 256.
- `routes/console.php`: `radar:poll` and `radar:release` every minute; `radar:prune` daily at 04:10 Asia/Tashkent —
  deletes outbox rows 30 days after `sent_at` or `failed_at` and filter sets without an active radar.
- `radar:status` prints: sets, sets due, sets failing, outbox rows pending, due and failed in the last hour.
- `backend/config/radar.php` gains `matching_enabled`, `poll_interval`, `poll_budget_per_minute`, `poll_max_pages`,
  `seen_ring`, `fanout_chunk`, `fanout_warn`; new `backend/config/delivery.php`: `default_digest_hours`,
  `instant_cap_per_radar_per_hour` (null), `claim_timeout`, `retry_minutes`, `max_attempts`, `outbox_retention_days`.

Tables with a user link, for the erasure registry of WP-47: `radar_deliveries`, `radar_outbox`.

## Files

- Three migrations; `backend/app/Models/{RadarFilterSet,RadarDelivery,RadarOutboxItem}.php` with factories
- `backend/app/Services/Delivery/{FilterSetRegistry,RadarMatcher,DeliveryLedger,DeliveryPlanner,DeliveryEligibility,DatabaseRadarOutbox,OutboxItem,SentMessage,NullRadarSender}.php`
- `backend/app/Services/Delivery/Contracts/{RadarOutbox,RadarSender}.php`; `backend/app/Enums/Delivery/{OutboxKind,DeliveryOrigin}.php`
- `backend/app/Jobs/Radar/{PollFilterSet,DeliverRadarItems}.php`; `backend/app/Console/Commands/Radar/{PollRadars,ReleaseRadars,PruneRadars,RadarStatus}.php`
- `backend/app/Events/Delivery/DeliveryDue.php`, `backend/app/Events/Telegram/ChatUnreachable.php`,
  `backend/app/Exceptions/Delivery/{SendFailed,SendDeferred}.php`; `backend/app/Listeners/Radar/*.php` (the four
  rows above and `DispatchDeliveryOnDue`)
- `backend/config/{radar,delivery}.php`, `backend/routes/console.php`, `backend/app/Providers/AppServiceProvider.php`
  (bindings); `backend/config/horizon.php` — separate shared-file PR
- `backend/tests/Unit/Delivery/DeliveryPlannerTimeTest.php`; `backend/tests/Feature/Delivery/{PollFilterSetTest,RadarMatcherTest,DeliveryLedgerTest,DeliveryPlannerTest,RadarOutboxTest,DeliverRadarItemsTest,LifecycleListenersTest,RadarCommandsTest}.php`;
  `backend/tests/Pgsql/DeliveryRaceTest.php`; `backend/tests/Support/FakeRadarSender.php`
- `backend/.env.example` (`RADAR_MATCHING_ENABLED`, `RADAR_POLL_INTERVAL`, `RADAR_POLL_BUDGET_PER_MINUTE`) —
  separate shared-file PR

## Steps

1. Read the four task files for rules, edge cases and test names, the skills `laravel-queues` and
   `configuring-horizon`, and `15` §3.10. Tests first in every step; time tests use a frozen clock.
2. Migrations and models. `DeliveryLedger`; bind it as `DeliveredSet`.
3. `DeliveryPlanner` with the time matrix; `replanForUser`; `DeliveryDue`.
4. `DatabaseRadarOutbox`, `DeliveryEligibility`, `OutboxItem`; the two contracts; `NullRadarSender`.
5. `DeliverRadarItems` with `FakeRadarSender` in tests; `radar:release`.
6. `FilterSetRegistry`, `PollFilterSet`, `radar:poll` with its three stop conditions.
7. `RadarMatcher::fanOut` with the exclusion rules.
8. The listeners; `radar:prune`; `radar:status`; the schedule.
9. The Horizon PR; Pint, PHPStan, `make ci-backend`; the env PR; deploy with matching off.

## Behaviour to reproduce

- An instant radar sends one card at once; a digest radar sends at the user's digest hours; nothing arrives in quiet
  hours, and what was held arrives as one message when they end (legacy bot behaviour, task `KV-BE-110`).
- One listing reaches one user once, through whichever radar (task `KV-BE-109`).
- Hidden listings, blocked authors, hide rules and already delivered listings never produce a delivery — checked
  when matching and again when claiming (fix of LB-API-041).
- A deleted or paused radar sends nothing more; an erased user leaves no job that recreates rows (`15` §3.6 row 9:
  jobs load the user by id and stop when it is gone).
- A retried or duplicated job changes nothing: every write is an `insertOrIgnore` on a unique key (`15` §3.5).

Edge cases: quiet hours 22–8 with a digest at 20 → 20:00 Tashkent is outside, sent at 15:00 UTC; settings changed
to a window that contains now while instant items are due → they move to the window end; `dueUsers()` compares with
the database clock, not the worker's; with no sender bound, rows accumulate and are pruned only after they were sent
or failed — check `radar:status` before turning matching on.

## Tests

- Planner time matrix (unit, dataset; files under `tests/Unit` have no application, so the time rule is a pure
  function that receives the default digest hours as an argument): the quiet presets of WP-11 at start − 1 s, start, end − 1 s, end; `null`
  quiet hours; digest hours `[9]`, `[9, 19]`, `[12, 20]`, `[19]` with the next-day wrap at 19:00 UTC; a digest hour
  inside quiet hours moves to the window end; no digest hours → default; results identical under process time zones
  `UTC` and `Asia/Tashkent`.
- Planner: `plan` twice → one row; digest row upgraded by an instant radar; replan after
  quiet hours are switched off makes held rows due; `DeliveryDue` only after commit.
- Ledger: `claim` true once and false afterwards; `delivered` subset; `release` allows a new claim; rows of user A
  never answer for user B.
- Outbox: `dueFor` order and filters; `claim` refuses sent, failed and freshly claimed rows and re-claims a stale
  one; ineligible cases one by one (radar deleted, radar paused, user blocked, listing hidden, author blocked, hide
  rule) → `false` and reason; duplicate in the ledger → `false`; transient failure backs off 1, 5, 15 minutes and
  becomes permanent on the fifth; a permanent failure releases the claim.
- Delivery job (`FakeRadarSender`): two instant items → two cards; three held items of one slot → one digest with
  three items; `SendFailed` transient and permanent; `SendDeferred` defers the item (every item of a digest group),
  counts no attempt, stops the loop for that user and dispatches the job again after the delay; with
  `NullRadarSender` nothing is claimed.
- Poller (fake `ListingSource`): first poll baselines and plans nothing; a later poll plans only unseen numbers,
  oldest first; a fully new page pulls the next, up to three; the ring is cut to 200; source unavailable → back-off
  and no failed job; `radar:poll` stops when matching is off, when the feed driver is `stub`, and when the breaker
  is open; the budget limits the number of dispatched jobs; two users with equal filters cause one source call.
- Matcher: each exclusion row; `hidden_count` incremented by a hide rule; one listing in two sets of one user →
  one outbox row; chunking over 1 200 radars.
- Listeners: pause and delete drop unsent rows; filter set created and pruned; chat unreachable drops the user's
  rows; replays are harmless.
- `pgsql` group: a radar deleted while its poll job runs → nothing sent after the delete commits; a starter claim
  in the ledger racing a poll of the same listing → the poll plans nothing for it; two workers claiming one item →
  one wins.

## Acceptance checklist

- [ ] One poll per distinct filter set and interval; the poller never runs on the stub driver or with matching off.
- [ ] A new listing produces one outbox row per matching user, with the release time of the user's settings.
- [ ] Hidden, blocked, hide-ruled, vote-marked and already delivered listings are excluded at match and at claim.
- [ ] `RadarOutbox`, `RadarSender`, `OutboxItem` and the job `DeliverRadarItems` exist as specified; a fake sender
      delivers cards and digests in tests; the null sender leaves rows untouched.
- [ ] Pause, delete, settings changes and an unreachable chat adjust the outbox as specified.
- [ ] `supervisor-radar` is in Horizon (shared-file PR merged); the three commands are scheduled; `radar:status` works.
- [ ] The PR names the migrations, the env keys and the fact that `RADAR_MATCHING_ENABLED` stays false, and radar
      creation off, until the bot's sending package (WP-57) is deployed.
- [ ] `make ci-backend` and the `pgsql` group are green.
- [ ] On staging, for a test (feed feature on legacy with a real key — the poller refuses the legacy fixtures,
      AM-136): the production track switches radar creation and matching on together, the tester creates one radar,
      it gets outbox rows for new listings, visible in `radar:status`; then the radar is deleted and both switches are
      set back to off.

## As built

The package is built as designed, with these points decided in the code (rule 6) or after the reviews. Each one
corrects or completes the design above. The AM rows are in `docs/ai/reports/phase-3-notes.md` §AM. DEC-114 and DEC-115
are the developer's (`docs/migration/decisions/2026-11-29-developer-answers.md`).

**Tables, configuration and the filter-set key**

- Four migrations, all additive:
  - `2026_11_28_19464*` creates `radar_filter_sets`, `radar_deliveries` and `radar_outbox`, all empty;
  - `2026_11_29_000335_add_activated_at_to_radars_table` adds a nullable `radars.activated_at` without rewriting the
    table.
- Beyond the design:
  - an index on `radar_outbox.radar_id`, for the listeners that drop a radar's rows;
  - the nullable `timestampTz` columns `radar_outbox.sending_at` (DEC-114) and `radar_filter_sets.watermark_at`
    (AM-135);
  - the small integer `radar_outbox.author_checks`.
- **The filter-set key is not `filters_hash` alone** (AM-133). `canonicalHash()` sorts the polygon's vertices, so two
  areas drawn with the same vertices in another order would share one poll.
  - The primary key `key` is `RadarFilterSet::keyFor()` = sha256(`filters_hash` . `:` . `polygonDigest()`).
  - `filters_hash` stays as an indexed column.
  - A set's radars are the active radars of that `filters_hash` whose own key matches (`radars` has no polygon
    column).
  - The stored `filters` have `posted_days` null, `next_poll_at` is not nullable, and `seen_numbers` defaults to `[]`.
- `config/radar.php` gains these keys:
  - `matching_enabled` (`RADAR_MATCHING_ENABLED`, blank = off);
  - `poll_interval` (blank = 300) and `poll_budget_per_minute` (blank = 60);
  - `poll_max_pages`, `seen_ring`, `fanout_chunk` and `fanout_warn`;
  - `watermark_tolerance` (1 800 s, no env key).
- `matching_enabled` is the one switch of the radars. While it is off, `radar:poll` polls nothing, `radar:release`
  releases nothing and `DeliverRadarItems` claims nothing, so switching it off stops every radar message at once.
- The new `config/delivery.php` holds every key of the design, plus three keys without env keys: `sends_per_run`
  (20), `digest_max_items` (50) and `claim_lock_timeout_ms` (10 000).

**Ledger and planner**

- `DeliveryLedger` replaces the null `DeliveredSet` of WP-45 (`NullDeliveredSet` is deleted).
  - `delivered_at` is the claim time.
  - A channel longer than the column is stored as null, with its post id.
  - Rows of one user never answer for another.
- `release()` removes only an `instant` or `digest` claim younger than `delivery.outbox_retention_days`.
  - It never removes a `starter` claim of WP-54.
  - It never removes a delivery whose message `radar:prune` has forgotten.
  - The outbox's release of its own stale claim (`releaseOwn()`) skips the age rule but keeps the `starter` rule.
- The planner's time rule is a pure function (`DeliveryPlanner::release()`), tested under the process time zones
  `UTC` and `Asia/Tashkent`.
  - A user without settings gets the default row (`SettingsService::get()`).
  - An empty default digest list sends a digest match at once.
  - Only an unclaimed, unsent, unfailed `digest` row is upgraded, and it keeps its `matched_at`.
  - A failed, unsent row of the pair is turned back into a pending row by a new match, so a permanent failure does
    not block the listing for 30 days. A sent row still blocks, and so does an `unknown_outcome` row: the planner
    never revives it, and its ledger row stops the fan-out first.
- `replanForUser()` covers `instant` rows too: the edge case "settings changed to a window that contains now".
  - It keeps a row in a back-off at its retry time, or moves it to the end of a new quiet window that holds that
    time.
  - "In a back-off" means attempts counted and a release within the longest back-off (15 minutes).
  - A replay with the same settings changes nothing.
- A stored quiet window with equal ends (24 hours) counts as off. The API never writes one; an import could.
  `UserSettingsData::fromModel()` maps it, so neither the planner nor `GET /settings` throws on it.

**Outbox and the delivery job**

- "Pending" is unsent, unfailed, and unclaimed or claimed longer ago than `delivery.claim_timeout` (300 s), so
  `dueFor()` and `dueUsers()` list stale claims.
  - `dueUsers()` pages user ids by key.
  - `radar:release` passes it the database's clock (`DatabaseClock`, `SELECT CURRENT_TIMESTAMP`).
- **At most once** (DEC-114, which revises AM-134).
  - The job claims a send through `RadarOutbox::claimSend()` at one moment, cut to the second, which is the send's
    token.
  - Right before it calls the sender, `markSending()` stamps `sending_at` on the rows still claimed at that token.
    It answers their ids, and only those are sent.
  - `markSent()`, `markFailed()`, `defer()` and `markUnknownOutcome()` act only on a row still claimed at the token.
    So a run never sends or marks a row that another run took over, and never releases another sender's ledger claim
    (a WP-54 starter).
  - A stale claim without `sending_at` sent nothing. It first releases its own ledger row and is claimed again.
    Without the release, every stale re-claim would fail as `duplicate` (AM-134).
  - An unknown outcome is failed for good as `unknown_outcome`. It counts an attempt and keeps its ledger row, so the
    listing counts as delivered. It is either:
    - a stale claim with `sending_at`, or
    - a send that ended in an exception other than `SendFailed` or `SendDeferred`.
  - The result: after a rare crash a card may not arrive, but none arrives twice. The job rethrows such an exception,
    so the failed job is recorded and that user's run stops.
  - On PostgreSQL the claim's transaction waits at most `delivery.claim_lock_timeout_ms` for a lock (`lock_timeout`).
    A longer wait rolls the claim back and gives the send's claims back with their release time kept. The run ends
    with a warning of ids (`ClaimBlocked`) and runs again 5 s later; no job fails.
  - A drop of a claimed row (a listener, `radar:prune`) releases its ledger row only when `sending_at` is not set.
- `claim()` first reads, outside its transaction, everything that may write or call out:
  - the detector switch (Pennant's first read inserts a row, which on PostgreSQL would abort the claim's
    transaction);
  - the user's quiet window;
  - the access gate's read-only decision (`AccessGate::peek()`, DEC-115). It writes no grant, takes no seat lock and
    neither reads nor writes the API's cached decision. In `open` mode with `max_seats`, a user without a grant passes
    while seats are left and is `full` otherwise;
  - only when the gate admits the user and the moment is outside quiet hours, and only for a user who blocked an
    author: the card of a listing HOMI never filed (`DeliveryEligibility::fileAuthor()`, through the card source). So
    the block applies to a listing seconds old.
- About that card read:
  - A filed listing is not read again.
  - The reads of one send stop at the first card that cannot be read now.
- Then, with the row locked, `claim()` does this:
  1. It refuses a row that is gone, sent, failed, freshly claimed or not due yet (a replan moved it).
  2. It settles a stale claim (above).
  3. It reads the radar `FOR SHARE`.
  4. It fails an ineligible row as `ineligible`. Besides the design's checks, ineligible means:
     - the rented vote mark (the checklist's "vote-marked … at claim");
     - a listing withdrawn or merged into another;
     - a card the source does not know.

     A radar that is gone or another user's is failed as `radar_gone`. A blocked user is read from `access_grants`
     directly and is ineligible.
  5. It postpones a row without counting an attempt:
     - for 15 minutes while the gate does not admit the user: paused (team accounts aside), a closed mode without
       admission, no seat left, or no chat while the gate requires one;
     - for 60 s when a card of the send could not be read now (contention or an outage). Every row of the send then
       waits from one moment, so a digest slot stays one digest. This is never counted.
     - A card refused for a reason of its own (a contract error, any other throwable) counts in `author_checks`. The
       tenth refusal fails the item as `author_unchecked`.
  6. It holds a row inside the user's quiet hours until the window's end, an `instant` row as `quiet_hold`. So a
     back-off, a deferral or a late run never sends at night.
  7. It claims the ledger.

  District and author key come from `listing_refs`; the card read files them there.
- How a send fails or waits:
  - A permanent failure counts an attempt too.
  - The fourth and later transient back-offs reuse 15 minutes.
  - Back-off and deferral count from one moment for the whole send, so a digest keeps one release time.
- `DeliverRadarItems` has a timeout of 50 s, `uniqueFor` 600 s and one try.
  - One run per user at a time: a run takes the cache lock `radar:deliver:<user id>` (60 s), and one that finds it
    taken runs again 5 s later.
  - A run makes at most `delivery.sends_per_run` (20) sends, oldest matches first. Each send is one card, or one
    digest of at most `delivery.digest_max_items` (50) items.
  - A run starts no send after 30 s.
  - When more is due, the job dispatches itself again a second later.
  - `DispatchDeliveryOnDue` is synchronous.
  - `radar:release` queues nothing while `NullRadarSender` is bound or matching is off. Otherwise it would queue one
    no-op job per waiting user every minute.
- The `RadarSender` docblock states what the bot's sender must guarantee (Handoff item 3).
- No seeders for the three new models, as for WP-45's `Radar`.

**Filter sets and polling**

- `RadarSaved` carries no old search and `RadarDeleted` no search at all. So `FilterSetRegistry::sync()` upserts the
  set of the radar's current search and leaves the set the radar left.
  - The poller takes only sets with an active radar.
  - `radar:prune` removes a set without one after an hour's grace. A radar saved while prune runs keeps its set.
- **A new baseline is decided by `PollFilterSet` when it runs**, not on the save: `radar:poll` may move the set before
  the save's listener runs.
  - A set is idle when every active radar of it became active for the set more than two intervals after the set's
    last poll, so none of them stayed on through the gap. An idle set is baselined again, so a stale ring does not
    fan out three pages of old listings.
  - "Became active for the set" is `radars.activated_at`, a null reading as `created_at`. `RadarService` writes it
    on a create, on a reactivated twin, on a resume, and when new filters move an active radar into another set.
    Other saves do not write it.
  - So these sets keep their ring:
    - a set the budget starved;
    - a set whose radar was merely saved (mode, unhide);
    - a set whose other radar stayed on;
    - a set that was failing while it stayed held.
- **The ring alone does not tell new from old** (AM-135). A listing is new only when its number is not in the ring
  and it was posted after `watermark_at` less `radar.watermark_tolerance` (30 minutes). A listing whose either time
  is unknown counts as new.
  - A seen or an old listing ends the paging.
  - The watermark moves only after the fan-out.
  - The watermark never moves into the future: a posting time more than 5 minutes ahead of now is left out.
  - The cost: a listing the source files more than 30 minutes behind a newer one (a late import) is never matched.
- `radar:poll` stops while:
  - the feed is on the legacy fixtures (`legacy.fake`), as on `stub` (RK-27, AM-136). `PollFilterSet` checks again
    when it runs.
  - the feed driver is `legacy` and `LegacyBreaker::isOpen()` says the breaker is open. That call only reads the
    state; it admits no call.
  - the feed has no usable driver.
- `radar:poll` spreads its dispatches over the minute, delaying each set by its place × 60 / the budget seconds. This
  keeps the polls within the background share of the WP-41 limiter.
- The ring is saved after each fanned-out listing, so a poll that dies midway fans out only the rest.
- How a poll backs off:
  - A `SourceUnavailable` on any page backs off the whole poll (600, 1 200, 2 400 s, at most 3 600) and keeps the
    ring. Legacy's answer that it is paused (`AccessDenied`) does the same.
  - `LegacyBusy` means the WP-41 limiter had no place for a background read: contention, not an outage. It is a
    subclass of `SourceUnavailable` and still answers `503 source_unavailable` to every other caller. The set is due
    again 15–60 s later and no failure is counted.
- Two polls of one set never run at once: each run takes the cache lock `radar:poll:<key>` (90 s).

**Fan-out**

- The data a pair needs:
  - The author key comes only from `listing_refs`; a summary carries none.
  - Channel and district come from the summary, else from `listing_refs`, as `DeliveryEligibility` reads them.
  - The rented mark belongs to the listing and is checked once per fan-out, before any transaction.
  - The hide rule is applied last, as `StarterSelector` does.
  - `hidden_count` moves without touching `updated_at`, and a replayed fan-out counts again (it is a display count).
- Each pair is planned in its own transaction. Its locks are taken in this order:
  1. the pair's advisory lock;
  2. the user, `FOR KEY SHARE`;
  3. the radar, `FOR SHARE`;
  4. then the ledger is read again.

  This is the order of an erasure (user, then radars), so the two never deadlock.
- `DeliveryLedger::claim()` with origin `starter` takes the same pair lock (PostgreSQL). So a starter claim racing a
  poll of the same listing leaves the poll nothing to plan.
- How the fan-out treats a pair that throws (`RadarMatcher::isolated()`):
  - A deadlock or serialization failure (40P01, 40001) is tried once more; a second one stops the fan-out.
  - These stop it at once:
    - a database error of the connection or resource classes (08, 57P, 53);
    - a connection that Laravel's `LostConnectionDetector` recognises (pdo_pgsql reports some as `HY000`).

    A fan-out that stops fails the poll with the listing outside the ring, so the next poll replays it (replays
    are idempotent).
  - Anything else is logged with internal ids only (set, listing, user, radar, the exception's class) and the fan-out
    goes on. That user misses the listing.
- The `fanout_warn` warning is logged from a count, before the first pair.

**Listeners and commands**

- The four queued listeners run on `default`, not behind the polls of `radar` (the design said `radar`): a user's
  pause, delete or settings change must not wait for them.
  - They are idempotent.
  - A late pause drops nothing when the radar is active again, and a late `ChatUnreachable` drops nothing when the
    chat is reachable again.
  - Rows under a fresh claim and sent rows are never dropped.
  - A drop locks its rows in id order, the order a replan locks them in.
- No back-fill for a radar whose `SyncFilterSet` job was lost or that predates the listener: it has no set until its
  next save. None exist on the servers, since creation is off.
- The overlap mutex expires after 10 minutes for `radar:poll` and `radar:release`, and after an hour for
  `radar:prune`. So a run killed outright stops them for that long, not for the framework's default day.
- `radar:prune` also removes:
  - unsent rows matched more than 30 days ago, through the outbox's `drop()`;
  - the chat and message of deliveries 30 days old. The chat id of a private chat is the user's Telegram id. The
    delivery numbers stay.
- `radar:status` also prints the items failed as `unknown_outcome` in the last hour and the last 24 hours.

**Tests**

- The pgsql races call `fanOut()` directly and assert that nothing is planned.
- The claim races give their user no quiet hours, since their children run on the real clock.
- A pair failure the fan-out swallows fails every Delivery and Pgsql test unless the test expects one
  (`tests/Support/PairFailureGuard`, installed in the children too).

**Reviews**

- A security review and a specification review, on a snapshot with probes:
  - security: 6 medium, 8 low, 3 info;
  - specification: 4 bugs, 5 gaps, 4 nits.
- A fix round of 18 items.
- A narrow re-review with 35 probes on SQLite, PostgreSQL and Redis: 0 high, 8 medium, 10 low, 9 info. It found that
  a claim blocked on a lock past the claim timeout let two runs send one item; probe F3b proved it.
- A second fix round of 15 items and 2 follow-ups. Each fix came with a test that failed before it, as the fix agents
  report.
- The integrator's own checks on `607f635d`:
  - the re-review's race probes: 13 passed, while F3b, F4 and the two seat cases flipped;
  - a mutation of the at-most-once token in `markSending()`: 2 tests went red.
- The fix agent re-ran the re-review's probes on the fixed code (its report, not re-run by the integrator):
  - the defect probes of the fixed items flipped;
  - the two D probes now trip the new guard;
  - B-fix8's control and F1 fail on changed setup and signatures;
  - B2's two probes stand (left, item 8 of the Handoff).
- What was left is in the Handoff.

## Handoff

1. **The production track, with the deploy that carries this package:**
   - Approve and run the four migrations before the code serves:
     - `2026_11_28_194641_create_radar_filter_sets_table`;
     - `…194643_create_radar_deliveries_table`;
     - `…194644_create_radar_outbox_table`;
     - `2026_11_29_000335_add_activated_at_to_radars_table`, which adds a nullable column to `radars` (WP-45's table,
       not migrated on any server yet).
   - Restart Horizon (`supervisor-radar`, #141).
   - Confirm that the scheduler runs every minute on staging and production. `radar:poll` and `radar:release` run
     every minute, `radar:prune` daily at 04:10 Tashkent.
   - Env (#140): `RADAR_MATCHING_ENABLED=false` (blank = off) until WP-57. Leave `RADAR_POLL_INTERVAL` and
     `RADAR_POLL_BUDGET_PER_MINUTE` blank. `RADAR_CREATION_ENABLED` stays unset (DEC-51).
   - Before matching is switched on, check `php artisan radar:status`. Once it is on, watch the `unknown_outcome`
     counts of `radar:status`: a rising count means a sender bug that loses messages for good.
2. **The staging test** of the checklist's last item is left to the production track, with WP-57. It needs the feed
   on legacy with a real key (AM-136). The re-review's alternative is an explicit switch that lets the poller match
   the legacy fixtures on staging only; it is not built.
3. **WP-57 (the bot's sender)** binds `RadarSender` in place of `NullRadarSender` and switches matching on together
   with creation. The interface's docblock is its contract:
   - `SendFailed` and `SendDeferred` mean that no message left. A timeout, a 5xx or a dropped connection after the
     request was written must be any other exception. Such an exception fails every item of the call for good as
     `unknown_outcome` and keeps their ledger rows (DEC-114).
   - No internal retry of a call that may have reached Telegram.
   - One call is one message; the method returns only an accepted message's id.
   - `reason` is a short code of at most 32 characters, never Telegram's text.
   - The HTTP timeout is well under the job's 50 s.
4. **WP-54 (the starter list)** claims its listings with origin `starter`. The ledger never releases such a claim.
5. **Every later writer of `listing_refs`** (WP-84, WP-86, any native filer) must keep one rule. The claim skips the
   author card read of a listing that has a `listing_refs` row.
   - So a row may come only from a full card read (`ListingRefs::remember()`, with the author it knew) or as merged
     (`markMerged()`, which the claim refuses). `markGone()` only updates a row.
   - A grep on 2026-11-29 found only these three writers, all called from `LegacyListingSource`.
   - A filer that writes a row without reading the author would let a blocked author's fresh listing pass the claim
     unchecked.
6. **WP-47 (erasure):**
   - `radar_deliveries` and `radar_outbox` have a user link.
   - A user's deletion must lock the user before the radars, the order of the fan-out (S-F7).
   - A claim or a mark locks the outbox row before `users`, so an erasure must not lock `users` and then an outbox
     row.
7. **The legacy owner:** confirm what `posted_at` is and how `sort=new` orders the feed. The watermark (AM-135)
   assumes that a listing's posting time is close to when the feed shows it. A collector more than
   `radar.watermark_tolerance` (30 minutes) behind loses its listings; raise the key if so.
8. **Left from the reviews:**
   - S-F5: a chunked fan-out job per listing. Today a listing that reaches thousands of users is fanned out inside one
     60 s poll; `fanout_warn` logs it.
   - P-G4: an outbox row records one radar. Pausing or deleting that radar drops a listing another active radar of
     the user matched too (KI-86).
   - P-N3: Horizon's `timeout` of 120 s on `supervisor-radar` is above the connection's `retry_after` of 90 s. The
     poll job's own timeout (60 s) stays below both. It belongs to the shared file `config/horizon.php`, so it
     needs a PR of its own.
   - Re-review B2: a deferred row (no attempt counted) is replanned as fresh, so a deferred digest can move to the
     next day's slot.
   - Re-review I6: a district hide rule added after the match does not reach a listing HOMI never filed. The district
     could be stored on the outbox row.
   - Re-review F17: `claim()` and `dueFor()` use the worker's clock, `dueUsers()` the database's.
   - The card read at the claim does not wait for its share of the legacy limiter, as background previews do
     (DEC-110). Under contention the whole send waits 60 s.
   - An author key that a later card read adds is seen only once something reads that card again.
   - A pair that throws for a reason other than the database stops nothing, and its user misses that listing.
